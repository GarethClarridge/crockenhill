<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\ServiceReview;

use App\Actions\HoldSectionForContentReview;
use App\Actions\ProposeTalkType;
use App\Actions\ServiceReview\SaveServiceSection;
use App\Data\TalkTypeProposal;
use App\Enums\SectionReviewQuestion;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\AutoPublishServiceSection;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Models\SpeakerProfile;
use App\Models\User;
use App\Queries\ServiceReviewDashboardQuery;
use App\Queries\ServiceReviewInventoryQuery;
use App\Services\ChurchService\ReviewInventory\PendingApplication;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\TalkTypeInputBuilder;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SaveServiceSectionTest extends TestCase
{
    use RefreshDatabase;

    private SaveServiceSection $action;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = app(SaveServiceSection::class);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin);
    }

    #[Test]
    public function church_update_can_be_confirmed_without_becoming_the_default_for_unresolved_talks(): void
    {
        $section = $this->shortTalk();
        $this->assertNull($section->publicationTalkType());
        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'Conference report', 'talk_type' => 'church_update']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );
        $this->assertSame(TalkType::ChurchUpdate, $section->refresh()->publicationTalkType());
    }

    #[Test]
    public function saving_who_spoke_answers_only_that_and_records_no_talk_type(): void
    {
        $section = $this->shortTalk([
            'review_reason' => 'talk_speaker_no_match',
            'review_flags' => ['structure_ensemble_disagrees', 'talk_speaker_review'],
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'The creed', 'talk_type' => 'childrens_talk']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Speaker,
        );

        $section->refresh();
        $this->assertSame('Visiting Speaker', $section->publicationTalkSpeaker()['preacher_name'] ?? null);
        $this->assertNull($section->metadata?->talkType?->reviewed);
        $this->assertTrue($section->needs_manual_review);
        $this->assertSame(['structure_ensemble_disagrees'], $section->metadata?->toArray()['review_flags']);
    }

    #[Test]
    public function saving_the_talk_type_records_no_speaker(): void
    {
        $section = $this->shortTalk(['review_flags' => ['talk_speaker_review']]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'News', 'talk_type' => 'church_update']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );

        $section->refresh();
        $this->assertSame(TalkType::ChurchUpdate, $section->publicationTalkType());
        $this->assertNull($section->publicationTalkSpeaker());
        $this->assertSame(['talk_speaker_review'], $section->metadata?->toArray()['review_flags']);
    }

    #[Test]
    public function none_of_the_types_is_a_separate_unpublished_review_answer(): void
    {
        $section = $this->shortTalk(['talk_type' => ['reviewed' => ['value' => 'testimony']]]);
        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'Undecided talk', 'talk_type' => 'none']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );
        $section->refresh();
        $this->assertSame('none', $section->metadata?->talkType?->reviewed['value']);
        $this->assertNull($section->publicationTalkType());
        $this->assertFalse($section->hasResolvedTalkType());
    }

    #[Test]
    public function it_persists_corrected_section_type_and_title(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-06-01',
            'extracted_service' => SermonService::Morning->value,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Misc item',
            'needs_manual_review' => true,
            'metadata' => ['review_reason' => 'oos_structure_mismatch'],
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::Prayer->value, 'title' => 'Pastoral Prayer']],
            speakerEdits: [],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Placement,
        );

        $section->refresh();
        $metadata = $section->metadata?->toArray() ?? [];

        $this->assertSame(ServiceSectionType::Prayer, $section->section_type);
        $this->assertSame('Pastoral Prayer', $section->title);
        $this->assertFalse($section->needs_manual_review);
        $this->assertArrayNotHasKey('review_reason', $metadata);
        $this->assertArrayHasKey('manual_review', $metadata);
    }

    /**
     * Run 1363: splitting the sermon left its order-of-service item on the first part, which the
     * reviewer retyped as the prayer; the sermon part had no item and nothing could re-link it.
     */
    #[Test]
    public function a_reviewer_moves_the_order_of_service_item_to_the_section_it_belongs_to(): void
    {
        [$prayer, $sermon, $sermonItem] = $this->splitSermonRun();

        $this->action->execute(
            section: $sermon,
            sectionEdits: [$sermon->id => ['section_type' => 'sermon', 'title' => 'The promise of exaltation', 'church_service_item_id' => (string) $sermonItem->id]],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $this->assertSame($sermonItem->id, $sermon->fresh()->church_service_item_id);
        $this->assertNull($prayer->fresh()->church_service_item_id);
        $this->assertEquals(
            ['from' => null, 'to' => $sermonItem->id, 'taken_from_section_id' => $prayer->id, 'by_user_id' => $this->admin->id],
            array_diff_key($sermon->fresh()->metadata->raw['manual_item_link'], ['at' => true]),
        );
    }

    /**
     * Run 1378, 2026-10-21: re-linking "What love could remember" to its item left the section's
     * clip bound to "When I Was Lost", the item's song before. The binding goes; the file stays.
     */
    #[Test]
    public function relinking_a_song_to_another_songs_item_releases_its_old_song_video(): void
    {
        $service = ChurchService::factory()->create();
        $wasLost = ChurchServiceItem::factory()->song()->create(['church_service_id' => $service->id, 'position' => 13, 'song_id' => Song::factory()->create()->id]);
        $remember = ChurchServiceItem::factory()->song()->create(['church_service_id' => $service->id, 'position' => 14, 'song_id' => Song::factory()->create()->id]);
        $run = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'What love could remember',
            'church_service_item_id' => $wasLost->id,
        ]);
        $video = SongVideo::factory()->create([
            'song_id' => $wasLost->song_id,
            'service_section_id' => $section->id,
            'publication_state' => SermonPublicationState::Published,
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'song', 'title' => 'What love could remember', 'church_service_item_id' => (string) $remember->id]],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $video->refresh();
        $this->assertNull($video->service_section_id);
        $this->assertSame(SermonPublicationState::Quarantined, $video->publication_state);
        $this->assertSame($wasLost->song_id, $video->song_id);
    }

    #[Test]
    public function relinking_to_an_item_of_the_same_song_keeps_the_song_video(): void
    {
        $service = ChurchService::factory()->create();
        $song = Song::factory()->create();
        $first = ChurchServiceItem::factory()->song()->create(['church_service_id' => $service->id, 'position' => 3, 'song_id' => $song->id]);
        $reprise = ChurchServiceItem::factory()->song()->create(['church_service_id' => $service->id, 'position' => 9, 'song_id' => $song->id]);
        $run = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Reprise',
            'church_service_item_id' => $first->id,
        ]);
        $video = SongVideo::factory()->create(['song_id' => $song->id, 'service_section_id' => $section->id]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'song', 'title' => 'Reprise', 'church_service_item_id' => (string) $reprise->id]],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $this->assertSame($section->id, $video->fresh()->service_section_id);
    }

    #[Test]
    public function an_item_from_another_service_cannot_be_linked(): void
    {
        [, $sermon] = $this->splitSermonRun();
        $elsewhere = ChurchServiceItem::factory()->create(['church_service_id' => ChurchService::factory()->create()->id]);

        $this->expectException(ValidationException::class);

        $this->action->execute(
            section: $sermon,
            sectionEdits: [$sermon->id => ['section_type' => 'sermon', 'title' => 'Sermon', 'church_service_item_id' => (string) $elsewhere->id]],
            speakerEdits: [],
            userId: $this->admin->id,
        );
    }

    /**
     * The retype that made 1363's mistake: a prayer may not keep the sermon's item unasked.
     */
    #[Test]
    public function a_retype_that_contradicts_the_linked_item_asks_for_the_item_again(): void
    {
        [$prayer, , $sermonItem] = $this->splitSermonRun();
        $prayer->update(['section_type' => ServiceSectionType::Sermon->value]);

        try {
            $this->action->execute(
                section: $prayer->fresh(),
                sectionEdits: [$prayer->id => ['section_type' => 'prayer', 'title' => 'Prayer']],
                speakerEdits: [],
                userId: $this->admin->id,
            );
            $this->fail('The retype kept a sermon item on a prayer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('church_service_item_id', $exception->errors());
        }

        $this->action->execute(
            section: $prayer->fresh(),
            sectionEdits: [$prayer->id => ['section_type' => 'prayer', 'title' => 'Prayer', 'church_service_item_id' => '']],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $this->assertSame(ServiceSectionType::Prayer, $prayer->fresh()->section_type);
        $this->assertNull($prayer->fresh()->church_service_item_id);
        $this->assertNotNull($sermonItem->fresh());
    }

    /**
     * @return array{ServiceSection, ServiceSection, ChurchServiceItem}
     */
    private function splitSermonRun(): array
    {
        $service = ChurchService::factory()->create();
        $sermonItem = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'title' => 'The promise of exaltation',
            'section_type' => ServiceSectionType::Sermon->value,
        ]);
        $run = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $prayer = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 1,
            'title' => 'Prayer',
            'start_time' => 932.0,
            'end_time' => 1104.0,
            'church_service_item_id' => $sermonItem->id,
        ]);
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 2,
            'title' => 'The promise of exaltation',
            'start_time' => 1178.3,
            'end_time' => 3058.6,
            'church_service_item_id' => null,
        ]);

        return [$prayer, $sermon, $sermonItem];
    }

    #[Test]
    public function it_throws_validation_exception_for_invalid_section_type(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
        ]);

        $this->expectException(ValidationException::class);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'invalid_type', 'title' => 'Test']],
            speakerEdits: [],
            userId: $this->admin->id,
        );
    }

    #[Test]
    public function it_throws_validation_exception_for_empty_title(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
        ]);

        $this->expectException(ValidationException::class);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::Prayer->value, 'title' => '']],
            speakerEdits: [],
            userId: $this->admin->id,
        );
    }

    #[Test]
    public function it_transitions_non_publishable_section_to_not_applicable(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::Prayer->value, 'title' => 'Prayer']],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $section->refresh();

        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
    }

    #[Test]
    public function it_transitions_to_pending_approval_when_publishable_and_media_exists(): void
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => "Children's Talk",
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'extracted_video_path' => 'sections/video.mp4',
            'extracted_audio_path' => 'sections/audio.mp3',
            'metadata' => [
                'review_reason' => 'talk_speaker_ambiguous',
                'talk_speaker' => [
                    'predicted' => ['outcome' => 'ambiguous', 'preacher_name' => 'Someone'],
                ],
            ],
        ]);

        Storage::disk('public')->put('sections/video.mp4', 'video');
        Storage::disk('public')->put('sections/audio.mp3', 'audio');

        $preacher = Preacher::factory()->create();

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::ShortTalk->value, 'title' => "Children's Talk"]],
            speakerEdits: [$section->id => ['preacher_id' => (string) $preacher->id, 'speaker_name' => '']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Speaker,
        );

        $section->refresh();

        $this->assertFalse($section->needs_manual_review);
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
    }

    #[Test]
    public function it_reextracts_a_childrens_talk_when_a_reviewer_shortens_the_inclusive_end(): void
    {
        Bus::fake();
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $run = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => "Children's Talk",
            'start_time' => 600.0,
            'end_time' => 900.0,
            'duration' => 300.0,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'extracted_video_path' => 'section-publications/child/video.mp4',
            'extracted_audio_path' => 'section-publications/child/audio.mp3',
            'extracted_at' => now()->subMinute(),
            'unpublished_expires_at' => now()->addHours(48),
            'metadata' => [
                'talk_speaker' => [
                    'reviewed' => [
                        'preacher_id' => null,
                        'preacher_name' => 'Mary Helper',
                        'source' => 'manual',
                    ],
                ],
                'short_talk_boundary' => [
                    'candidate' => [
                        'kind' => 'inclusive',
                        'start_time' => 600.0,
                        'end_time' => 900.0,
                    ],
                ],
                'publication' => [
                    'approved_signature' => 'old-signature',
                    'approved_at' => now()->subMinute()->toIso8601String(),
                ],
            ],
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => [
                'section_type' => ServiceSectionType::ShortTalk->value,
                'title' => "Children's Talk",
                'end_time' => '760.500',
            ]],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $section->refresh();
        $metadata = $section->metadata?->toArray() ?? [];

        $this->assertSame(600.0, (float) $section->start_time);
        $this->assertSame(760.5, (float) $section->end_time);
        $this->assertSame(160.5, (float) $section->duration);
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertNull($section->extracted_video_path);
        $this->assertNull($section->extracted_audio_path);
        $this->assertNull($section->extracted_at);
        $this->assertNull($section->unpublished_expires_at);
        $this->assertArrayNotHasKey('approved_signature', $metadata['publication'] ?? []);
        $this->assertSame(760.5, $metadata['short_talk_boundary']['reviewed_recuts'][0]['to']['end_time']);
        Bus::assertDispatched(PrepareSectionPublicationCandidates::class);
    }

    #[Test]
    public function it_rejects_a_childrens_talk_recut_that_extends_the_inclusive_candidate(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'start_time' => 600.0,
            'end_time' => 900.0,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => [
                'talk_speaker' => [
                    'reviewed' => [
                        'preacher_id' => null,
                        'preacher_name' => 'Mary Helper',
                        'source' => 'manual',
                    ],
                ],
            ],
        ]);

        $this->expectException(ValidationException::class);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => [
                'section_type' => ServiceSectionType::ShortTalk->value,
                'title' => "Children's Talk",
                'end_time' => '901',
            ]],
            speakerEdits: [],
            userId: $this->admin->id,
        );
    }

    #[Test]
    public function it_dispatches_prepare_candidates_when_publishable_but_no_media_extracted(): void
    {
        Bus::fake();

        $run = MediaProcessingLog::factory()->livestream()->create();

        $preacher = Preacher::factory()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => "Children's Talk",
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'extracted_video_path' => null,
            'extracted_audio_path' => null,
            'metadata' => [
                'confidence_level' => 'high',
                'review_reason' => 'demoted_secondary_sermon_to_childrens_talk',
                'review_flags' => ['heuristic_demotion'],
            ],
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::ShortTalk->value, 'title' => "Children's Talk"]],
            speakerEdits: [$section->id => ['preacher_id' => (string) $preacher->id, 'speaker_name' => '']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Placement,
        );

        $section->refresh();

        $this->assertFalse($section->needs_manual_review);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
        Bus::assertDispatched(PrepareSectionPublicationCandidates::class);
    }

    #[Test]
    public function it_requires_speaker_for_childrens_talk_with_no_existing_speaker(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
        ]);

        $this->expectException(ValidationException::class);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::ShortTalk->value, 'title' => "Children's Talk"]],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => '']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Speaker,
        );
    }

    #[Test]
    public function it_uses_section_defaults_when_no_edits_provided_for_section(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'title' => 'Welcome',
            'needs_manual_review' => true,
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $section->refresh();

        $this->assertSame(ServiceSectionType::Welcome, $section->section_type);
        $this->assertSame('Welcome', $section->title);
    }

    #[Test]
    public function it_persists_even_when_section_is_no_longer_a_review_candidate(): void
    {
        // The component guards against this with isReviewCandidate() before calling the action.
        // The action itself does not re-check — it always persists whatever is passed.
        // This test documents that contract so the gatekeeper responsibility is explicit.
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'title' => 'Old Title',
            'needs_manual_review' => false,
            'confidence' => 0.99,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::Prayer->value, 'title' => 'Updated Title']],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $section->refresh();

        $this->assertSame(ServiceSectionType::Prayer, $section->section_type);
        $this->assertSame('Updated Title', $section->title);
    }

    #[Test]
    public function it_records_the_confirmed_talk_type_with_who_and_when_beside_the_proposal(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'childrens_talk']]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::ShortTalk->value, 'title' => 'Mission update', 'talk_type' => 'partner_update']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );

        $talkType = $section->refresh()->metadata?->talkType;

        $this->assertSame(TalkType::ChildrensTalk, $talkType?->proposed);
        $this->assertSame(TalkType::PartnerUpdate, $section->publicationTalkType());
        $this->assertSame($this->admin->id, $talkType?->reviewed['user_id'] ?? null);
        $this->assertNotEmpty($talkType?->reviewed['at'] ?? null);
    }

    #[Test]
    public function an_accepted_series_is_a_reviewed_fact_distinct_from_the_proposed_series(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'childrens_talk', 'proposed_series' => 'Names of God']]);
        $before = $section->classificationSignature();

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'El Shaddai', 'talk_type' => 'childrens_talk', 'talk_series' => '  Names of God ']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );

        $section->refresh();
        $record = $section->metadata?->toArray()['talk_type'];
        $this->assertSame('Names of God', $record['reviewed']['series']);
        $this->assertSame($this->admin->id, $record['reviewed']['user_id']);
        $this->assertSame('Names of God', $record['proposed_series']);
        $this->assertSame('Names of God', $section->publicationTalkSeries());
        $this->assertNotSame($before, $section->classificationSignature());
    }

    #[Test]
    public function a_proposed_series_alone_is_never_a_reviewed_series(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'childrens_talk', 'proposed_series' => 'Names of God']]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'El Shaddai', 'talk_type' => 'childrens_talk']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );

        $this->assertNull($section->refresh()->publicationTalkSeries());
        $this->assertArrayNotHasKey('series', $section->metadata?->talkType?->reviewed ?? []);
    }

    #[Test]
    public function an_accepted_series_does_not_publish_without_a_reviewed_type(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'childrens_talk']]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk', 'talk_series' => 'Names of God']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );
        $this->assertNull($section->refresh()->publicationTalkSeries());

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk', 'talk_type' => 'none', 'talk_series' => 'Names of God']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );
        $this->assertNull($section->refresh()->publicationTalkSeries());
    }

    #[Test]
    public function saving_again_keeps_the_series_and_the_approval_identity_and_a_blank_clears_it(): void
    {
        $section = $this->shortTalk(['talk_type' => ['reviewed' => ['value' => 'childrens_talk', 'series' => 'Names of God']]]);
        $edit = ['section_type' => 'short_talk', 'title' => 'El Shaddai'];

        $this->action->execute($section, [$section->id => $edit], [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']], $this->admin->id, SectionReviewQuestion::TalkType);
        $this->assertSame('Names of God', $section->refresh()->publicationTalkSeries());
        $signature = $section->classificationSignature();

        $this->action->execute($section, [$section->id => $edit + ['talk_series' => 'Names of God']], [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']], $this->admin->id, SectionReviewQuestion::TalkType);
        $unchanged = $section->refresh()->classificationSignature();

        $this->action->execute($section, [$section->id => $edit + ['talk_series' => '']], [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']], $this->admin->id, SectionReviewQuestion::TalkType);
        $this->assertNull($section->refresh()->publicationTalkSeries());
        $this->assertNotSame($unchanged, $section->classificationSignature());
        $this->assertSame($signature, $unchanged);
    }

    #[Test]
    public function a_later_proposal_cannot_overwrite_a_reviewed_series(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'childrens_talk', 'proposed_series' => 'Names of God']]);
        $section->update(['start_time' => 100, 'end_time' => 140, 'duration' => 40]);
        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'El Shaddai', 'talk_type' => 'childrens_talk', 'talk_series' => 'Names of God']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );
        $section->refresh();
        $signature = $section->classificationSignature();

        $input = app(TalkTypeInputBuilder::class)->build($section, ['classifier' => 'b5']);
        $outcome = app(ProposeTalkType::class)->persist($input, new TalkTypeProposal(
            proposed: TalkType::ChurchUpdate, proposedSeries: 'Animals in the Bible', disposition: 'proposed',
            confidence: 0.9, reasons: ['rule'], decidedBy: 'rule', ruleId: 'fixture',
        ));

        $this->assertSame('stored', $outcome);
        $section->refresh();
        $this->assertSame('Animals in the Bible', $section->metadata?->talkType?->proposal()?->proposedSeries);
        $this->assertSame('Names of God', $section->publicationTalkSeries());
        $this->assertSame(TalkType::ChildrensTalk, $section->publicationTalkType());
        $this->assertSame($signature, $section->classificationSignature());
    }

    /**
     * Decision identity (service review backlog plan, December 10 §1): naming the speaker settles both
     * speaker reasons and every review flag the save confirms; the talk type is a second answer.
     */
    #[Test]
    public function naming_the_speaker_settles_both_speaker_reasons_and_the_type_and_placement_are_separate_answers(): void
    {
        config(['media-processing.speaker_identification.provider' => 'resemblyzer', 'media-processing.speaker_identification.model_version' => 'v1.0']);
        SpeakerProfile::factory()->create(['provider' => 'resemblyzer', 'model_version' => 'v1.0']);
        $section = $this->shortTalk([
            'review_flags' => ['talk_speaker_review', 'structure_ensemble_disagrees'],
            'talk_speaker' => ['predicted' => ['outcome' => 'no_match']],
            'talk_type' => ['proposed' => 'testimony'],
        ]);
        $reasons = fn (): array => collect(app(ServiceReviewInventoryQuery::class)->recordsFor($section->refresh(), PendingApplication::none()))
            ->map(fn (array $record): string => $record['reason'].($record['detail'] === null ? '' : ':'.$record['detail']))->sort()->values()->all();
        $this->assertSame(['needs_manual_review:structure_ensemble_disagrees', 'needs_manual_review:talk_speaker_review', 'speaker_review', 'talk_type_review'], $reasons());

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Speaker,
        );
        $this->assertSame(['needs_manual_review:structure_ensemble_disagrees', 'talk_type_review'], $reasons());

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk', 'talk_type' => 'testimony']],
            speakerEdits: [],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );
        $this->assertSame(['needs_manual_review:structure_ensemble_disagrees'], $reasons());

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk']],
            speakerEdits: [],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::StartPoint,
        );
        $this->assertSame(['needs_manual_review:structure_ensemble_end_unconfirmed'], $reasons());

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk']],
            speakerEdits: [],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::EndPoint,
        );
        $this->assertFalse(app(ServiceReviewDashboardQuery::class)->isReviewCandidate($section->refresh()));
    }

    /** December 16 step 2: "not a talk" is answered without inventing a speaker. */
    #[Test]
    public function not_a_talk_is_saved_without_a_speaker_beside_an_unnamed_family_talk_that_still_needs_one(): void
    {
        $this->activeSpeakerProfiles();
        $notATalk = $this->shortTalk([
            'review_flags' => ['talk_speaker_review'],
            'talk_speaker' => ['predicted' => ['outcome' => 'no_match']],
            'talk_type' => ['proposed' => 'childrens_talk'],
        ]);
        $familyTalk = $this->shortTalk(['talk_speaker' => ['predicted' => ['outcome' => 'no_match']]]);

        $this->action->execute(
            section: $notATalk,
            sectionEdits: [$notATalk->id => ['section_type' => 'short_talk', 'title' => 'Show and tell', 'talk_type' => 'none']],
            speakerEdits: [$notATalk->id => ['preacher_id' => '', 'speaker_name' => '']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );

        $notATalk->refresh();
        $this->assertTrue($notATalk->isWithheldTalk());
        $this->assertNull($notATalk->publicationTalkSpeaker(), 'no speaker is invented');
        $this->assertSame('no_match', $notATalk->metadata->toArray()['talk_speaker']['predicted']['outcome'], 'the prediction is kept');
        $this->assertFalse($this->isCandidate($notATalk));

        $this->action->execute(
            section: $familyTalk,
            sectionEdits: [$familyTalk->id => ['section_type' => 'short_talk', 'title' => "Children's talk", 'talk_type' => 'childrens_talk']],
            speakerEdits: [$familyTalk->id => ['preacher_id' => '', 'speaker_name' => '']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );

        try {
            $this->action->execute(
                section: $familyTalk,
                sectionEdits: [$familyTalk->id => ['section_type' => 'short_talk', 'title' => "Children's talk"]],
                speakerEdits: [$familyTalk->id => ['preacher_id' => '', 'speaker_name' => '']],
                userId: $this->admin->id,
                answering: SectionReviewQuestion::Speaker,
            );
            $this->fail('A family talk still needs a speaker.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('speaker_name', $exception->errors());
        }
        $this->assertContains('speaker_review', $this->inventoryReasons($familyTalk->refresh()));
    }

    /** A talk confirmed "not a talk" automatically (T11) stops asking who gave it; other holds stay. */
    #[Test]
    public function an_automatic_not_a_talk_settles_only_the_speaker_question(): void
    {
        $this->activeSpeakerProfiles();
        $section = $this->shortTalk([
            'review_flags' => ['transcript_repetition_suspect', 'talk_speaker_review'],
            'review_reason' => 'talk_speaker_no_match',
            'talk_speaker' => ['predicted' => ['outcome' => 'no_match']],
            'talk_type' => ['proposed' => null, 'disposition' => 'not_a_talk', 'proposal_status' => 'completed'],
        ]);
        $onlySpeaker = $this->shortTalk([
            'review_flags' => ['talk_speaker_review'],
            'talk_speaker' => ['predicted' => ['outcome' => 'no_match']],
            'talk_type' => ['proposed' => null, 'disposition' => 'not_a_talk', 'proposal_status' => 'completed'],
        ]);

        app(ProposeTalkType::class)->confirmStored($section->id);
        app(ProposeTalkType::class)->confirmStored($onlySpeaker->id);

        $section->refresh();
        $this->assertTrue($section->isWithheldTalk());
        $this->assertSame(['transcript_repetition_suspect'], $section->metadata->reviewFlags);
        $this->assertTrue($section->needs_manual_review, 'an independent hold stays');
        $this->assertArrayNotHasKey('review_reason', $section->metadata->toArray());
        $this->assertSame('no_match', $section->metadata->toArray()['talk_speaker']['predicted']['outcome']);
        $this->assertSame(['needs_manual_review:transcript_repetition_suspect'], $this->inventoryReasons($section));
        $this->assertFalse($onlySpeaker->refresh()->needs_manual_review);
        $this->assertFalse($this->isCandidate($onlySpeaker));
    }

    /** T13: the stored proposal is confirmed from the section's own recorded words. */
    #[Test]
    public function a_stored_partner_update_is_confirmed_only_with_a_recorded_report(): void
    {
        $proposal = ['proposed' => 'partner_update', 'structure_proposed' => 'partner_update', 'confidence' => 0.99, 'proposal_status' => 'completed',
            'disposition' => 'proposed', 'signals' => ['conflicts' => [], 'role_features' => ['separate_main_address' => true]]];
        $report = $this->shortTalk(['talk_type' => $proposal, 'transcript' => str_repeat('News from the mission field today. ', 30)]);
        $introduction = $this->shortTalk(['talk_type' => $proposal, 'transcript' => 'Malcolm will now give us an update, so we need to cut the streaming. Thank you.']);

        app(ProposeTalkType::class)->confirmStored($report->id);
        app(ProposeTalkType::class)->confirmStored($introduction->id);

        $this->assertSame(TalkType::PartnerUpdate, $report->refresh()->publicationTalkType());
        $this->assertSame('T13', $report->metadata->talkType->reviewed['rule']);
        $this->assertNull($introduction->refresh()->publicationTalkType());
    }

    /** T15: the type question closes on a talk under a minute; the fragment question stays. */
    #[Test]
    public function a_stored_talk_under_a_minute_is_withheld_but_still_asked_whether_it_is_whole(): void
    {
        $this->activeSpeakerProfiles();
        $metadata = [
            'review_flags' => [ServiceStructureValidator::FLAG_TALK_FRAGMENT, 'talk_speaker_review'],
            'talk_speaker' => ['predicted' => ['outcome' => 'no_match']],
            'talk_type' => ['proposed' => 'childrens_talk', 'confidence' => 0.91, 'disposition' => 'proposed',
                'proposal_status' => 'completed', 'signals' => ['conflicts' => []]],
        ];
        $short = $this->shortTalk($metadata);
        $short->update(['start_time' => 100.0, 'end_time' => 138.2, 'duration' => 38.2]);
        $long = $this->shortTalk($metadata);
        $long->update(['start_time' => 100.0, 'end_time' => 160.0, 'duration' => 60.0]);

        app(ProposeTalkType::class)->confirmStored($short->id);
        app(ProposeTalkType::class)->confirmStored($long->id);

        $short->refresh();
        $this->assertTrue($short->isWithheldTalk());
        $this->assertSame('T15', $short->metadata->talkType->reviewed['rule']);
        $this->assertSame([ServiceStructureValidator::FLAG_TALK_FRAGMENT], $short->metadata->reviewFlags);
        $this->assertTrue($short->needs_manual_review, 'the fragment question is still asked');
        $this->assertNull($long->refresh()->metadata->talkType->reviewed);
    }

    /** G14: a talk with a confirmed non-testimony type and a named speaker needs no approval. */
    #[Test]
    public function answering_the_last_question_on_a_pending_talk_hands_it_to_automatic_publication(): void
    {
        $section = $this->pendingTalk();

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk', 'talk_type' => 'childrens_talk']],
            speakerEdits: [],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::TalkType,
        );
        Bus::assertNotDispatched(AutoPublishServiceSection::class);

        $this->action->execute(
            section: $section->refresh(),
            sectionEdits: [$section->id => ['section_type' => 'short_talk', 'title' => 'A talk']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
            answering: SectionReviewQuestion::Speaker,
        );

        Bus::assertDispatched(AutoPublishServiceSection::class, fn (AutoPublishServiceSection $job): bool => $job->serviceSectionId === $section->id && ! $job->publishWithinChain);
    }

    #[Test]
    public function an_answer_that_still_needs_approval_leaves_a_pending_talk_for_approval(): void
    {
        $testimony = $this->pendingTalk();
        $untyped = $this->pendingTalk();

        $this->action->execute(
            section: $testimony,
            sectionEdits: [$testimony->id => ['section_type' => 'short_talk', 'title' => 'A talk', 'talk_type' => 'testimony']],
            speakerEdits: [$testimony->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );
        $this->action->execute(
            section: $untyped,
            sectionEdits: [$untyped->id => ['section_type' => 'short_talk', 'title' => 'A talk']],
            speakerEdits: [$untyped->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );

        Bus::assertNotDispatched(AutoPublishServiceSection::class);
    }

    #[Test]
    public function saving_without_a_talk_type_leaves_it_unconfirmed(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'testimony']]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::ShortTalk->value, 'title' => 'A talk']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );

        $this->assertNull($section->refresh()->publicationTalkType());
    }

    #[Test]
    public function the_sermon_is_not_a_talk_type_a_short_talk_can_take(): void
    {
        $section = $this->shortTalk();

        $this->expectException(ValidationException::class);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::ShortTalk->value, 'title' => 'A talk', 'talk_type' => 'sermon']],
            speakerEdits: [$section->id => ['preacher_id' => '', 'speaker_name' => 'Visiting Speaker']],
            userId: $this->admin->id,
        );
    }

    #[Test]
    public function retyping_away_from_a_short_talk_drops_the_talk_type(): void
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'testimony', 'reviewed' => ['value' => 'testimony']]]);

        $this->action->execute(
            section: $section,
            sectionEdits: [$section->id => ['section_type' => ServiceSectionType::Prayer->value, 'title' => 'Prayer']],
            speakerEdits: [],
            userId: $this->admin->id,
        );

        $this->assertArrayNotHasKey('talk_type', $section->refresh()->metadata?->toArray() ?? []);
    }

    #[Test]
    public function reviewing_sermon_membership_records_the_selection_and_keeps_an_existing_content_hold(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 400]);
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon, 'title' => 'Held sermon', 'start_time' => 100, 'end_time' => 300,
            'needs_manual_review' => true, 'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG]]]);
        $reading = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading, 'start_time' => 10, 'end_time' => 90, 'needs_manual_review' => false]);
        $resolver = app(SermonExtractionPlanResolver::class);
        $composition = $resolver->compose($log);
        $this->action->execute($sermon->fresh(), [$sermon->id => [
            'sermon_section_ids' => "{$reading->id}, {$sermon->id}",
            'sermon_composition_identity' => $composition['input_identity'],
        ]], [], $this->admin->id);

        $this->assertSame([$reading->id, $sermon->id], $log->fresh()->processing_metadata->raw['sermon_composition']['selected_section_ids']);
        $this->assertContains(HoldSectionForContentReview::FLAG, $sermon->fresh()->metadata->reviewFlags);
        $this->assertTrue($resolver->resolve($log->fresh())['metadata']['requires_review']);
        $this->assertSame('sermon_section_content_held', $resolver->resolve($log->fresh())['metadata']['reason']);
    }

    #[Test]
    public function retyping_a_selected_reading_recomposes_the_sermon_immediately(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 400]);
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon, 'start_time' => 100, 'end_time' => 300,
            'needs_manual_review' => false, 'metadata' => ['sermon_reference' => 'John 3:16']]);
        $reading = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading, 'start_time' => 10, 'end_time' => 90,
            'metadata' => ['reading_reference' => 'John 3:16'], 'needs_manual_review' => true]);
        $resolver = app(SermonExtractionPlanResolver::class);
        $composition = $resolver->compose($log);
        $resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], $this->admin->id);

        $this->action->execute($reading, [$reading->id => ['section_type' => ServiceSectionType::Other->value, 'title' => 'Introduction']], [], $this->admin->id);

        $current = $log->fresh()->processing_metadata->raw['sermon_composition'];
        $this->assertNotSame($composition['input_identity'], $current['input_identity']);
        $this->assertSame([$sermon->id], $current['selected_section_ids']);
    }

    #[Test]
    public function removing_the_only_sermon_invalidates_its_stored_composition(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 400]);
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon, 'start_time' => 100, 'end_time' => 300,
            'needs_manual_review' => true]);
        app(SermonExtractionPlanResolver::class)->persistComposition($log);

        $this->action->execute($sermon->fresh(), [$sermon->id => ['section_type' => ServiceSectionType::Other->value, 'title' => 'Introduction']], [], $this->admin->id);

        $current = $log->fresh()->processing_metadata->raw['sermon_composition'];
        $this->assertSame([], $current['selected_section_ids']);
        $this->assertTrue($current['requires_review']);
    }

    private function activeSpeakerProfiles(): void
    {
        config(['media-processing.speaker_identification.provider' => 'resemblyzer', 'media-processing.speaker_identification.model_version' => 'v1.0']);
        SpeakerProfile::factory()->create(['provider' => 'resemblyzer', 'model_version' => 'v1.0']);
    }

    private function isCandidate(ServiceSection $section): bool
    {
        return app(ServiceReviewDashboardQuery::class)->reviewCandidateSectionsBaseQuery()->whereKey($section->id)->exists()
            || app(ServiceReviewDashboardQuery::class)->isReviewCandidate($section);
    }

    /** @return list<string> */
    private function inventoryReasons(ServiceSection $section): array
    {
        return collect(app(ServiceReviewInventoryQuery::class)->recordsFor($section, PendingApplication::none()))
            ->map(fn (array $record): string => $record['reason'].($record['detail'] === null ? '' : ':'.$record['detail']))
            ->sort()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function pendingTalk(): ServiceSection
    {
        $section = $this->shortTalk(['talk_type' => ['proposed' => 'childrens_talk']]);
        Bus::fake([PrepareSectionPublicationCandidates::class, AutoPublishServiceSection::class]);
        $section->update(['publication_status' => ServiceSectionPublicationStatus::PendingApproval, 'needs_manual_review' => false]);

        return $section->refresh();
    }

    private function shortTalk(array $metadata = []): ServiceSection
    {
        Bus::fake([PrepareSectionPublicationCandidates::class]);

        return ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => $metadata,
        ]);
    }
}
