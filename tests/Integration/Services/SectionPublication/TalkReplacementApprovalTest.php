<?php

declare(strict_types=1);

namespace Tests\Integration\Services\SectionPublication;

use App\Actions\HoldSectionForContentReview;
use App\Actions\Publication\ReplacePublishedTalk;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSectionMetadata;
use App\Data\SourceMediaCapabilities;
use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Queries\ReviewInboxQuery;
use App\Queries\ServiceReviewDashboardQuery;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkReplacementApproval;
use App\Services\Media\Audio\ServiceTranscriptReader;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Sermon\SermonCreationService;
use App\Support\PublicationCandidate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

final class TalkReplacementApprovalTest extends TestCase
{
    use DatabaseTransactions;

    private ServiceSection $talk;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class]]);
        $run = MediaProcessingLog::factory()->livestream()->processing()->create(['file_hash' => str_repeat('a', 64)]);
        $metadata = [
            'talk_speaker' => ['reviewed' => ['preacher_name' => 'Speaker', 'source' => 'manual']],
            'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
        ];
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_sermon_id' => Sermon::factory(),
            'start_time' => 10, 'end_time' => 30,
            'confidence' => 0.99, 'needs_manual_review' => false,
            'asset_disk' => 'public', 'extracted_audio_path' => 'new.mp3', 'extracted_video_path' => 'new.mp4',
            'metadata' => $metadata,
        ])->refresh();
        $cut = static fn (): array => [
            ...PublicationCandidateFixture::current(AudioProfile::Speech),
            'processing_id' => $run->processing_id,
            'source_file_hash' => $run->stagedSourceFileHash(),
            'media_signature' => $talk->mediaSignature(),
            'segments' => [['start_time' => 10, 'end_time' => $talk->end_time]],
        ];
        $metadata['publication'] = ['approved_signature' => $talk->classificationSignature()];
        $metadata['moved_from'] = [
            'start_time' => 10, 'end_time' => 30,
            'published_sermon_id' => $talk->published_sermon_id,
            'classification' => $talk->classificationSignaturePayload(),
            'publication' => $metadata['publication'],
            'extraction' => $cut(),
        ];
        $talk->end_time = 31;
        $talk->duration = 21;
        $metadata['publication_candidate_extraction'] = $cut();
        $talk->update(['metadata' => $metadata]);
        Storage::disk('public')->put('new.mp3', 'audio');
        Storage::disk('public')->put('new.mp4', 'video');
        $this->talk = PublicationCandidateFixture::recordDigests($talk);
        $this->id = (string) PublicationCandidate::id($this->talk);
        $reader = $this->createStub(ServiceTranscriptReader::class);
        $reader->method('tryRead')->willReturn(new ChurchServiceTranscript([['start' => 10.0, 'end' => 29.0, 'text' => 'Talk']], 60.0, 'sidecar'));
        $this->instance(ServiceTranscriptReader::class, $reader);
    }

    private function prepareReplacement(float $plannedEnd = 31.0, bool $audioOnly = false): void
    {
        config(['media-processing.storage.sermon_disk' => 'public', 'media-processing.section_publishing.enabled' => true]);
        $run = $this->talk->processingLog;
        $run->update(['extracted_date' => '2026-01-11', 'extracted_service' => SermonService::Morning]);
        if ($audioOnly) {
            $run->putSourceCapabilities(new SourceMediaCapabilities(true, 0, 'mp3', 48000, 2, SourceMediaCapabilities::PICTURE_ABSENT, null, null, 60.0));
            $this->talk->update(['output_media_kind' => MediaOutputKind::Audio, 'extracted_video_path' => null]);
            $this->talk = PublicationCandidateFixture::recordDigests($this->talk);
        }
        $this->talk->publishedSermon->update([
            'date' => '2026-01-11', 'service' => SermonService::Morning,
            'livestream_processing_id' => $run->processing_id, 'content_type' => TalkType::ChildrensTalk,
            'audio_file_path' => 'old.mp3', 'video_file_path' => $audioOnly ? null : 'old.mp4',
        ]);
        Storage::disk('public')->put('old.mp3', 'old audio');
        Storage::disk('public')->put('old.mp4', 'old video');
        $old = clone $this->talk;
        $old->extracted_audio_path = 'old.mp3';
        $old->extracted_video_path = $audioOnly ? null : 'old.mp4';
        $metadata = $this->talk->metadata->toArray();
        $metadata['moved_from']['audio_path'] = 'old.mp3';
        $metadata['moved_from']['video_path'] = $old->extracted_video_path;
        $metadata['moved_from']['extraction'][PublicationCandidate::DIGESTS_KEY] = PublicationCandidate::digests($old, 'public');
        $this->talk->update(['metadata' => $metadata]);
        if (! $audioOnly) {
            $outputs = app(RecordedVideoOutput::class);
            $outputs->record($run, 'section_'.$this->talk->id, 'public', 'old.mp4', $outputs->provenance($run));
            $outputs->record($run, 'talk_replacement_'.$this->talk->id, 'public', 'new.mp4', $outputs->provenance($run));
        }
        $timings = $this->createStub(OutputEdgeWordTimings::class);
        $timings->method('bankedWindows')->willReturn([['start' => 29.0, 'end' => 32.0, 'words' => []]]);
        $this->instance(OutputEdgeWordTimings::class, $timings);
        $plans = $this->createStub(CueSafeExtractionPlan::class);
        $plans->method('forSection')->willReturn([
            'segments' => [['start_time' => 10.0, 'end_time' => $plannedEnd]],
            'cue_edge_widening' => [], 'audio_fade_out' => null,
        ]);
        $this->instance(CueSafeExtractionPlan::class, $plans);
    }

    private function replace(): ?string
    {
        return app(ReplacePublishedTalk::class)->execute($this->talk->media_processing_log_id, $this->talk->id, $this->id);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function preparation_replaces_only_a_verified_talk_and_records_a_question_for_gained_words(bool $silent): void
    {
        $this->prepareReplacement();
        if (! $silent) {
            $timings = $this->createStub(OutputEdgeWordTimings::class);
            $timings->method('bankedWindows')->willReturn([['start' => 29.0, 'end' => 32.0, 'words' => [
                ['start' => 30.2, 'end' => 30.6, 'word' => 'Amen'],
            ]]]);
            $this->instance(OutputEdgeWordTimings::class, $timings);
        }

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $this->app->call([new PrepareSectionPublicationCandidates($this->talk->processingLog), 'handle'], ['videoExtractor' => $extractor]);

        $this->talk->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::Published, $this->talk->publication_status);
        $metadata = $this->talk->metadata->raw;
        if ($silent) {
            $this->assertSame('sermons/audio/'.$this->id.'_new.mp3', $this->talk->publishedSermon->audio_file_path);
            $this->assertArrayNotHasKey('talk_replacement_review', $metadata);

            return;
        }

        $this->assertSame('old.mp3', $this->talk->publishedSermon->audio_file_path);
        $this->assertSame('speech_changed', $metadata['talk_replacement_review']['reason']);
        $this->assertSame($this->id, $metadata['talk_replacement_review']['candidate_id']);
        $this->assertSame(['Amen'], $metadata['publication_candidate_extraction']['talk_speech_change']['changes'][0]['words']);
    }

    private function askForDecision(): string
    {
        $this->prepareReplacement();
        $words = $this->createStub(OutputEdgeWordTimings::class);
        $words->method('bankedWindows')->willReturn([]);
        $this->instance(OutputEdgeWordTimings::class, $words);
        $this->assertSame('uncertain_speech', $this->replace());

        return $this->talk->refresh()->metadata->raw['talk_replacement_review']['id'];
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function review_page_decides_only_the_current_replacement(bool $replace): void
    {
        $service = ChurchService::factory()->create(['date' => '2026-01-11', 'service' => SermonService::Morning]);
        $this->talk->processingLog->update(['church_service_id' => $service->id]);
        $dashboard = app(ServiceReviewDashboardQuery::class);
        $before = $dashboard->reviewCandidateSectionCount();
        $inbox = app(ReviewInboxQuery::class);
        $count = $inbox->build()['counts']['sections'];
        $review = $this->askForDecision();
        $this->assertSame($count + 1, $inbox->build()['counts']['sections']);
        $this->assertSame($before + 1, $dashboard->reviewCandidateSectionCount());
        $this->assertNotNull($dashboard->batchApprovalSkipReason($this->talk));
        $this->assertFalse($dashboard->pendingPublicationApprovalsQuery()->whereKey($this->talk)->exists());
        $url = route('admin.services.section-publications.preview-audio', ['serviceSection' => $this->talk, 'candidate' => $this->id]);
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $oldUrl = $url.'&release='.$this->talk->published_sermon_id;
        $this->get($oldUrl)->assertRedirect(Storage::disk('public')->url('old.mp3'));
        $this->get($oldUrl.'0')->assertNotFound();
        $this->get($url)->assertRedirect(Storage::disk('public')->url('new.mp3'));
        $this->get(str_replace($this->id, $review, $url))->assertNotFound();
        $args = [$this->talk->media_processing_log_id, $this->talk->id, $this->id];
        $page = Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Should the new recording replace the published talk?')
            ->assertSee('Speech comparison unavailable')
            ->assertSee($oldUrl)->assertSee($url)
            ->assertDontSee('Publish this clip')
            ->call('decideTalkReplacement', ...[...$args, $this->id, $replace])
            ->assertSee('Keep published recording');
        $page->call('decideTalkReplacement', ...[...$args, $review, $replace])
            ->assertDontSee('Keep published recording');
        $this->get($url)->assertNotFound();
        $this->get($oldUrl)->assertNotFound();
        $this->assertSame($before, $dashboard->reviewCandidateSectionCount());
        $this->assertSame($replace ? 'sermons/audio/'.$this->id.'_new.mp3' : 'old.mp3', $this->talk->refresh()->publishedSermon->audio_file_path);
    }

    #[Test]
    public function comparison_shows_changed_words_and_a_speaker_hold_takes_precedence(): void
    {
        $service = ChurchService::factory()->create(['date' => '2026-01-11', 'service' => SermonService::Morning]);
        $this->talk->processingLog->update(['church_service_id' => $service->id]);
        $review = $this->askForDecision();
        $this->actingAs(User::factory()->admin()->create());
        $metadata = $this->talk->metadata->toArray();
        $metadata['publication_candidate_extraction']['talk_speech_change'] = ['reason' => 'speech_changed', 'changes' => [
            ['direction' => 'lost', 'start' => 10.25, 'end' => 11, 'words' => ['Good', 'morning'], 'uncertain' => false],
            ['direction' => 'gained', 'start' => 30, 'end' => 31, 'words' => ['Amen'], 'uncertain' => true],
        ]];
        $this->talk->update(['metadata' => $metadata]);
        $page = Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Lost', '10.25', 'Good morning', 'Gained', '30.00', 'Amen', 'Speech uncertain']);
        $metadata['review_flags'] = ['talk_speaker_review'];
        $this->talk->update(['metadata' => $metadata, 'needs_manual_review' => true]);
        $page->call('decideTalkReplacement', $this->talk->media_processing_log_id, $this->talk->id, $this->id, $review, false)
            ->assertSee('Who gave this talk?')->assertDontSee('Keep published recording');
        $this->assertNotNull(TalkReplacementApproval::pendingReview($this->talk->refresh()));
    }

    #[Test]
    public function a_held_reading_blocks_replacement_even_after_the_page_opens(): void
    {
        $service = ChurchService::factory()->create(['date' => '2026-01-11', 'service' => SermonService::Morning]);
        $this->talk->processingLog->update(['church_service_id' => $service->id]);
        $reading = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->talk->media_processing_log_id,
            'section_type' => ServiceSectionType::BibleReading,
            'start_time' => 0, 'end_time' => 10, 'needs_manual_review' => false,
        ]);
        $metadata = $this->talk->metadata->toArray();
        $metadata['reading_pairing'] = ['include' => true, 'reading_section_id' => $reading->id];
        $this->talk->metadata = ServiceSectionMetadata::fromArray($metadata);
        $metadata['publication_candidate_extraction']['media_signature'] = $this->talk->mediaSignature();
        $this->talk->update(['metadata' => $metadata]);
        $this->prepareReplacement();
        $this->assertNotNull($this->replace());
        $review = TalkReplacementApproval::pendingReview($this->talk->refresh());
        $this->assertNotNull($review);
        $this->actingAs(User::factory()->admin()->create());
        $page = Livewire::test(ShowChurchService::class, ['churchService' => $service])->assertSee('Keep published recording');
        $reading->update(['needs_manual_review' => true, 'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG]]]);
        $page->call('decideTalkReplacement', $this->talk->media_processing_log_id, $this->talk->id, $this->id, $review['id'], true);
        $this->assertSame('old.mp3', $this->talk->refresh()->publishedSermon->audio_file_path);
        $this->assertNotNull(TalkReplacementApproval::pendingReview($this->talk));
    }

    private function decide(string $reviewId, bool $replace = true): ?string
    {
        return app(ReplacePublishedTalk::class)->decide($this->talk->media_processing_log_id, $this->talk->id, $this->id, $reviewId, $replace);
    }

    #[Test]
    public function only_the_specific_pending_cut_can_be_approved_once(): void
    {
        $reviewId = $this->askForDecision();
        $this->actingAs($admin = User::factory()->admin()->create());
        $this->assertSame('awaiting_decision', $this->replace());
        $this->assertSame('review_changed', $this->decide($this->id));
        $this->assertNull($this->decide($reviewId));
        $this->assertSame('review_changed', $this->decide($reviewId));
        $this->talk->refresh();
        $record = $this->talk->metadata->raw['publication']['replacement_approval'];
        $this->assertSame($admin->id, $record['reviewed_by']);
        $this->assertSame($this->id, $record['candidate_id']);
        $this->assertSame('uncertain_speech', $record['reason']);
        $this->assertSame('sermons/audio/'.$this->id.'_new.mp3', $this->talk->publishedSermon->audio_file_path);
    }

    #[Test]
    public function keeping_the_old_release_ends_the_question_and_blocks_repeat_preparation_of_that_cut(): void
    {
        $reviewId = $this->askForDecision();
        $this->actingAs(User::factory()->admin()->create());
        $this->assertNull($this->decide($reviewId, false));
        $this->assertSame('release_kept', $this->replace());
        $this->assertSame('review_changed', $this->decide($reviewId));
        $this->assertSame('old.mp3', $this->talk->refresh()->publishedSermon->audio_file_path);
        $this->assertArrayNotHasKey('talk_replacement_review', $this->talk->metadata->raw);
    }

    #[Test]
    public function an_operator_cannot_override_a_hold_changed_bytes_or_a_changed_title(): void
    {
        $reviewId = $this->askForDecision();
        $this->actingAs(User::factory()->admin()->create());
        $this->talk->update(['needs_manual_review' => true]);
        $this->assertSame('the section has been held for manual review', $this->decide($reviewId));
        $this->talk->update(['needs_manual_review' => false]);
        Storage::disk('public')->put('new.mp3', 'changed');
        $this->assertSame('candidate_bytes_unverified', $this->decide($reviewId));
        $this->talk->update(['title' => 'Changed again']);
        $this->assertSame('review_changed', $this->decide($reviewId));
        $this->assertSame('old.mp3', $this->talk->refresh()->publishedSermon->audio_file_path);
    }

    #[Test]
    public function a_new_cut_invalidates_the_old_question_even_when_the_classification_is_unchanged(): void
    {
        $reviewId = $this->askForDecision();
        $this->actingAs(User::factory()->admin()->create());
        $this->assertSame($reviewId, TalkReplacementApproval::pendingReview($this->talk)['id']);
        $metadata = $this->talk->metadata->toArray();
        $metadata['publication_candidate_extraction']['candidate_id'] = (string) Str::uuid();
        $this->talk->update(['metadata' => $metadata]);

        $this->assertNull(TalkReplacementApproval::pendingReview($this->talk));
        $this->assertSame('review_changed', $this->decide($reviewId));
        $this->assertSame('review_changed', $this->decide($reviewId, false));
        $this->assertSame('old.mp3', $this->talk->refresh()->publishedSermon->audio_file_path);
    }

    #[Test]
    public function a_member_cannot_approve_a_replacement(): void
    {
        $reviewId = $this->askForDecision();
        $this->actingAs(User::factory()->create());
        $this->expectException(AuthorizationException::class);
        $this->decide($reviewId);
    }

    #[Test]
    public function a_verified_replacement_switches_the_same_talk_once_and_retains_the_old_files(): void
    {
        $this->prepareReplacement();
        $sermonId = $this->talk->published_sermon_id;
        $signature = $this->talk->metadata->publication->approvedSignature;
        $this->assertNull($this->replace());
        $this->talk->refresh();
        $this->assertSame($sermonId, $this->talk->published_sermon_id);
        $this->assertSame($this->talk->classificationSignature(), $this->talk->metadata->publication->approvedSignature);
        $this->assertSame($signature, $this->talk->metadata->raw['publication']['carried_forward']['previous_signature']);
        $this->assertArrayNotHasKey('moved_from', $this->talk->metadata->raw);
        $this->assertSame('sermons/audio/'.$this->id.'_new.mp3', $this->talk->publishedSermon->audio_file_path);
        $path = 'sermons/sections/'.$this->talk->id.'/'.$this->id.'/video.mp4';
        $this->assertSame($path, $this->talk->publishedSermon->video_file_path);
        $this->assertSame($path, app(RecordedVideoOutput::class)->verified($this->talk->processingLog, 'section_'.$this->talk->id)['path']);
        $this->assertSame('old audio', Storage::disk('public')->get('old.mp3'));
        $this->assertSame('old video', Storage::disk('public')->get('old.mp4'));
        $this->assertSame('release_unverified', $this->replace());
    }

    #[Test]
    public function a_sound_only_replacement_gets_its_own_audio_path_and_no_video(): void
    {
        $this->prepareReplacement(audioOnly: true);
        $this->assertNull($this->replace());
        $sermon = $this->talk->refresh()->publishedSermon;
        $this->assertSame('sermons/audio/'.$this->id.'_new.mp3', $sermon->audio_file_path);
        $this->assertNull($sermon->video_file_path);
        $this->assertSame('old audio', Storage::disk('public')->get('old.mp3'));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function failure_during_the_second_copy_or_sermon_write_keeps_the_release_and_candidate_retryable(bool $copy): void
    {
        $this->prepareReplacement();
        $disk = Storage::disk('public');
        $signature = $this->talk->metadata->publication->approvedSignature;
        if ($copy) {
            $failing = Mockery::mock($disk);
            $failing->shouldReceive('put')->with('sermons/sections/'.$this->talk->id.'/'.$this->id.'/video.mp4', Mockery::any())
                ->once()->andReturnUsing(static fn (string $path, mixed $stream): bool => $disk->put($path, $stream));
            $failing->shouldReceive('put')->with('sermons/audio/'.$this->id.'_new.mp3', Mockery::any())->once()->andReturnFalse();
            Storage::set('public', $failing);
        } else {
            $service = $this->createMock(SermonCreationService::class);
            $service->expects($this->once())->method('createSermon')->willThrowException(new RuntimeException('write failed'));
            $this->instance(SermonCreationService::class, $service);
        }

        try {
            $this->replace();
            $this->fail('Replacement should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame($copy ? 'Unable to publish approved section asset to the public sermon disk' : 'write failed', $exception->getMessage());
        } finally {
            Storage::set('public', $disk);
            $this->app->forgetInstance(SermonCreationService::class);
        }

        $this->talk->refresh();
        $this->assertSame('old.mp3', $this->talk->publishedSermon->audio_file_path);
        $this->assertSame('old.mp4', $this->talk->publishedSermon->video_file_path);
        $this->assertSame($signature, $this->talk->metadata->publication->approvedSignature);
        $this->assertSame('old.mp4', app(RecordedVideoOutput::class)->verified($this->talk->processingLog, 'section_'.$this->talk->id)['path']);
        $this->assertSame('new.mp4', app(RecordedVideoOutput::class)->verified($this->talk->processingLog, 'talk_replacement_'.$this->talk->id)['path']);
        $this->assertTrue(PublicationCandidate::bytesMatch($this->talk));
        $this->assertNull($this->replace());
    }

    #[Test]
    public function a_cancelled_run_cannot_change_the_release(): void
    {
        $this->prepareReplacement();
        $this->talk->processingLog->update(['status' => ProcessingStatus::Cancelled]);
        $this->assertSame('run_unavailable', $this->replace());
        $this->assertSame('old.mp3', $this->talk->publishedSermon->refresh()->audio_file_path);
    }

    #[Test]
    public function even_a_small_new_plan_change_or_altered_release_withholds_the_candidate(): void
    {
        $this->prepareReplacement(31.001);
        $this->assertSame('plan_changed', $this->replace());
        Storage::disk('public')->put('old.mp3', 'other');
        $this->assertSame('release_changed', $this->replace());
        $this->assertSame('old.mp3', $this->talk->publishedSermon->refresh()->audio_file_path);
    }

    #[Test]
    #[TestWith(['silent', null])]
    #[TestWith(['missing', 'uncertain_speech'])]
    #[TestWith(['word', 'speech_changed'])]
    public function it_rechecks_current_evidence_without_changing_approval(string $evidence, ?string $expected): void
    {
        $timings = $this->createMock(OutputEdgeWordTimings::class);
        $words = $evidence === 'word' ? [['start' => 29.8, 'end' => 30.1, 'word' => 'Amen']] : [];
        $timings->expects($this->once())->method('bankedWindows')->willReturn($evidence === 'missing' ? [] : [
            ['start' => 29.0, 'end' => 32.0, 'words' => $words],
        ]);
        $this->instance(OutputEdgeWordTimings::class, $timings);
        $approved = $this->talk->metadata->publication->approvedSignature;
        $this->assertNotSame($approved, $this->talk->classificationSignature());
        $this->assertSame($expected, app(TalkReplacementApproval::class)->reasonToWithhold($this->talk, $this->id));
        $this->assertFalse($this->talk->isDirty());
        $this->assertSame($approved, $this->talk->refresh()->metadata->publication->approvedSignature);
    }

    #[Test]
    #[TestWith(['talk_type.reviewed.series', 'New series', 'classification_changed'])]
    #[TestWith(['talk_speaker.reviewed.preacher_name', 'Changed', 'classification_changed'])]
    #[TestWith(['publication.approved_signature', null, 'approval_unverified'])]
    #[TestWith(['moved_from.extraction.source_file_hash', null, 'media_changed'])]
    #[TestWith(['moved_from.extraction.audio_treatment.settings', [], 'media_changed'])]
    #[TestWith(['publication_candidate_extraction.media_signature', 'stale', 'candidate_stale'])]
    #[TestWith(['moved_from.published_sermon_id', null, 'release_unverified'])]
    public function changed_facts_block_carry_forward(string $path, mixed $value, string $reason): void
    {
        $metadata = $this->talk->metadata->toArray();
        data_set($metadata, $path, $value);
        $this->talk->metadata = ServiceSectionMetadata::fromArray($metadata);
        $this->assertSame($reason, app(TalkReplacementApproval::class)->reasonToWithhold($this->talk, $this->id));
    }

    #[Test]
    public function a_redraw_cannot_carry_approval_to_another_title_or_item(): void
    {
        $approval = app(TalkReplacementApproval::class);
        $renamed = clone $this->talk;
        $renamed->title = 'A different title';
        $this->assertSame('classification_changed', $approval->reasonToWithhold($renamed, $this->id));

        $this->talk->church_service_item_id = ($this->talk->church_service_item_id ?? 0) + 1;
        $this->assertSame('classification_changed', $approval->reasonToWithhold($this->talk, $this->id));
    }

    #[Test]
    public function candidate_identity_holds_bytes_and_quarantine_remain_binding(): void
    {
        $approval = app(TalkReplacementApproval::class);
        $this->assertSame('candidate_unverified', $approval->reasonToWithhold($this->talk, 'old'));
        $this->talk->needs_manual_review = true;
        $this->assertSame('the section has been held for manual review', $approval->reasonToWithhold($this->talk, $this->id));
        $this->talk->needs_manual_review = false;
        Storage::disk('public')->put('new.mp3', 'other');
        $this->assertSame('candidate_bytes_unverified', $approval->reasonToWithhold($this->talk, $this->id));
        $this->talk->publishedSermon->publication_state = SermonPublicationState::Quarantined;
        $this->assertSame('release_unverified', $approval->reasonToWithhold($this->talk, $this->id));
    }
}
