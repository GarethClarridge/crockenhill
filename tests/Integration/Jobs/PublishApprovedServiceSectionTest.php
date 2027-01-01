<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\PreacherSource;
use App\Enums\ProcessingIntent;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\PublishApprovedServiceSection;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\Sermon\SermonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

class PublishApprovedServiceSectionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_publishes_approved_section_and_links_created_sermon(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'welcome' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-10',
            'extracted_service' => SermonService::Morning->value,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'extracted_video_path' => 'section-publications/10/video.mp4',
            'extracted_audio_path' => 'section-publications/10/section-10.mp3',
            'start_time' => 500.0,
            'end_time' => 900.0,
            'duration' => 400.0,
            'title' => "Children's Talk",
        ]);
        $section->metadata = array_merge($section->metadata?->toArray() ?? [], [
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => [
                'approved_signature' => $section->classificationSignature(),
                'approved_at' => now()->toIso8601String(),
            ],
        ]);
        $section->save();

        Storage::disk('public')->put('section-publications/10/video.mp4', 'video');
        Storage::disk('public')->put('section-publications/10/section-10.mp3', 'audio');

        $createdSermon = Sermon::factory()->create();

        $sermonCreationService = $this->createMock(SermonCreationService::class);
        $sermonCreationService->expects($this->once())
            ->method('createSermon')
            ->willReturn($createdSermon);
        $this->instance(SermonCreationService::class, $sermonCreationService);

        $job = new PublishApprovedServiceSection($section->id);
        $this->handleJob(
            $job,
            app(SectionPublicationHandlerFactory::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionPublicationStatus::Published, $section->publication_status);
        $this->assertSame($createdSermon->id, $section->published_sermon_id);
        $this->assertNotNull($section->published_at);
        $this->assertNull($section->unpublished_expires_at);
        $this->assertSame('sermons/sections/'.$section->id.'/video.mp4', $section->extracted_video_path);
        $this->assertSame('sermons/audio/section-10.mp3', $section->extracted_audio_path);
        Storage::disk('public')->assertExists('sermons/sections/'.$section->id.'/video.mp4');
        Storage::disk('public')->assertExists('sermons/audio/section-10.mp3');
        Storage::disk('public')->assertMissing('section-publications/10/video.mp4');
        Storage::disk('public')->assertMissing('section-publications/10/section-10.mp3');
    }

    #[Test]
    public function it_publishes_an_approved_talk_from_a_service_recorded_as_sound(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'welcome' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->audio()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'extracted_date' => '2008-05-11',
            'extracted_service' => SermonService::Morning->value,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'output_media_kind' => MediaOutputKind::Audio,
            'extracted_audio_path' => 'section-publications/12/section-12.mp3',
            'start_time' => 500.0,
            'end_time' => 900.0,
            'duration' => 400.0,
            'title' => "Children's Talk",
        ]);
        $section->metadata = array_merge($section->metadata?->toArray() ?? [], [
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => [
                'approved_signature' => $section->classificationSignature(),
                'approved_at' => now()->toIso8601String(),
            ],
        ]);
        $section->save();

        Storage::disk('public')->put('section-publications/12/section-12.mp3', 'audio');

        $createdSermon = Sermon::factory()->create();
        $sermonCreationService = $this->createMock(SermonCreationService::class);
        $sermonCreationService->expects($this->once())->method('createSermon')->willReturn($createdSermon);
        $this->instance(SermonCreationService::class, $sermonCreationService);

        $this->handleJob(new PublishApprovedServiceSection($section->id), app(SectionPublicationHandlerFactory::class));

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::Published, $section->publication_status);
        $this->assertSame($createdSermon->id, $section->published_sermon_id);
        $this->assertNull($section->extracted_video_path);
    }

    #[Test]
    public function an_approved_song_marked_as_a_played_recording_does_not_publish(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'publication_status' => ServiceSectionPublicationStatus::Approved,
            'metadata' => ['played_recording' => ['partners' => [123]]],
        ]);

        $this->handleJob(new PublishApprovedServiceSection($section->id), app(SectionPublicationHandlerFactory::class));

        $this->assertNotSame(ServiceSectionPublicationStatus::Published, $section->fresh()->publication_status);
        $this->assertDatabaseMissing('song_videos', ['service_section_id' => $section->id]);
    }

    /**
     * An approval queued before the section's re-cut failed (or made from a page opened before it)
     * must not publish the earlier files: the section goes back to approval with the repair outstanding.
     */
    #[Test]
    public function an_approved_talk_whose_replacement_cut_then_failed_returns_to_approval_unpublished(): void
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
        Storage::disk('public')->put('section-publications/31/video.mp4', 'video');
        Storage::disk('public')->put('section-publications/31/section-31.mp3', 'audio');
        $run = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2026-05-10', 'extracted_service' => SermonService::Morning->value]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Approved,
            'extracted_video_path' => 'section-publications/31/video.mp4',
            'extracted_audio_path' => 'section-publications/31/section-31.mp3',
            'metadata' => [
                'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Visiting Speaker', 'source' => 'manual', 'confidence' => null]],
                'talk_type' => ['reviewed' => ['value' => TalkType::ChildrensTalk->value]],
                'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
                'publication_candidate_extraction_blocked' => ['reason' => 'cut_plan_invalid', 'plan_violations' => [['kind' => 'edge_unresolved', 'section_ids' => [31]]]],
            ],
        ]);
        $section->metadata = array_merge($section->metadata?->toArray() ?? [], [
            'publication' => ['approved_signature' => $section->classificationSignature(), 'approved_at' => now()->toIso8601String()],
        ]);
        $section->save();

        $this->handleJob(new PublishApprovedServiceSection($section->id), app(SectionPublicationHandlerFactory::class));

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertNull($section->published_sermon_id);
        $this->assertSame(0, Sermon::query()->count());
        Storage::disk('public')->assertExists('section-publications/31/video.mp4');

        // Replaying the job publishes nothing either: the section is no longer approved.
        $this->handleJob(new PublishApprovedServiceSection($section->id), app(SectionPublicationHandlerFactory::class));
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->refresh()->publication_status);
        $this->assertSame(0, Sermon::query()->count());
    }

    #[Test]
    public function it_is_a_no_op_for_non_approved_sections(): void
    {
        Storage::fake('public');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'welcome' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-17',
            'extracted_service' => SermonService::Morning->value,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'extracted_video_path' => 'sermons/sections/11/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-11.mp3',
        ]);

        Storage::disk('public')->put('sermons/sections/11/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-11.mp3', 'audio');

        $sermonCreationService = $this->createMock(SermonCreationService::class);
        $sermonCreationService->expects($this->never())->method('createSermon');
        $this->instance(SermonCreationService::class, $sermonCreationService);

        $job = new PublishApprovedServiceSection($section->id);
        $this->handleJob(
            $job,
            app(SectionPublicationHandlerFactory::class),
        );

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertNull($section->published_sermon_id);
    }

    #[Test]
    public function it_rejects_publish_when_section_signature_differs_from_approval_signature(): void
    {
        Storage::fake('public');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'welcome' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-24',
            'extracted_service' => SermonService::Morning->value,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'extracted_video_path' => 'sermons/sections/12/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-12.mp3',
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
                'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
                'publication' => [
                    'approved_signature' => 'outdated-signature',
                    'approved_at' => now()->subMinute()->toIso8601String(),
                ],
            ],
        ]);

        Storage::disk('public')->put('sermons/sections/12/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-12.mp3', 'audio');

        $sermonCreationService = $this->createMock(SermonCreationService::class);
        $sermonCreationService->expects($this->never())->method('createSermon');
        $this->instance(SermonCreationService::class, $sermonCreationService);

        $this->handleJob(new PublishApprovedServiceSection($section->id), app(SectionPublicationHandlerFactory::class));

        // Back to approval rather than a failed job that leaves it approved with nothing to retry it.
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->fresh()->publication_status);
        $this->assertNull($section->fresh()->published_sermon_id);
    }

    #[Test]
    public function it_is_a_no_op_when_section_is_already_published_with_linked_sermon(): void
    {
        config([
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'short_talk' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->create();
        $sermon = Sermon::factory()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'publication_status' => ServiceSectionPublicationStatus::Published->value,
            'published_sermon_id' => $sermon->id,
        ]);

        $sermonCreationService = $this->createMock(SermonCreationService::class);
        $sermonCreationService->expects($this->never())->method('createSermon');
        $this->instance(SermonCreationService::class, $sermonCreationService);

        $job = new PublishApprovedServiceSection($section->id);
        $this->handleJob(
            $job,
            app(SectionPublicationHandlerFactory::class),
        );

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::Published, $section->publication_status);
        $this->assertSame($sermon->id, $section->published_sermon_id);
    }

    #[Test]
    public function it_publishes_childrens_talk_sections_with_childrens_talk_content_type(): void
    {
        Storage::fake('public');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'short_talk' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-31',
            'extracted_service' => SermonService::Morning->value,
            'original_filename' => '2026-05-31-morning-service.mp4',
        ]);
        $preacher = Preacher::factory()->create(['name' => 'Mary Helper']);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'extracted_video_path' => 'sermons/sections/13/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-13.mp3',
            'start_time' => 300.0,
            'end_time' => 780.0,
            'duration' => 480.0,
            'title' => "Children's Talk",
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => [
                    'reviewed' => [
                        'preacher_id' => $preacher->id,
                        'preacher_name' => $preacher->name,
                        'source' => PreacherSource::Manual->value,
                        'confidence' => null,
                    ],
                ],
            ],
        ]);
        $section->metadata = array_merge($section->metadata?->toArray() ?? [], [
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => [
                'approved_signature' => $section->classificationSignature(),
                'approved_at' => now()->toIso8601String(),
            ],
        ]);
        $section->save();

        Storage::disk('public')->put('sermons/sections/13/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-13.mp3', 'audio');

        $job = new PublishApprovedServiceSection($section->id);
        $this->handleJob(
            $job,
            app(SectionPublicationHandlerFactory::class),
        );

        $section->refresh();
        $sermon = Sermon::query()->findOrFail($section->published_sermon_id);

        $this->assertSame(ServiceSectionPublicationStatus::Published, $section->publication_status);
        $this->assertSame(TalkType::ChildrensTalk, $sermon->content_type);
        $this->assertSame($preacher->id, $sermon->preacher_id);
        $this->assertSame($preacher->name, $sermon->preacher);
    }

    #[Test]
    public function it_requires_a_confirmed_talk_speaker_before_publishing(): void
    {
        Storage::fake('public');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'short_talk' => TalkPublicationHandler::class,
            ],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-06-07',
            'extracted_service' => SermonService::Morning->value,
            'original_filename' => '2026-06-07-morning-service.mp4',
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'extracted_video_path' => 'sermons/sections/14/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-14.mp3',
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => [
                    'predicted' => [
                        'outcome' => 'ambiguous',
                        'preacher_name' => 'Detected Speaker',
                        'confidence' => 0.62,
                    ],
                ],
            ],
        ]);
        $section->metadata = array_merge($section->metadata?->toArray() ?? [], [
            'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            'publication' => [
                'approved_signature' => $section->classificationSignature(),
                'approved_at' => now()->toIso8601String(),
            ],
        ]);
        $section->save();

        Storage::disk('public')->put('sermons/sections/14/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-14.mp3', 'audio');

        $this->handleJob(new PublishApprovedServiceSection($section->id), app(SectionPublicationHandlerFactory::class));

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->fresh()->publication_status);
        $this->assertSame(0, Sermon::query()->count());
    }

    /**
     * The reading cut with a talk publishes inside it, so a hold placed on the reading after the
     * talk's approval must stop the talk too, and leave it where the operator will see why.
     */
    #[Test]
    public function an_approved_talk_whose_paired_reading_was_then_held_returns_to_approval_unpublished(): void
    {
        $talk = $this->approvedTalk();
        $reading = ServiceSection::factory()->create(['media_processing_log_id' => $talk->media_processing_log_id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 380.0, 'end_time' => 499.0]);
        $talk->metadata = [...$talk->metadata->toArray(), 'reading_pairing' => ['include' => true, 'reading_section_id' => $reading->id, 'answered_by' => 'operator']];
        $talk->save();
        $this->approve($talk);
        $reading->update(['metadata' => ['review_flags' => ['content_defect_hold']]]);

        $this->handleJob(new PublishApprovedServiceSection($talk->id), app(SectionPublicationHandlerFactory::class));

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->fresh()->publication_status);
        $this->assertSame(0, Sermon::query()->count());
        Storage::disk('public')->assertExists('section-publications/41/section-41.mp3');
    }

    /** A testimony publishes only on the operator's consent, which an approval given to another type is not. */
    #[Test]
    public function an_approved_talk_retyped_as_a_testimony_returns_to_approval_unpublished(): void
    {
        $talk = $this->approve($this->approvedTalk());
        $talk->metadata = [...$talk->metadata->toArray(), 'talk_type' => ['reviewed' => ['value' => TalkType::Testimony->value, 'source' => 'manual']]];
        $talk->save();

        $this->handleJob(new PublishApprovedServiceSection($talk->id), app(SectionPublicationHandlerFactory::class));

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->fresh()->publication_status);
        $this->assertSame(0, Sermon::query()->count());
    }

    private function approvedTalk(): ServiceSection
    {
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
        Storage::disk('public')->put('section-publications/41/video.mp4', 'video');
        Storage::disk('public')->put('section-publications/41/section-41.mp3', 'audio');
        $run = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2026-05-10', 'extracted_service' => SermonService::Morning->value]);

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Approved,
            'extracted_video_path' => 'section-publications/41/video.mp4',
            'extracted_audio_path' => 'section-publications/41/section-41.mp3',
            'start_time' => 500.0,
            'end_time' => 700.0,
            'metadata' => [
                'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Visiting Speaker', 'source' => 'manual', 'confidence' => null]],
                'talk_type' => ['reviewed' => ['value' => TalkType::ChildrensTalk->value, 'source' => 'manual']],
                'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Speech),
            ],
        ]);
    }

    private function approve(ServiceSection $section): ServiceSection
    {
        $section->metadata = [...$section->metadata->toArray(), 'publication' => ['approved_signature' => $section->classificationSignature(), 'approved_at' => now()->toIso8601String()]];
        $section->save();

        return $section;
    }
}
