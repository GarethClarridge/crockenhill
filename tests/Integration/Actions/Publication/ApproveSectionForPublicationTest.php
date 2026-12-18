<?php

declare(strict_types=1);

namespace Tests\Integration\Actions\Publication;

use App\Actions\HoldSectionForContentReview;
use App\Actions\Publication\ApproveSectionForPublication;
use App\Data\HistoricStagingContext;
use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\PublishApprovedServiceSection;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\AutomaticPublicationJudgement;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\HistoricMedia\HistoricStagingGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

class ApproveSectionForPublicationTest extends TestCase
{
    use CreatesHistoricImportOperations, RefreshDatabase;

    private ApproveSectionForPublication $action;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $this->action = app(ApproveSectionForPublication::class);
    }

    #[Test]
    public function a_possible_talk_ending_blocks_manual_automatic_and_already_queued_publication(): void
    {
        Queue::fake();
        $talk = $this->readyShortTalk(['reviewed' => ['value' => 'childrens_talk']]);
        $talk->update(['section_order' => 7, 'needs_manual_review' => false]);
        $this->assertNull($this->action->execute($talk));
        foreach ([8 => ServiceSectionType::BibleReading, 9 => ServiceSectionType::Other, 10 => ServiceSectionType::ShortTalk] as $order => $type) {
            $ending = ServiceSection::factory()->create([
                'media_processing_log_id' => $talk->media_processing_log_id, 'section_order' => $order,
                'section_type' => $type, 'start_time' => 100 * $order, 'end_time' => 100 * $order + ($order === 9 ? 5 : 38),
                'metadata' => ['review_flags' => $order === 10 ? ['structure_talk_fragment'] : []],
            ]);
        }
        $talk->refresh();
        $this->assertNotNull($this->action->approvalBlocker($talk));
        app()->call([new PublishApprovedServiceSection($talk->id), 'handle']);
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->refresh()->publication_status);
        $this->assertNotNull($this->action->execute($talk));
        $this->assertStringContainsString('whole talk', app(AutomaticPublicationJudgement::class)
            ->reasonToWithhold($talk, app(TalkPublicationHandler::class)) ?? '');
        $ending->update(['metadata' => ['review_flags' => []]]);
        $this->assertNull($this->action->approvalBlocker($talk));
    }

    private function makePendingSection(array $attributes = []): ServiceSection
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $type = ServiceSectionType::from(($attributes['section_type'] ?? null) instanceof ServiceSectionType
            ? $attributes['section_type']->value
            : (string) ($attributes['section_type'] ?? ServiceSectionType::Welcome->value));
        // Preparation records how each candidate was cut; approval refuses one without that record.
        $attributes['metadata'] = [
            'publication_candidate_extraction' => PublicationCandidateFixture::current($type === ServiceSectionType::Song ? AudioProfile::Music : AudioProfile::Speech),
            ...($attributes['metadata'] ?? []),
        ];

        return ServiceSection::factory()->create(array_merge([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'extracted_video_path' => 'sermons/sections/1/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-1.mp3',
        ], $attributes));
    }

    // -------------------------------------------------------------------------
    // approvalBlocker / hasExtractedMedia
    // -------------------------------------------------------------------------

    #[Test]
    public function approval_checks_media_only_in_the_runs_recorded_batch_root(): void
    {
        Queue::fake();
        config(['filesystems.disks.wp74_staging' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/wp74_staging')]]);
        Storage::fake('wp74_staging');
        config(['filesystems.disks.wp74_staging.root' => Storage::disk('wp74_staging')->path('')]);
        config([
            'media-processing.storage.historic_staging_disk' => 'wp74_staging',
            'media-processing.storage.sermon_disk' => 'wp74_staging',
            'media-processing.storage.transcript_disk' => 'wp74_staging',
        ]);
        HistoricStagingGuard::resetBaselineForTesting();
        $context = app(HistoricStagingGuard::class)->contextForApprovedPlan(str_repeat('a', 64), str_repeat('b', 64));
        $run = MediaProcessingLog::factory()->livestream()->create([
            'processing_metadata' => ['historic_import' => ['staging_context' => $context->toArray()]],
        ]);
        $section = $this->makePendingSection([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'extracted_video_path' => 'sections/batch-only.mp4',
            'extracted_audio_path' => null,
            'asset_disk' => 'wp74_staging',
        ]);
        Storage::disk('wp74_staging')->put($context->batchRoot.'/sections/batch-only.mp4', 'video');
        $this->assertFalse(Storage::disk('wp74_staging')->exists('sections/batch-only.mp4'));
        $this->assertNull($this->action->execute($section));
        $this->assertSame(ServiceSectionPublicationStatus::Approved, $section->fresh()->publication_status);
        $this->assertFalse(app(HistoricStagingContextRegistry::class)->isActive());
        Queue::assertPushed(PublishApprovedServiceSection::class);

        $section->update(['publication_status' => ServiceSectionPublicationStatus::PendingApproval, 'extracted_video_path' => 'sections/genuinely-missing.mp4']);
        $this->assertSame('Section media is missing. Reclassify and prepare candidates again.', $this->action->execute($section));
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->fresh()->publication_status);
    }

    #[Test]
    public function it_returns_error_when_extracted_paths_are_empty(): void
    {
        $section = $this->makePendingSection([
            'extracted_video_path' => null,
            'extracted_audio_path' => null,
        ]);

        $result = $this->action->execute($section);

        $this->assertSame('Section media is missing. Reclassify and prepare candidates again.', $result);
    }

    #[Test]
    public function it_returns_error_when_media_files_do_not_exist_on_disk(): void
    {
        $section = $this->makePendingSection([
            'extracted_video_path' => 'sermons/sections/99/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-99.mp3',
        ]);
        // Files are NOT put on the fake disk — they're missing.

        $result = $this->action->execute($section);

        $this->assertSame('Section media is missing. Reclassify and prepare candidates again.', $result);
    }

    #[Test]
    public function it_returns_error_when_only_video_is_missing_on_disk(): void
    {
        $section = $this->makePendingSection([
            'extracted_video_path' => 'sermons/sections/2/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-2.mp3',
        ]);

        Storage::disk('public')->put('sermons/audio/section-2.mp3', 'audio');
        // Video file absent — hasExtractedMedia() on the model returns false.

        $result = $this->action->execute($section);

        $this->assertSame('Section media is missing. Reclassify and prepare candidates again.', $result);
    }

    #[Test]
    public function it_returns_error_when_childrens_talk_has_no_resolved_speaker(): void
    {
        $section = $this->makePendingSection([
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_video_path' => 'sermons/sections/3/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-3.mp3',
            'metadata' => [
                'talk_speaker' => [
                    'predicted' => ['outcome' => 'ambiguous', 'preacher_name' => 'Someone', 'confidence' => 0.5],
                ],
            ],
        ]);

        Storage::disk('public')->put('sermons/sections/3/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-3.mp3', 'audio');

        $result = $this->action->execute($section);

        $this->assertSame('Choose a speaker for this short talk before approving publication.', $result);
    }

    // -------------------------------------------------------------------------
    // Happy path
    // -------------------------------------------------------------------------

    /**
     * An approval is made from a web request (or a console), where no staging context is active.
     * The publish job takes its context from the queue payload, so without this 1363's "Rejoice"
     * was promoted to the staging disk's plain root rather than its run's batch, and the round's
     * watcher stopped on a published file missing (2026-10-22).
     */
    #[Test]
    public function approving_a_historic_section_dispatches_its_publish_job_in_the_runs_staging_context(): void
    {
        Queue::fake();
        $context = new HistoricStagingContext(
            manifestHash: str_repeat('a', 64),
            planHash: str_repeat('b', 64),
            stagingDisk: 'historic_staging',
            batchRoot: 'batches/20261022-approval',
            storageIdentity: ['driver' => 'local', 'bucket' => null, 'root_fingerprint' => str_repeat('c', 64), 'prefix_fingerprint' => str_repeat('d', 64)],
        );
        $run = MediaProcessingLog::factory()->livestream()->create([
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
            'processing_metadata' => ['historic_import' => ['staging_context' => $context->toArray()]],
        ]);
        $section = $this->makePendingSection([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'extracted_video_path' => 'section-publications/12/video.mp4',
            'extracted_audio_path' => null,
        ]);
        Storage::disk('public')->put('section-publications/12/video.mp4', 'video');
        $registry = $this->recordingRegistry();

        $this->assertNull($this->action->execute($section));

        $this->assertSame(['batches/20261022-approval (queued after the context ended)', 'batches/20261022-approval'], $registry->observed);
        Queue::assertPushed(PublishApprovedServiceSection::class);
    }

    #[Test]
    public function approving_an_ordinary_section_needs_no_staging_context(): void
    {
        Queue::fake();
        $section = $this->makePendingSection(['extracted_video_path' => 'sermons/sections/13/video.mp4', 'extracted_audio_path' => 'sermons/audio/section-13.mp3']);
        Storage::disk('public')->put('sermons/sections/13/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-13.mp3', 'audio');
        $registry = $this->recordingRegistry();

        $this->assertNull($this->action->execute($section));

        $this->assertSame([], $registry->observed);
        Queue::assertPushed(PublishApprovedServiceSection::class);
    }

    /** A registry that records each context it is asked to enter. */
    private function recordingRegistry(): HistoricStagingContextRegistry
    {
        $observed = [];
        $registry = new class(app(HistoricStagingGuard::class), $observed) extends HistoricStagingContextRegistry
        {
            /** @param array<int, string> $observed */
            public function __construct(HistoricStagingGuard $guard, public array &$observed)
            {
                parent::__construct($guard);
            }

            public function within(HistoricStagingContext $context, \Closure $callback): mixed
            {
                $result = $callback();
                // A pending dispatch is queued only when it is destroyed: it must be queued here,
                // while the context is active, not after the callback hands it back.
                $pushed = Queue::pushed(PublishApprovedServiceSection::class)->count();
                $this->observed[] = $context->batchRoot.($pushed > 0 ? '' : ' (queued after the context ended)');

                return $result;
            }
        };
        app()->instance(HistoricStagingContextRegistry::class, $registry);

        return $registry;
    }

    /** 1363's "Rejoice", held for review and heard whole, could not be approved: songs have no audio file. */
    #[Test]
    public function a_song_held_for_review_can_be_approved_with_its_video(): void
    {
        Queue::fake();
        $section = $this->makePendingSection([
            'section_type' => ServiceSectionType::Song->value,
            'extracted_video_path' => 'section-publications/11/video.mp4',
            'extracted_audio_path' => null,
        ]);
        Storage::disk('public')->put('section-publications/11/video.mp4', 'video');

        $this->assertNull($this->action->execute($section));
        $this->assertSame(ServiceSectionPublicationStatus::Approved, $section->refresh()->publication_status);
        Queue::assertPushed(PublishApprovedServiceSection::class);
    }

    #[Test]
    public function it_approves_section_transitions_state_and_dispatches_publish_job(): void
    {
        Queue::fake();

        $section = $this->makePendingSection([
            'extracted_video_path' => 'sermons/sections/10/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-10.mp3',
        ]);

        Storage::disk('public')->put('sermons/sections/10/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-10.mp3', 'audio');

        $result = $this->action->execute($section);

        $this->assertNull($result);

        $section->refresh();
        $metadata = $section->metadata?->toArray() ?? [];
        $this->assertSame(ServiceSectionPublicationStatus::Approved, $section->publication_status);
        $this->assertArrayHasKey('publication', $metadata);
        $this->assertArrayHasKey('approved_signature', $metadata['publication']);
        $this->assertArrayHasKey('approved_at', $metadata['publication']);

        Queue::assertPushed(PublishApprovedServiceSection::class);
    }

    #[Test]
    public function it_appends_batch_approvals_metadata_when_audit_metadata_is_provided(): void
    {
        Queue::fake();

        $section = $this->makePendingSection([
            'extracted_video_path' => 'sermons/sections/11/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-11.mp3',
        ]);

        Storage::disk('public')->put('sermons/sections/11/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-11.mp3', 'audio');

        $auditMetadata = [
            'batch_id' => 'test-batch-uuid',
            'approved_by_user_id' => 1,
            'source' => 'test',
        ];

        $result = $this->action->execute($section, $auditMetadata);

        $this->assertNull($result);

        $section->refresh();
        $batchApprovals = $section->metadata['publication']['batch_approvals'] ?? null;
        $this->assertIsArray($batchApprovals);
        $this->assertCount(1, $batchApprovals);
        $this->assertSame('test-batch-uuid', $batchApprovals[0]['batch_id']);
    }

    #[Test]
    public function it_returns_error_when_section_cannot_transition_to_approved(): void
    {
        Queue::fake();

        // PUBLISHED → APPROVED is not an allowed transition
        $section = $this->makePendingSection([
            'publication_status' => ServiceSectionPublicationStatus::Published->value,
            'extracted_video_path' => 'sermons/sections/12/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-12.mp3',
        ]);

        Storage::disk('public')->put('sermons/sections/12/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-12.mp3', 'audio');

        $result = $this->action->execute($section);

        $this->assertSame('This section cannot be approved in its current state.', $result);
        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // approvalBlocker as a public method
    // -------------------------------------------------------------------------

    #[Test]
    public function approval_blocker_returns_null_when_section_is_ready(): void
    {
        $section = $this->makePendingSection([
            'extracted_video_path' => 'sermons/sections/20/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-20.mp3',
        ]);

        Storage::disk('public')->put('sermons/sections/20/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-20.mp3', 'audio');

        $this->assertNull($this->action->approvalBlocker($section));
    }

    #[Test]
    public function a_short_talk_with_a_speaker_but_no_confirmed_type_cannot_be_approved(): void
    {
        $section = $this->readyShortTalk(['proposed' => 'childrens_talk']);

        $this->assertSame('Choose the talk type before approving publication.', $this->action->execute($section));
    }

    #[Test]
    public function a_confirmed_type_lets_a_short_talk_through(): void
    {
        Queue::fake();
        $section = $this->readyShortTalk(['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'testimony']]);

        $this->assertNull($this->action->execute($section));
    }

    #[Test]
    public function the_signature_ignores_an_unconfirmed_type_and_includes_a_confirmed_one(): void
    {
        $section = $this->readyShortTalk(['proposed' => 'childrens_talk']);
        $unconfirmed = $section->classificationSignaturePayload();

        $section->metadata = ServiceSectionMetadata::fromArray(array_merge(
            $section->metadata?->toArray() ?? [],
            ['talk_type' => ['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'testimony']]],
        ));

        $this->assertArrayNotHasKey('talk_type', $unconfirmed);
        $this->assertSame('testimony', $section->classificationSignaturePayload()['talk_type']);
    }

    /**
     * Acceptance 5: a type changed after approval refuses publication until re-approval.
     */
    #[Test]
    public function changing_the_type_after_approval_refuses_publication(): void
    {
        Queue::fake();
        $section = $this->readyShortTalk(['reviewed' => ['value' => 'testimony']]);
        $this->assertNull($this->action->execute($section));

        $section->refresh();
        $section->processingLog->update(['extracted_date' => '2026-05-31', 'extracted_service' => 'morning']);
        $metadata = $section->metadata?->toArray() ?? [];
        $metadata['talk_type']['reviewed']['value'] = 'partner_update';
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();

        $this->expectExceptionMessage('Section classification changed since approval; re-approve before publishing');

        app(TalkPublicationHandler::class)->publish($section->refresh());
    }

    /**
     * A talk cut with its reading publishes the reading too, so the reading's content hold holds
     * the talk, at approval and again at publication (Codex review 2026-10-13).
     */
    #[Test]
    public function a_talk_cut_with_a_held_reading_is_neither_approved_nor_published(): void
    {
        Queue::fake();
        $talk = $this->readyShortTalk(['reviewed' => ['value' => 'childrens_talk']]);
        $talk->update(['start_time' => 300.0, 'end_time' => 600.0, 'duration' => 300.0]);
        $reading = ServiceSection::factory()->create([
            'media_processing_log_id' => $talk->media_processing_log_id, 'section_type' => ServiceSectionType::BibleReading,
            'start_time' => 200.0, 'end_time' => 295.0, 'duration' => 95.0,
        ]);
        app(TalkReadingPairing::class)->record($talk, true, 'talk page');
        $reading->update(['metadata' => ServiceSectionMetadata::fromArray(['review_flags' => [HoldSectionForContentReview::FLAG]])]);

        $this->assertSame("The reading cut with this talk (section {$reading->id}) is held for content review.", $this->action->execute($talk->refresh()));
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->refresh()->publication_status);

        $talk->update(['publication_status' => ServiceSectionPublicationStatus::Approved]);
        try {
            app(TalkPublicationHandler::class)->publish($talk->refresh());
            $this->fail('A talk whose reading is held must not publish.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('is held for content review', $exception->getMessage());
        }
        Storage::disk('public')->assertExists('sermons/sections/7/video.mp4');

        $reading->update(['metadata' => ServiceSectionMetadata::fromArray([])]);
        $this->assertNull($this->action->approvalBlocker($talk->refresh()));
    }

    /**
     * Sections 1008, 3936 and 4480 (2026-12-09): a named, typed talk awaiting approval kept its earlier
     * files while its replacement cut failed validation, and the manual precheck found no blocker.
     */
    #[Test]
    public function a_talk_whose_replacement_cut_is_blocked_is_not_approved_and_queues_no_publication(): void
    {
        Queue::fake();
        $talk = $this->readyShortTalk(['reviewed' => ['value' => 'childrens_talk']]);
        $this->blockReplacement($talk);

        $expected = 'The latest cut of this section failed validation (edge unresolved). Resolve the edge in the workbench, then prepare candidates again.';
        $this->assertSame($expected, $this->action->approvalBlocker($talk->refresh()));
        $this->assertSame($expected, $this->action->execute($talk));
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->refresh()->publication_status);
        $this->assertArrayNotHasKey('publication', $talk->metadata?->raw ?? []);
        Queue::assertNotPushed(PublishApprovedServiceSection::class);
    }

    /** The automatic advance approves through the same action, and is refused the same way. */
    #[Test]
    public function an_automatic_approval_of_a_blocked_replacement_is_refused_too(): void
    {
        Queue::fake();
        $talk = $this->readyShortTalk(['reviewed' => ['value' => 'childrens_talk']]);
        $this->blockReplacement($talk);

        $this->assertNotNull($this->action->execute($talk->refresh(), ['source' => 'automatic', 'action' => 'advance_clean_pending_section']));
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->refresh()->publication_status);
        Queue::assertNotPushed(PublishApprovedServiceSection::class);
    }

    /** A candidate the publish step would refuse as stale is refused at approval, with the repair named. */
    #[Test]
    public function a_talk_cut_under_older_media_processing_is_not_approved(): void
    {
        Queue::fake();
        $talk = $this->readyShortTalk(['reviewed' => ['value' => 'childrens_talk']]);
        $metadata = $talk->metadata?->toArray() ?? [];
        $metadata['publication_candidate_extraction']['media_processing'] = ['version' => 'superseded'];
        $talk->update(['metadata' => $metadata]);

        $this->assertSame(
            'The candidate was cut under older media processing. Prepare candidates again before approving.',
            $this->action->execute($talk->refresh()),
        );
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->refresh()->publication_status);
        Queue::assertNotPushed(PublishApprovedServiceSection::class);
    }

    /** A replacement that passes clears the blocker; the usual editorial rules then apply. */
    #[Test]
    public function a_successful_replacement_clears_the_blocker_and_follows_the_usual_rules(): void
    {
        Queue::fake();
        $talk = $this->readyShortTalk(['proposed' => 'childrens_talk']);
        $this->blockReplacement($talk);

        $metadata = $talk->refresh()->metadata?->toArray() ?? [];
        unset($metadata['publication_candidate_extraction_blocked']);
        $metadata['publication_candidate_extraction'] = PublicationCandidateFixture::current(AudioProfile::Speech);
        $talk->update(['metadata' => $metadata]);

        $this->assertSame('Choose the talk type before approving publication.', $this->action->execute($talk->refresh()));

        $metadata = $talk->metadata?->toArray() ?? [];
        $metadata['talk_type'] = ['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'childrens_talk']];
        $talk->update(['metadata' => $metadata]);

        $this->assertNull($this->action->execute($talk->refresh()));
        $this->assertSame(ServiceSectionPublicationStatus::Approved, $talk->refresh()->publication_status);
        Queue::assertPushed(PublishApprovedServiceSection::class);
    }

    private function blockReplacement(ServiceSection $section): void
    {
        $metadata = $section->refresh()->metadata?->toArray() ?? [];
        $metadata['publication_candidate_extraction_blocked'] = [
            'reason' => 'cut_plan_invalid',
            'plan_violations' => [['kind' => 'edge_unresolved', 'section_ids' => [$section->id]]],
            'detail' => 'cut_plan_invalid: [{"kind":"edge_unresolved","section_ids":['.$section->id.']}]',
        ];
        $section->update(['metadata' => $metadata]);
    }

    /**
     * @param  array<string, mixed>  $talkType
     */
    private function readyShortTalk(array $talkType): ServiceSection
    {
        Storage::disk('public')->put('sermons/sections/7/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-7.mp3', 'audio');

        return $this->makePendingSection([
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_video_path' => 'sermons/sections/7/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-7.mp3',
            'metadata' => [
                'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Visiting Speaker', 'source' => 'manual', 'confidence' => null]],
                'talk_type' => $talkType,
                'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            ],
        ]);
    }
}
