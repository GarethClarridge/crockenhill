<?php

declare(strict_types=1);

namespace Tests\Integration\Services\SectionPublication;

use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\ProcessingIntent;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\ExtractedSectionMediaChecker;
use App\Services\ChurchService\SectionPublication\ShortTalkBoundaryEvidenceService;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\Preacher\TalkSpeakerService;
use App\Services\Processing\MediaProcessingIdentityResolver;
use App\Services\Sermon\SermonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

class TalkPublicationHandlerTest extends TestCase
{
    use RefreshDatabase;

    private TalkPublicationHandler $handler;

    private MockInterface $talkSpeakerService;

    private MockInterface $sermonCreationService;

    private MockInterface $identityResolver;

    private MockInterface $publicationTransitions;

    private MockInterface $shortTalkBoundaryEvidence;

    protected function setUp(): void
    {
        parent::setUp();

        $this->talkSpeakerService = Mockery::mock(TalkSpeakerService::class);
        $this->sermonCreationService = Mockery::mock(SermonCreationService::class);
        $this->identityResolver = Mockery::mock(MediaProcessingIdentityResolver::class);
        $this->publicationTransitions = Mockery::mock(ServiceSectionPublicationTransitionService::class);
        $this->publicationTransitions->shouldReceive('canTransition')->byDefault()->andReturnTrue();
        $this->shortTalkBoundaryEvidence = Mockery::mock(ShortTalkBoundaryEvidenceService::class);

        $this->handler = new TalkPublicationHandler(
            $this->talkSpeakerService,
            $this->sermonCreationService,
            $this->identityResolver,
            $this->publicationTransitions,
            app(ExtractedSectionMediaChecker::class),
            $this->shortTalkBoundaryEvidence,
            app(TalkReadingPairing::class),
        );
    }

    #[Test]
    public function it_requires_audio_extraction(): void
    {
        $this->assertTrue($this->handler->requiresAudioExtraction());
    }

    #[Test]
    public function it_requires_approval(): void
    {
        $this->assertTrue($this->handler->requiresApproval(ServiceSection::factory()->make()));
    }

    #[Test]
    public function approval_is_skipped_only_for_a_resolved_non_testimony_type_with_a_resolved_speaker(): void
    {
        $speaker = ['reviewed' => ['preacher_name' => 'A. Speaker', 'source' => 'manual']];
        $make = fn (array $metadata): ServiceSection => ServiceSection::factory()->make([
            'section_type' => ServiceSectionType::ShortTalk, 'metadata' => $metadata,
        ]);

        $this->assertTrue($this->handler->requiresApproval($make(['talk_speaker' => $speaker])), 'no type');
        $this->assertTrue($this->handler->requiresApproval($make(['talk_type' => ['reviewed' => ['value' => 'childrens_talk']]])), 'no speaker');
        $this->assertTrue($this->handler->requiresApproval($make(['talk_type' => ['reviewed' => ['value' => 'testimony']], 'talk_speaker' => $speaker])), 'testimony withheld by G10');
        $this->assertFalse($this->handler->requiresApproval($make(['talk_type' => ['reviewed' => ['value' => 'childrens_talk']], 'talk_speaker' => $speaker])));
    }

    #[Test]
    public function a_withheld_short_talk_is_not_eligible(): void
    {
        $section = ServiceSection::factory()->make([
            'section_type' => ServiceSectionType::ShortTalk, 'confidence' => 0.99,
            'metadata' => ['talk_type' => ['reviewed' => ['value' => 'none', 'source' => 'automatic']]],
        ]);
        $this->assertFalse($this->handler->isEligible($section));

        $section->metadata = ServiceSectionMetadata::fromArray(['talk_type' => ['reviewed' => ['value' => 'childrens_talk']]]);
        $this->assertTrue($this->handler->isEligible($section));
    }

    #[Test]
    public function it_checks_reusable_media_requires_both_video_and_audio(): void
    {
        Storage::fake('public');

        $section = ServiceSection::factory()->create([
            'extracted_video_path' => null,
            'extracted_audio_path' => null,
            'extracted_at' => null,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->assertFalse($this->handler->hasReusableExtractedMedia($section));
    }

    #[Test]
    public function it_checks_reusable_media_passes_when_both_paths_exist_on_disk(): void
    {
        Storage::fake('public');

        $videoPath = 'section-publications/1-abcdef0123456789/video.mp4';
        $audioPath = 'section-publications/1-abcdef0123456789/audio.mp3';

        Storage::disk('public')->put($videoPath, 'video-content');
        Storage::disk('public')->put($audioPath, 'audio-content');

        $section = ServiceSection::factory()->create([
            'extracted_video_path' => $videoPath,
            'extracted_audio_path' => $audioPath,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->assertTrue($this->handler->hasReusableExtractedMedia($section));
    }

    #[Test]
    public function it_checks_eligibility_based_on_confidence_configuration(): void
    {
        config(['media-processing.section_publishing.require_high_confidence' => true]);

        $highConfidence = ServiceSection::factory()->create([
            'confidence' => 0.90,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $lowConfidence = ServiceSection::factory()->create([
            'confidence' => 0.50,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->assertTrue($this->handler->isEligible($highConfidence));
        $this->assertFalse($this->handler->isEligible($lowConfidence));
    }

    #[Test]
    public function it_is_eligible_regardless_of_confidence_when_high_confidence_not_required(): void
    {
        config(['media-processing.section_publishing.require_high_confidence' => false]);

        $lowConfidence = ServiceSection::factory()->create([
            'confidence' => 0.50,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->assertTrue($this->handler->isEligible($lowConfidence));
    }

    #[Test]
    public function after_extraction_runs_speaker_detection_for_childrens_talks(): void
    {
        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::ShortTalk->value,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->talkSpeakerService
            ->shouldReceive('detectAndStore')
            ->once()
            ->with($section);
        $this->shortTalkBoundaryEvidence
            ->shouldReceive('assess')
            ->once()
            ->with($section)
            ->andReturn([
                'candidate' => [
                    'kind' => 'inclusive',
                    'start_time' => (float) $section->start_time,
                    'end_time' => (float) $section->end_time,
                ],
            ]);

        $this->handler->afterExtraction($section);

        $this->assertSame(
            'inclusive',
            $section->metadata?->toArray()['short_talk_boundary']['candidate']['kind'] ?? null,
        );
    }

    #[Test]
    public function after_extraction_is_noop_for_non_childrens_talk_sections(): void
    {
        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::Sermon->value,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->talkSpeakerService
            ->shouldNotReceive('detectAndStore');
        $this->shortTalkBoundaryEvidence
            ->shouldNotReceive('assess');

        $this->handler->afterExtraction($section);
    }

    #[Test]
    public function on_section_removed_logs_warning_for_published_sections(): void
    {
        Log::spy();

        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::ShortTalk->value,
            'publication_status' => ServiceSectionPublicationStatus::Published->value,
        ]);

        $this->handler->onSectionRemoved($section);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message) => str_contains($message, 'Published service section removed'));
    }

    #[Test]
    public function on_section_removed_does_nothing_for_unpublished_sections(): void
    {
        Log::spy();

        $section = ServiceSection::factory()->create([
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        $this->handler->onSectionRemoved($section);

        Log::shouldNotHaveReceived('warning');
    }

    // --- publish() ---

    #[Test]
    public function publish_successfully_promotes_section_to_sermon(): void
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $videoPath = 'section-publications/1-abcdef0123456789/video.mp4';
        $audioPath = 'section-publications/1-abcdef0123456789/audio.mp3';
        Storage::disk('public')->put($videoPath, 'video-content');
        Storage::disk('public')->put($audioPath, 'audio-content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'extracted_video_path' => $videoPath,
            'extracted_audio_path' => $audioPath,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
        ]);

        $signature = $section->classificationSignature();
        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $signature],
        ]);
        $section->save();

        $this->identityResolver->shouldReceive('resolve')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->publicationTransitions->shouldReceive('transition')
            ->once()
            ->with($section, ServiceSectionPublicationStatus::Published)
            ->andReturnUsing(function ($section, $status) {
                $section->publication_status = $status;

                return true;
            });

        $sermon = Sermon::factory()->create();
        $this->sermonCreationService->shouldReceive('createSermon')
            ->once()
            ->andReturn($sermon);

        $this->handler->publish($section);

        $section->refresh();
        $this->assertEquals($sermon->id, $section->published_sermon_id);
        $this->assertNotNull($section->published_at);
        $this->assertNull($section->unpublished_expires_at);

        // Assets should be promoted
        Storage::disk('public')->assertExists($section->extracted_video_path);
        Storage::disk('public')->assertExists($section->extracted_audio_path);
    }

    #[Test]
    public function a_talk_from_a_service_recorded_as_sound_publishes_its_mp3_alone(): void
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $audioPath = 'section-publications/1-abcdef0123456789/audio.mp3';
        Storage::disk('public')->put($audioPath, 'audio-content');

        $processingLog = MediaProcessingLog::factory()->audio()->create(['processing_intent' => ProcessingIntent::WholeService]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'output_media_kind' => MediaOutputKind::Audio,
            'extracted_video_path' => null,
            'extracted_audio_path' => $audioPath,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);
        $section->forceFill(['extracted_video_path' => null])->saveQuietly();
        $section->refresh();
        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $section->classificationSignature()],
        ]);
        $section->publication_status = ServiceSectionPublicationStatus::Approved;
        $section->extracted_at = now();
        $section->save();

        $this->assertTrue($this->handler->hasReusableExtractedMedia($section));

        $this->identityResolver->shouldReceive('resolve')->once()->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->publicationTransitions->shouldReceive('transition')->once()->andReturnUsing(function ($section, $status) {
            $section->publication_status = $status;

            return true;
        });
        $sermon = Sermon::factory()->create();
        $this->sermonCreationService->shouldReceive('createSermon')->once()->andReturn($sermon);

        $this->handler->publish($section);

        $section->refresh();
        $this->assertSame($sermon->id, $section->published_sermon_id);
        $this->assertNull($section->extracted_video_path);
        Storage::disk('public')->assertExists((string) $section->extracted_audio_path);
    }

    #[Test]
    public function an_accepted_series_publishes_with_the_talk_it_was_approved_with(): void
    {
        [$section, $processingLog] = $this->approvedShortTalk(['reviewed' => ['value' => 'childrens_talk', 'series' => 'Names of God']]);
        $this->identityResolver->shouldReceive('resolve')->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->publicationTransitions->shouldReceive('transition')->once()->andReturnUsing(function ($section, $status) {
            $section->publication_status = $status;

            return true;
        });
        $this->sermonCreationService->shouldReceive('createSermon')->once()
            ->with(Mockery::any(), Mockery::on(fn ($options): bool => $options->reviewedSeries === 'Names of God'))
            ->andReturn(Sermon::factory()->create());

        $this->handler->publish($section);

        $this->assertNotNull($section->refresh()->published_at);
    }

    #[Test]
    public function changing_the_accepted_series_after_approval_requires_fresh_approval(): void
    {
        [$section] = $this->approvedShortTalk(['reviewed' => ['value' => 'childrens_talk', 'series' => 'Names of God']]);
        $metadata = $section->metadata->toArray();
        $metadata['talk_type']['reviewed']['series'] = 'Animals in the Bible';
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();
        $this->identityResolver->shouldReceive('resolve')->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->sermonCreationService->shouldNotReceive('createSermon');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section classification changed since approval');

        $this->handler->publish($section);
    }

    #[Test]
    public function a_proposed_series_changing_after_approval_does_not_invalidate_it(): void
    {
        [$section] = $this->approvedShortTalk(['proposed_series' => 'Names of God', 'reviewed' => ['value' => 'childrens_talk']]);
        $metadata = $section->metadata->toArray();
        $metadata['talk_type']['proposed_series'] = 'Something else entirely';
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();
        $this->identityResolver->shouldReceive('resolve')->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->publicationTransitions->shouldReceive('transition')->once()->andReturnUsing(function ($section, $status) {
            $section->publication_status = $status;

            return true;
        });
        $this->sermonCreationService->shouldReceive('createSermon')->once()
            ->with(Mockery::any(), Mockery::on(fn ($options): bool => $options->reviewedSeries === null))
            ->andReturn(Sermon::factory()->create());

        $this->handler->publish($section);
    }

    /**
     * @param  array<string, mixed>  $talkType
     */
    #[Test]
    #[TestWith([[]])]
    #[TestWith([['proposed' => null, 'disposition' => 'none_of_these', 'proposed_series' => 'Names of God']])]
    #[TestWith([['proposed' => 'childrens_talk', 'disposition' => 'proposed', 'proposed_series' => 'Names of God', 'signals' => ['testimony_risk' => true]]])]
    #[TestWith([['proposed' => 'testimony', 'disposition' => 'proposed', 'proposed_series' => 'Names of God', 'reviewed' => ['value' => 'none', 'series' => 'Names of God']]])]
    public function a_missing_none_or_testimony_risk_proposal_cannot_publish_itself(array $talkType): void
    {
        [$section] = $this->approvedShortTalk($talkType);
        $this->identityResolver->shouldReceive('resolve')->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->publicationTransitions->shouldNotReceive('transition');
        $this->sermonCreationService->shouldNotReceive('createSermon');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Short talk type must be reviewed before publication');

        $this->handler->publish($section);
    }

    /**
     * A short talk with a resolved speaker, approved exactly as it stands.
     *
     * @param  array<string, mixed>  $talkType
     * @return array{0: ServiceSection, 1: MediaProcessingLog}
     */
    private function approvedShortTalk(array $talkType): array
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
        $videoPath = 'section-publications/1-abcdef0123456789/video.mp4';
        $audioPath = 'section-publications/1-abcdef0123456789/audio.mp3';
        Storage::disk('public')->put($videoPath, 'video-content');
        Storage::disk('public')->put($audioPath, 'audio-content');
        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_video_path' => $videoPath,
            'extracted_audio_path' => $audioPath,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'metadata' => [
                'talk_speaker' => ['reviewed' => ['preacher_name' => 'Reviewed speaker', 'source' => 'manual']],
                ...($talkType === [] ? [] : ['talk_type' => $talkType]),
            ],
        ]);
        $metadata = $section->metadata->toArray();
        $metadata['publication_candidate_extraction'] = PublicationCandidateFixture::current(AudioProfile::Speech);
        $metadata['publication'] = ['approved_signature' => $section->classificationSignature()];
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();

        return [$section, $processingLog];
    }

    #[Test]
    public function publish_refuses_a_candidate_cut_before_the_recordings_audio_settings_changed(): void
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
        $videoPath = 'section-publications/1-abcdef0123456789/video.mp4';
        $audioPath = 'section-publications/1-abcdef0123456789/audio.mp3';
        Storage::disk('public')->put($videoPath, 'video-content');
        Storage::disk('public')->put($audioPath, 'audio-content');
        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'extracted_video_path' => $videoPath,
            'extracted_audio_path' => $audioPath,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $section->classificationSignature()],
        ]);
        $section->save();
        $processingLog->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'audio_treatment_overrides' => ['speech' => ['hum_hz' => 50]]]);
        $this->identityResolver->shouldReceive('resolve')->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->publicationTransitions->shouldNotReceive('transition');
        $this->sermonCreationService->shouldNotReceive('createSermon');

        try {
            $this->handler->publish($section->fresh());
            $this->fail('A talk cut with the old settings must not publish.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('other audio settings', $exception->getMessage());
        }

        Storage::disk('public')->assertExists($videoPath);
        Storage::disk('public')->assertExists($audioPath);
    }

    #[Test]
    public function publish_refuses_a_section_that_may_not_become_published_before_moving_its_files(): void
    {
        // The song handler moved run 1223's candidates and then met the refusal (2026-10-10);
        // this handler had the same order.
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
        $videoPath = 'section-publications/2-abcdef0123456789/video.mp4';
        $audioPath = 'section-publications/2-abcdef0123456789/audio.mp3';
        Storage::disk('public')->put($videoPath, 'video-content');
        Storage::disk('public')->put($audioPath, 'audio-content');
        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'extracted_video_path' => $videoPath,
            'extracted_audio_path' => $audioPath,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $section->classificationSignature()],
        ]);
        $section->save();
        $this->identityResolver->shouldReceive('resolve')->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);
        $this->publicationTransitions->shouldReceive('canTransition')->andReturnFalse();
        $this->publicationTransitions->shouldNotReceive('transition');
        $this->sermonCreationService->shouldNotReceive('createSermon');

        try {
            $this->handler->publish($section->fresh());
            $this->fail('A pending_approval talk was published.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('may not become published', $exception->getMessage());
        }

        Storage::disk('public')->assertExists($videoPath);
        Storage::disk('public')->assertExists($audioPath);
        $this->assertSame($videoPath, $section->fresh()->extracted_video_path);
    }

    #[Test]
    public function publish_throws_exception_when_video_path_is_missing(): void
    {
        $section = ServiceSection::factory()->create(['extracted_video_path' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section video path missing');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_audio_path_is_missing(): void
    {
        $section = ServiceSection::factory()->create([
            'extracted_video_path' => 'video.mp4',
            'extracted_audio_path' => null,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section audio path missing');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_video_file_is_missing_on_disk(): void
    {
        Storage::fake('public');
        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/missing.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/exists.mp3',
        ]);

        $this->identityResolver->shouldReceive('resolve')
            ->byDefault()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section video file is missing');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_audio_file_is_missing_on_disk(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/video.mp4', 'content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/video.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/missing.mp3',
        ]);

        $this->identityResolver->shouldReceive('resolve')
            ->byDefault()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section audio file is missing');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_identity_resolution_fails(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/video.mp4', 'content');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/audio.mp3', 'content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/video.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/audio.mp3',
        ]);

        $this->identityResolver->shouldReceive('resolve')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to resolve processing identity');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_approval_signature_is_missing(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/video.mp4', 'content');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/audio.mp3', 'content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/video.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/audio.mp3',
            'metadata' => null,
        ]);

        $this->identityResolver->shouldReceive('resolve')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section approval signature is missing');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_signature_mismatches(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/video.mp4', 'content');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/audio.mp3', 'content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/video.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/audio.mp3',
            'title' => 'Original Title',
        ]);

        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $section->classificationSignature()],
        ]);
        $section->save();

        // Change title to invalidate signature
        $section->title = 'Modified Title';

        $this->identityResolver->shouldReceive('resolve')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Section classification changed since approval');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_for_childrens_talk_with_unresolved_speaker(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/video.mp4', 'content');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/audio.mp3', 'content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/video.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/audio.mp3',
        ]);

        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $section->classificationSignature()],
            'talk_speaker' => null, // Unresolved
        ]);
        $section->save();

        $this->identityResolver->shouldReceive('resolve')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Short talk speaker must be reviewed');

        $this->handler->publish($section);
    }

    #[Test]
    public function publish_throws_exception_when_transition_to_published_fails(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/video.mp4', 'content');
        Storage::disk('public')->put('section-publications/1-abcdef0123456789/audio.mp3', 'content');

        $processingLog = MediaProcessingLog::factory()->audio()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'extracted_video_path' => 'section-publications/1-abcdef0123456789/video.mp4',
            'extracted_audio_path' => 'section-publications/1-abcdef0123456789/audio.mp3',
        ]);

        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => ['approved_signature' => $section->classificationSignature()],
        ]);
        $section->save();

        $this->identityResolver->shouldReceive('resolve')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->id === $processingLog->id))
            ->andReturn(['date' => now()->toDateString(), 'service' => SermonService::Morning]);

        $this->publicationTransitions->shouldReceive('transition')
            ->andReturn(false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid state transition when publishing');

        $this->handler->publish($section);
    }
}
