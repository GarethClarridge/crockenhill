<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Actions\HoldSectionForContentReview;
use App\Data\ChurchServiceTranscript;
use App\Data\HistoricStagingContext;
use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\AutoPublishServiceSection;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\SendCompletionNotification;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\ChurchService\SectionPublication\SongPublicationReviewPolicy;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\HistoricMedia\HistoricStagingGuard;
use App\Services\Import\HistoricReleaseReviewHolds;
use App\Services\Media\Audio\AudioTreatmentSettings;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Media\Video\ExtractedMedia;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Processing\StorageAdapterHelper;
use App\Support\ChurchServiceProcessingTimeline;
use App\Support\MediaAssetPath;
use App\Support\MediaProcessingVersion;
use App\Support\PublicationCandidate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Concerns\SeedsSpeakerVoices;
use Tests\Support\BanksNoWordOutputEdges;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

class PrepareSectionPublicationCandidatesTest extends TestCase
{
    use BanksNoWordOutputEdges;
    use CreatesHistoricImportOperations;
    use DatabaseTransactions;
    use SeedsSpeakerVoices;

    protected function setUp(): void
    {
        parent::setUp();
        $probe = $this->createStub(ExtractedMediaDurationProbe::class);
        $probe->method('durationOf')->willReturn(300.0);
        $this->instance(ExtractedMediaDurationProbe::class, $probe);
    }

    #[Test]
    public function a_missing_word_window_blocks_only_that_output_and_records_why(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $item = ChurchServiceItem::factory()->create(['song_id' => $song->id]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'processing_metadata' => ['manual_review' => ['status' => 'required', 'reason_code' => 'sermon_section_content_held']],
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 113.38,
            'end_time' => 300.0,
        ]);

        $other = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song, 'start_time' => 400.0, 'end_time' => 500.0,
            'needs_manual_review' => false, 'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'metadata' => ['confidence_level' => 'high'],
        ]);
        $processingLog->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 112.62, 'end' => 114.14, 'text' => "Let's stand and sing King of Kings."],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => $segments[0]['start_time'] === 400.0), $this->anything(), $this->anything())
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        // The key assertion: audio extraction should NEVER be called for songs.
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertNull($section->extracted_video_path);
        $this->assertSame('edge_word_timings_missing', $section->metadata->raw['publication_candidate_extraction_blocked']['reason']);
        $this->assertNotNull($other->fresh()->extracted_video_path);
    }

    /** The job read every section at the start and wrote its copy back once the clips were cut (#1506). */
    #[Test]
    public function an_edit_made_to_a_section_while_its_clip_is_cut_is_kept(): void
    {
        [$processingLog, $first, $second] = $this->twoSongsToCut();
        $spans = [];

        $this->prepareWhile($processingLog, function (array $segments) use ($first, $second, &$spans): void {
            $spans[] = $segments[0]['start_time'];

            // One clip is being cut: its own section is held, and one still waiting is noted.
            if (count($spans) === 1) {
                $first->fresh()->update(['needs_manual_review' => true, 'metadata' => ['confidence_level' => 'high', 'operator_note' => 'Sung twice']]);
                $second->fresh()->update(['metadata' => ['confidence_level' => 'high', 'operator_note' => 'Check the end']]);
            }
        });

        $this->assertSame([100.0, 600.0], $spans);
        $this->assertSame('Sung twice', $first->refresh()->metadata->raw['operator_note']);
        $this->assertTrue($first->needs_manual_review);
        $this->assertNotNull($first->extracted_video_path);
        $this->assertArrayHasKey('publication_candidate_extraction', $first->metadata->raw);
        $this->assertSame('Check the end', $second->refresh()->metadata->raw['operator_note']);
        $this->assertArrayHasKey('publication_candidate_extraction', $second->metadata->raw);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $first->publication_status);
        Bus::assertNotDispatched(AutoPublishServiceSection::class, fn ($job): bool => $job->serviceSectionId === $first->id);
    }

    #[Test]
    public function a_section_moved_while_its_clip_is_cut_is_cut_again_where_it_now_is(): void
    {
        [$processingLog, $first] = $this->twoSongsToCut();
        $spans = [];

        $this->prepareWhile($processingLog, function (array $segments) use ($first, &$spans): void {
            $spans[] = $segments[0]['start_time'];

            if (count($spans) === 1) {
                $first->fresh()->update(['start_time' => 150.0, 'duration' => 150.0]);
            }
        });

        $this->assertSame([100.0, 150.0, 600.0], $spans);
        $this->assertSame(150.0, (float) $first->refresh()->start_time);
        $this->assertSame($first->mediaSignature(), $first->metadata->raw['publication_candidate_extraction']['media_signature']);
    }

    /** @return array{MediaProcessingLog, ServiceSection, ServiceSection} */
    private function twoSongsToCut(): array
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        $song = fn (int $order, float $start, float $end): ServiceSection => ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => ChurchServiceItem::factory()->create(['song_id' => Song::factory()->create()->id])->id,
            'section_type' => ServiceSectionType::Song, 'status' => ServiceSectionStatus::Identified,
            'section_order' => $order, 'start_time' => $start, 'end_time' => $end, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed, 'metadata' => ['confidence_level' => 'high'],
        ]);
        $sections = [$song(1, 100.0, 300.0), $song(2, 600.0, 700.0)];
        $this->bankNoWordOutputEdges($processingLog);

        return [$processingLog, ...$sections];
    }

    /** @param callable(list<array{start_time: float, end_time: float}>): void $whileCutting */
    private function prepareWhile(MediaProcessingLog $processingLog, callable $whileCutting): void
    {
        $videoExtractor = $this->createStub(VideoExtractionService::class);
        $videoExtractor->method('extractMedia')->willReturnCallback(function (string $source, array $segments) use ($whileCutting): ExtractedMedia {
            $whileCutting($segments);
            Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

            return new ExtractedMedia('temp/section-video.mp4', null);
        });

        $this->prepare($processingLog, $videoExtractor);
    }

    /** F09: a song's cut widened through a shared cue must not carry a held talk into publishable media. */
    #[Test]
    public function a_cut_widened_into_a_held_section_blocks_only_that_output_and_records_why(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $item = ChurchServiceItem::factory()->create(['song_id' => Song::factory()->create()->id]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        $song = fn (float $start, float $end): ServiceSection => ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song, 'status' => ServiceSectionStatus::Identified,
            'start_time' => $start, 'end_time' => $end, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed, 'metadata' => ['confidence_level' => 'high'],
        ]);
        $section = $song(100.0, 300.0);
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'section_type' => ServiceSectionType::ShortTalk,
            'start_time' => 300.0, 'end_time' => 400.0, 'needs_manual_review' => true,
            'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG]],
        ]);
        $other = $song(600.0, 700.0);
        $processingLog->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 299.5, 'end' => 301.0, 'text' => 'Amen. Now a word for the children.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($processingLog);
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => $segments[0]['start_time'] === 600.0), $this->anything(), $this->anything())
            ->willReturnCallback(function (): ExtractedMedia {
                Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

                return new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3');
            });

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertNull($section->extracted_video_path);
        $this->assertSame('span_crosses_held_section', $section->metadata->raw['publication_candidate_extraction_blocked']['reason']);
        $this->assertSame([$talk->id], $section->metadata->raw['publication_candidate_extraction_blocked']['crossed_held_section_ids']);
        Bus::assertNotDispatched(AutoPublishServiceSection::class, fn ($job): bool => $job->serviceSectionId === $section->id);
        $this->assertNotNull($other->fresh()->extracted_video_path);
    }

    #[Test]
    public function a_song_from_a_service_recorded_as_sound_is_prepared_as_its_mp3_alone(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $item = ChurchServiceItem::factory()->create(['song_id' => Song::factory()->create()->id]);
        $processingLog = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'source_file_path' => 'livestreams/service.mp3',
        ]);
        Storage::disk('local')->put('livestreams/service.mp3', 'source-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song, 'status' => ServiceSectionStatus::Identified,
            'start_time' => 100.0, 'end_time' => 300.0, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed, 'metadata' => ['confidence_level' => 'high'],
        ]);
        $this->bankNoWordOutputEdges($processingLog);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(), $this->anything(), AudioProfile::Music, $this->anything(), $this->anything(),
                $this->anything(), true, $this->anything(), false, $this->anything(),
            )
            ->willReturnCallback(function (): ExtractedMedia {
                Storage::disk('local')->put('temp/section-audio.mp3', 'section-audio');

                return new ExtractedMedia(null, 'temp/section-audio.mp3');
            });
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturnCallback(function (string $temp, string $name, ?string $disk, ?string $dir): array {
                Storage::disk((string) $disk)->put($dir.'/'.$name, 'section-audio');

                return ['audio_path' => $dir.'/'.$name, 'full_path' => $dir.'/'.$name, 'size' => 13];
            });

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertSame(MediaOutputKind::Audio, $section->output_media_kind);
        $this->assertNull($section->extracted_video_path);
        $this->assertNotNull($section->extracted_audio_path);
        $this->assertNotNull($section->extracted_at);
    }

    /**
     * E29: a song whose outro runs under talking is cut with its separated instrument track from the
     * last sung word, read from where the run banked it.
     */
    #[Test]
    public function a_song_ending_under_talking_is_cut_with_its_instruments_from_the_last_sung_word(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $item = ChurchServiceItem::factory()->create(['song_id' => Song::factory()->create()->id]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('service-transcripts/stems.flac', 'flac');
        ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song, 'status' => ServiceSectionStatus::Identified,
            'start_time' => 100.0, 'end_time' => 300.0, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed, 'metadata' => ['confidence_level' => 'high'],
        ]);
        $removal = ['from' => 300.2, 'instruments' => ['disk' => 'local', 'path' => 'service-transcripts/stems.flac'], 'instruments_start' => 292.0];
        $this->partialMock(CueSafeExtractionPlan::class, function (MockInterface $mock) use ($removal): void {
            $mock->shouldReceive('forSection')->andReturn(['segments' => [['start_time' => 100.0, 'end_time' => 304.5]], 'cue_edge_widening' => [],
                'audio_fade_out' => 4.3, 'audio_voice_removal' => $removal]);
        });
        $passed = null;
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')
            ->willReturnCallback(function (string $input, array $segments, mixed $profile, mixed $name, ?float $fade, array $overrides, bool $public, ?array $voiceRemoval) use (&$passed): ExtractedMedia {
                $passed = [$fade, $voiceRemoval];
                Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

                return new ExtractedMedia('temp/section-video.mp4', null);
            });

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $this->assertSame([4.3, ['from' => 300.2, 'instruments_path' => Storage::disk('local')->path('service-transcripts/stems.flac'), 'instruments_start' => 292.0]], $passed);
    }

    /** F03: a candidate whose opening cue is heard twice cannot be cut safely, so it is blocked. */
    #[Test]
    public function an_ambiguous_candidate_edge_blocks_only_that_output_and_records_why(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $item = ChurchServiceItem::factory()->create(['song_id' => Song::factory()->create()->id]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        $song = fn (float $start, float $end): ServiceSection => ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song, 'status' => ServiceSectionStatus::Identified,
            'start_time' => $start, 'end_time' => $end, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed, 'metadata' => ['confidence_level' => 'high'],
        ]);
        $section = $song(100.0, 300.0);
        $other = $song(600.0, 700.0);
        $processingLog->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 100.0, 'end' => 101.0, 'text' => 'thank you'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($processingLog);
        $this->bankOutputEdgeWords($processingLog, 100.0, [
            ['start' => 99.5, 'end' => 99.7, 'word' => ' thank'],
            ['start' => 99.7, 'end' => 99.9, 'word' => ' you'],
            ['start' => 100.1, 'end' => 100.3, 'word' => ' thank'],
            ['start' => 100.3, 'end' => 100.5, 'word' => ' you'],
        ]);
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => $segments[0]['start_time'] === 600.0), $this->anything(), $this->anything())
            ->willReturnCallback(function (): ExtractedMedia {
                Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

                return new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3');
            });

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $blocked = $section->metadata->raw['publication_candidate_extraction_blocked'] ?? [];
        $this->assertNull($section->extracted_video_path);
        $this->assertSame('cut_plan_invalid', $blocked['reason'] ?? null);
        $this->assertSame([['kind' => 'edge_unresolved', 'section_ids' => [$section->id]]], $blocked['plan_violations'] ?? null);
        Bus::assertNotDispatched(AutoPublishServiceSection::class, fn ($job): bool => $job->serviceSectionId === $section->id);
        $this->assertNotNull($other->fresh()->extracted_video_path);
    }

    /**
     * #1593: runs 966 and 1029 hold only a hymn's announcement, and its ending rule found the last music before the section
     * began. E26 makes no clip of those; a song planned backwards that E26 does not catch is refused by name, not cut.
     */
    #[Test]
    public function a_song_planned_to_end_before_it_starts_is_blocked_and_records_why(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $item = ChurchServiceItem::factory()->create(['song_id' => Song::factory()->create()->id]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song, 'status' => ServiceSectionStatus::Identified,
            'start_time' => 1152.58, 'end_time' => 1171.16, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed, 'metadata' => ['confidence_level' => 'high'],
        ]);
        $this->partialMock(CueSafeExtractionPlan::class, function (MockInterface $mock): void {
            $mock->shouldReceive('forSection')->andReturn(['segments' => [['start_time' => 1154.11, 'end_time' => 1153.86]],
                'cue_edge_widening' => [], 'audio_fade_out' => 0.5, 'audio_voice_removal' => null, 'audio_segments' => null]);
        });
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->never())->method('extractMedia');

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $blocked = $section->metadata->raw['publication_candidate_extraction_blocked'] ?? [];
        $this->assertSame('cut_plan_invalid', $blocked['reason'] ?? null);
        $this->assertStringContainsString('Final cut bounds are unordered', $blocked['detail'] ?? '');
        $this->assertNull($section->extracted_video_path);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
        Bus::assertNotDispatched(AutoPublishServiceSection::class);
    }

    #[Test]
    public function run_1221s_song_cut_includes_the_shared_welcome_cue_and_records_the_widening(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $item = ChurchServiceItem::factory()->create(['song_id' => $song->id]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'processing_metadata' => ['manual_review' => ['status' => 'required', 'reason_code' => 'sermon_section_content_held']],
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 113.38,
            'end_time' => 300.0,
        ]);

        $heldSections = [];
        foreach (['content_defect_hold', 'structure_ensemble_disagrees'] as $index => $flag) {
            $heldSections[] = ServiceSection::factory()->create([
                'media_processing_log_id' => $processingLog->id, 'church_service_item_id' => $item->id,
                'section_type' => ServiceSectionType::Song, 'start_time' => 400.0 + 200 * $index,
                'end_time' => 500.0 + 200 * $index, 'needs_manual_review' => true,
                'song_match_type' => ServiceSectionSongMatchType::Confirmed,
                'metadata' => ['review_flags' => [$flag]],
            ]);
        }
        $processingLog->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 112.62, 'end' => 114.14, 'text' => "Let's stand and sing King of Kings."],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));

        $this->bankNoWordOutputEdges($processingLog);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->exactly(2))
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => in_array($segments[0]['start_time'], [112.62, 400.0], true)), $this->anything(), $this->anything())
            ->willReturnCallback(function (): ExtractedMedia {
                Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

                return new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3');
            });
        // The key assertion: audio extraction should NEVER be called for songs.
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $audit = $section->metadata->raw['publication_candidate_extraction'];
        $this->assertSame(112.62, $audit['segments'][0]['start_time']);
        $this->assertEqualsWithDelta(0.76, $audit['cue_edge_widening'][0]['seconds_added'], 0.0001);
        $this->assertSame(113.38, (float) $section->start_time);
        $this->assertNotNull($section->extracted_video_path);
        $this->assertNull($section->extracted_audio_path);
        $this->assertNotNull($heldSections[0]->refresh()->extracted_video_path);
        $recorded = data_get($processingLog->fresh()->processing_metadata?->toArray(), 'media_outputs.section_'.$heldSections[0]->id);
        $this->assertSame(hash('sha256', 'section-video'), $recorded['sha256'] ?? null);
        $this->assertSame($heldSections[0]->extracted_video_path, $recorded['path'] ?? null);
        $this->assertTrue($heldSections[0]->needs_manual_review);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $heldSections[0]->publication_status);
        $this->assertNull($heldSections[1]->refresh()->extracted_video_path);
        Bus::assertNotDispatched(AutoPublishServiceSection::class, fn ($job): bool => $job->serviceSectionId === $heldSections[0]->id);
        $this->handleJob(new AutoPublishServiceSection($heldSections[0]->id), app(SectionPublicationHandlerFactory::class));
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $heldSections[0]->refresh()->publication_status);
        $video = SongVideo::factory()->create([
            'service_section_id' => $heldSections[0]->id,
            'video_file_path' => $heldSections[0]->extracted_video_path,
            'asset_disk' => $heldSections[0]->asset_disk,
            'publication_state' => SermonPublicationState::Quarantined,
        ]);
        $this->assertNotEmpty(app(HistoricReleaseReviewHolds::class)->assess([], [$video]));
        Storage::disk($heldSections[0]->extractedAssetDisk())->assertExists($heldSections[0]->extracted_video_path);
        $this->assertSame(ProcessingStatus::Failed, $processingLog->fresh()->status);
        $this->assertSame('manual_review_required', $processingLog->fresh()->current_step);
    }

    /**
     * Audio and video of one section must land on the same disk. Changing only
     * the video's disk would split the pair, and DeleteLivestreamUpload's
     * per-field disk map would then be right about one and wrong about the other.
     */
    #[Test]
    public function it_extracts_publishable_section_media_and_marks_pending_approval(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.section_publishing.retain_unpublished_hours' => 48,
            'media-processing.speaker_identification.enabled' => true,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');
        Storage::disk('public')->put('sermons/audio/section.mp3', 'section-audio');

        $preacher = Preacher::factory()->create(['name' => 'Alice Speaker']);
        $this->commonSpeaker($preacher);
        $this->sectionVoice([0.99, 0.141]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        // The real extractor writes this file; the mock only returns its path. Speaker
        // identification now checks the media disk before spawning a subprocess, so a
        // section with no file resolves to `missing_audio` and never reaches identify().
        Storage::disk(MediaAssetPath::disk())->put($expectedAudioPath, 'section-audio');

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => $expectedAudioPath,
                'full_path' => Storage::disk('local')->path($expectedAudioPath),
                'original_size' => 1024,
                'final_size' => 1024,
                'compression_applied' => false,
                'compression_ratio' => 1.0,
                'valid_for_transcription' => true,
            ]);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertFalse($section->needs_manual_review);
        $this->assertSame($expectedAudioPath, $section->extracted_audio_path);
        $videoPath = $this->assertCandidateVideoPath($section);
        $this->assertNotNull($section->extracted_at);
        $this->assertNotNull($section->unpublished_expires_at);
        $this->assertSame('matched', $section->metadata['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertSame('Alice Speaker', $section->metadata['talk_speaker']['reviewed']['preacher_name'] ?? null);
        $this->assertDatabaseHas('sermon_processing_steps', [
            'processing_id' => $processingLog->processing_id,
            'step' => ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES,
            'status' => 'completed',
        ]);
        // Candidates live on the sermon disk, not the local one that a production
        // deploy wipes — and audio and video must land on the *same* disk.
        Storage::disk('public')->assertExists($videoPath);
        Storage::disk('local')->assertMissing($videoPath);
    }

    /** Operator ruling 2026-10-13: a talk about the reading before it is cut with that reading. */
    #[Test]
    public function a_talk_answered_to_go_with_its_reading_is_cut_with_it(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');
        $reading = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'section_type' => ServiceSectionType::BibleReading->value,
            'needs_manual_review' => false, 'start_time' => 60.0, 'end_time' => 115.0,
        ]);
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => ['confidence_level' => 'high'], 'start_time' => 120.0, 'end_time' => 420.0,
        ]);
        app(TalkReadingPairing::class)->record($talk, true, 'talk page');
        $cut = null;
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')
            ->willReturnCallback(function (string $input, array $segments) use (&$cut): ExtractedMedia {
                $cut = $segments;

                return new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3');
            });
        $videoExtractor->method('storePublicAudio')->willReturn(['audio_path' => 'section-publications/a.mp3', 'full_path' => '', 'original_size' => 1,
            'final_size' => 1, 'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true]);

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );

        // The reading takes the pause before the talk, so the two play straight through.
        $this->assertSame([['start_time' => 60.0, 'end_time' => 120.0], ['start_time' => 120.0, 'end_time' => 420.0]], $cut);
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->fresh()->publication_status);
        $this->assertSame($reading->id, $talk->fresh()->mediaSignaturePayload()['with_reading']['section_id'] ?? null);

        // The reading's content hold holds the talk's output: it is cut, and goes to review.
        $reading->update(['metadata' => ServiceSectionMetadata::fromArray(['review_flags' => [HoldSectionForContentReview::FLAG]])]);
        $talk->update(['extracted_at' => null, 'metadata' => ServiceSectionMetadata::fromArray([...$talk->fresh()->metadata->toArray(), 'publication_candidate_extraction' => null])]);
        $videoExtractor = $this->createStub(VideoExtractionService::class);
        $videoExtractor->method('extractMedia')->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->method('storePublicAudio')->willReturn(['audio_path' => 'section-publications/a.mp3', 'full_path' => '', 'original_size' => 1,
            'final_size' => 1, 'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true]);
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog->fresh()),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );

        $this->assertTrue($talk->fresh()->needs_manual_review);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $talk->fresh()->publication_status);
    }

    #[Test]
    public function it_moves_non_publishable_sections_to_not_applicable(): void
    {
        config([
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->never())->method('extractMedia');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
        $this->assertNotNull($section->unpublished_expires_at);
    }

    #[Test]
    public function it_keeps_admin_approved_sections_when_they_become_ineligible(): void
    {
        config([
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'confidence' => 0.72,
            'metadata' => ['confidence_level' => 'low'],
        ]);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->never())->method('extractMedia');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::Approved, $section->publication_status);
    }

    #[Test]
    public function it_flags_ambiguous_talk_speaker_matches_for_review(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => true,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');
        Storage::disk('public')->put('sermons/audio/section.mp3', 'section-audio');

        $preacher = Preacher::factory()->create(['name' => 'Alice Speaker']);
        // Heard on too few recordings for the voice alone to name them: a shortlist, not a name.
        $this->commonSpeaker($preacher, [1.0, 0.0], recordings: 3);
        $this->sectionVoice([0.99, 0.141]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        // The real extractor writes this file; the mock only returns its path. Speaker
        // identification now checks the media disk before spawning a subprocess, so a
        // section with no file resolves to `missing_audio` and never reaches identify().
        Storage::disk(MediaAssetPath::disk())->put($expectedAudioPath, 'section-audio');

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => $expectedAudioPath,
                'full_path' => Storage::disk('local')->path($expectedAudioPath),
                'original_size' => 1024,
                'final_size' => 1024,
                'compression_applied' => false,
                'compression_ratio' => 1.0,
                'valid_for_transcription' => true,
            ]);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
        $this->assertTrue($section->needs_manual_review);
        $this->assertSame('ambiguous', $section->metadata['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertArrayNotHasKey('reviewed', $section->metadata['talk_speaker'] ?? []);
    }

    #[Test]
    public function it_moves_a_heuristically_demoted_childrens_talk_to_pending_approval_when_speaker_matches(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.section_publishing.retain_unpublished_hours' => 48,
            'media-processing.speaker_identification.enabled' => true,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');
        Storage::disk('public')->put('sermons/audio/section.mp3', 'section-audio');

        $preacher = Preacher::factory()->create(['name' => 'Bob Preacher']);
        $this->commonSpeaker($preacher);
        $this->sectionVoice([0.99, 0.141]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => [
                'confidence_level' => 'high',
                'review_reason' => 'demoted_secondary_sermon_to_childrens_talk',
                // No `heuristic_demotion` flag: it is retired (RetiredSectionReviewFlags), and a
                // live flag left on the talk would rightly keep it asked after the speaker is named.
                'original_ai_classification' => ServiceSectionType::Sermon->value,
            ],
            'start_time' => 200.0,
            'end_time' => 680.0,
        ]);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        // The real extractor writes this file; the mock only returns its path. Speaker
        // identification now checks the media disk before spawning a subprocess, so a
        // section with no file resolves to `missing_audio` and never reaches identify().
        Storage::disk(MediaAssetPath::disk())->put($expectedAudioPath, 'section-audio');

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => $expectedAudioPath,
                'full_path' => Storage::disk('local')->path($expectedAudioPath),
                'original_size' => 2048,
                'final_size' => 2048,
                'compression_applied' => false,
                'compression_ratio' => 1.0,
                'valid_for_transcription' => true,
            ]);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertFalse($section->needs_manual_review);
        $this->assertSame($expectedAudioPath, $section->extracted_audio_path);
        $this->assertNotNull($section->extracted_video_path);
        $this->assertNotNull($section->extracted_at);
        $this->assertSame('matched', $section->metadata['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertSame('Bob Preacher', $section->metadata['talk_speaker']['reviewed']['preacher_name'] ?? null);
    }

    #[Test]
    public function it_skips_all_work_when_processing_is_cancelled(): void
    {
        config([
            'media-processing.section_publishing.enabled' => true,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->cancelled()->create();

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('storePublicAudio');

        Log::shouldReceive('info')->zeroOrMoreTimes();

        $job = new PrepareSectionPublicationCandidates($log);
        $this->handleJob(
            $job,
            $mockExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );
    }

    #[Test]
    /**
     * The 11-02 round's ten section-failure repairs (1025, 1055, 1133, 1199, 1214, 1286, 1299, 1305,
     * 1325, 1349): the chain failed at section preparation, before promotion, and the standalone
     * recut then closed the run and cleaned up without promoting, so quarantine kept the previous
     * generation of each main video. A standalone historic preparation ends as the chain does:
     * promotion, then cleanup, which closes the run once the outputs are in quarantine.
     */
    public function a_standalone_historic_preparation_promotes_before_cleanup_closes_the_run(): void
    {
        Storage::fake('local');
        Storage::fake('historic_staging');
        Bus::fake();

        config([
            'media-processing.section_publishing.enabled' => true,
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.historic_staging_disk' => 'historic_staging',
            'media-processing.storage.historic_quarantine_disk' => 'historic_quarantine',
            'media-processing.storage.sermon_disk' => 'historic_staging',
            'media-processing.storage.transcript_disk' => 'historic_staging',
            'thumbnail-generation.storage.disk' => 'historic_staging',
        ]);

        $operation = $this->createHistoricImportOperation();
        $context = app(HistoricStagingGuard::class)
            ->contextForApprovedPlan($operation->manifest_hashes['video'], $operation->plan_hash);
        $processingLog = MediaProcessingLog::factory()->livestream()->completed()->create([
            'historic_import_operation_id' => $operation->id,
            'source_file_path' => 'temp/recut-source.mp4',
            'processing_metadata' => [
                'historic_import' => [
                    'job_key' => 'recut-source',
                    'staging_context' => $context->toArray(),
                ],
            ],
        ]);

        PrepareSectionPublicationCandidates::registerHistoricNestedJob($processingLog);

        $job = new PrepareSectionPublicationCandidates($processingLog, true);
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->never())->method('extractMedia');

        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );

        $this->assertNotSame(ProcessingStatus::Completed, $processingLog->fresh()->status);
        $this->assertSame('completed', HistoricImportNestedJob::query()->sole()->state);
        Bus::assertChained([PromoteHistoricAssets::class, CleanupTemporaryFiles::class]);

        /**
         * Run 1220, 2026-10-12: the chain's own preparation re-marked the standalone row running and
         * only a standalone run settles it, so cleanup refused the run for ever. The chain's step is
         * not the standalone dispatch's work and must leave its row as it found it.
         */
        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog->fresh()),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );

        $this->assertSame('completed', HistoricImportNestedJob::query()->sole()->state);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_moved_talk_stages_its_assessment_without_replacing_the_release(bool $hasSource): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);
        $run = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'source.mp4', 'file_hash' => hash('sha256', 'source')]);
        $sermon = Sermon::factory()->create(['video_file_path' => 'sermons/old.mp4', 'audio_file_path' => 'sermons/old.mp3']);
        Storage::disk('public')->put('sermons/old.mp4', 'released video');
        Storage::disk('public')->put('sermons/old.mp3', 'released audio');
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'status' => ServiceSectionStatus::Identified,
            'confidence' => 0.99,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_sermon_id' => $sermon->id,
            'extracted_video_path' => 'sermons/old.mp4',
            'extracted_audio_path' => 'sermons/old.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
            'metadata' => ['moved_from' => [
                'published_sermon_id' => $sermon->id,
                'extraction' => ['processing_id' => $run->processing_id, 'segments' => [['start_time' => 120, 'end_time' => 425]]],
            ]],
        ]);
        $key = 'section_'.$talk->id;
        $run->writeProcessingMetadata(static fn (array $data): array => [...$data, 'media_outputs' => [$key => ['path' => 'sermons/old.mp4']]]);
        $extractor = $this->createMock(VideoExtractionService::class);
        if ($hasSource) {
            Storage::disk('local')->put('source.mp4', 'source');
            Storage::disk('local')->put('temp/video.mp4', 'candidate');
            $extractor->expects($this->once())->method('extractMedia')->willReturn(new ExtractedMedia('temp/video.mp4', 'temp/audio.mp3'));
            $extractor->expects($this->once())->method('storePublicAudio')->willReturnCallback(
                static function (string $source, string $name, string $disk, string $directory): array {
                    Storage::disk($disk)->put($directory.'/'.$name, 'candidate audio');

                    return ['audio_path' => $directory.'/'.$name];
                }
            );
        } else {
            $extractor->expects($this->never())->method('extractMedia');
        }

        $this->prepare($run, $extractor);

        $talk->refresh();
        $this->assertSame($sermon->id, $talk->published_sermon_id);
        $this->assertSame(ServiceSectionPublicationStatus::Published, $talk->publication_status);
        $this->assertSame('released video', Storage::disk('public')->get($sermon->refresh()->video_file_path));
        $this->assertSame('released audio', Storage::disk('public')->get($sermon->audio_file_path));
        $this->assertSame('sermons/old.mp4', $run->refresh()->processing_metadata->toArray()['media_outputs'][$key]['path']);
        Bus::assertNotDispatched(AutoPublishServiceSection::class);
        if (! $hasSource) {
            $this->assertSame('source_missing', $talk->metadata->raw['publication_candidate_extraction_blocked']['reason']);
            $this->assertSame('sermons/old.mp4', $talk->extracted_video_path);

            return;
        }

        $this->assertSame($talk->extracted_video_path, $run->processing_metadata->toArray()['media_outputs']['talk_replacement_'.$talk->id]['path']);
        $cut = $talk->metadata->raw['publication_candidate_extraction'];
        $this->assertStringContainsString('/'.$cut['candidate_id'].'/', $talk->extracted_video_path);
        $this->assertStringContainsString('/'.$cut['candidate_id'].'/', $talk->extracted_audio_path);
        $this->assertSame(hash('sha256', 'source'), $cut['source_file_hash']);
        $this->assertSame('uncertain_speech', $cut['talk_speech_change']['reason']);
        $this->assertSame('lost', $cut['talk_speech_change']['changes'][0]['direction']);
        $this->assertEquals(425, $cut['talk_speech_change']['changes'][0]['end']);
    }

    #[Test]
    public function it_reextracts_candidate_media_when_existing_assets_belong_to_a_stale_classification_signature(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.section_publishing.retain_unpublished_hours' => 48,
            'media-processing.speaker_identification.enabled' => false,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/old/video.mp4', 'stale-video');
        Storage::disk('public')->put('sermons/audio/old.mp3', 'stale-audio');
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => [
                'confidence_level' => 'high',
                'publication_candidate_extraction' => [
                    'processing_id' => $processingLog->processing_id,
                    'media_signature' => 'stale-signature',
                    'extracted_at' => now()->subDay()->toIso8601String(),
                ],
            ],
            'extracted_video_path' => 'sermons/sections/old/video.mp4',
            'extracted_audio_path' => 'sermons/audio/old.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        Storage::disk('local')->put($expectedAudioPath, 'fresh-section-audio');

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => $expectedAudioPath,
                'full_path' => Storage::disk('local')->path($expectedAudioPath),
                'original_size' => 1024,
                'final_size' => 1024,
                'compression_applied' => false,
                'compression_ratio' => 1.0,
                'valid_for_transcription' => true,
            ]);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $this->assertSame($expectedAudioPath, $section->extracted_audio_path);
        $this->assertCandidateVideoPath($section);
        $this->assertSame(
            $section->mediaSignature(),
            $section->metadata['publication_candidate_extraction']['media_signature'] ?? null
        );
    }

    /**
     * Confirming a short talk's speaker and type are approval facts: the cut does
     * not depend on them, so the candidate media stamped before them stays valid.
     */
    #[Test]
    public function it_reuses_candidate_media_after_the_speaker_and_talk_type_are_confirmed(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/sections/kept/video.mp4',
            'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'confidence_level' => 'high',
            'publication_candidate_extraction' => [
                'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                ...$this->cutUnderCurrentProcessing(),
            ],
            'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Jane Doe', 'source' => 'manual']],
            'talk_type' => ['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'testimony', 'user_id' => 1, 'at' => now()->toIso8601String()]],
        ]);
        $section->save();
        PublicationCandidateFixture::recordDigests($section);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->never())->method('extractMedia');
        $videoExtractor->expects($this->never())->method('storePublicAudio');

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $this->assertSame('sermons/sections/kept/video.mp4', $section->refresh()->extracted_video_path);
    }

    /**
     * Review finding 9: a candidate is reused only while its files are the bytes it was cut to;
     * one whose file changed at the same key is cut again.
     */
    #[Test]
    public function a_candidate_whose_file_changed_under_its_key_is_cut_again(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id, 'section_type' => ServiceSectionType::ShortTalk->value,
            'asset_disk' => 'public', 'extracted_video_path' => 'sermons/sections/kept/video.mp4', 'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'publication_candidate_extraction' => ['processing_id' => $processingLog->processing_id, 'media_signature' => $section->mediaSignature(), ...$this->cutUnderCurrentProcessing()],
        ]);
        $section->save();
        $section = PublicationCandidateFixture::recordDigests($section);

        $this->assertTrue(PublicationCandidate::bytesMatch($section));
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'other-audio-of-the-same-length');
        $this->assertFalse(PublicationCandidate::bytesMatch($section->fresh()));
    }

    /**
     * §6.3: a candidate carries the sound that publishes, so one cut under other
     * processing or other audio settings is cut again rather than reused.
     *
     * @param  array<string, mixed>  $overrides  the run's speech overrides the candidate was cut with
     * @return array{media_processing: array<string, mixed>, audio_treatment: array{settings: array<string, mixed>}}
     */
    private function cutUnderCurrentProcessing(array $overrides = []): array
    {
        return [
            'media_processing' => MediaProcessingVersion::signature(),
            'audio_treatment' => ['settings' => AudioTreatmentSettings::for(AudioProfile::Speech, $overrides)->toArray()],
        ];
    }

    #[Test]
    public function reused_media_cut_under_older_processing_is_cut_again(): void
    {
        $this->assertReusedTalkIsCutAgain(['media_processing' => [...MediaProcessingVersion::signature(), 'version' => 6]]);
    }

    #[Test]
    public function a_song_candidate_cut_before_the_digital_zero_start_rule_is_regenerated(): void
    {
        [$processingLog, $section] = $this->songAwaitingCandidate();
        Bus::fake([AutoPublishServiceSection::class]);
        Storage::disk('public')->put('sermons/songs/old/video.mp4', 'old-song');
        $candidate = PublicationCandidateFixture::current(AudioProfile::Music);
        $candidate['media_processing']['version'] = 9;
        $section->update([
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/songs/old/video.mp4',
            'metadata' => [...$section->metadata->toArray(), 'publication_candidate_extraction' => [
                ...$candidate, 'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                'segments' => [['start_time' => 60.0, 'end_time' => 300.0]],
            ]],
        ]);
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', null, PublicationCandidateFixture::audioReport(AudioProfile::Music)));

        $this->prepare($processingLog, $videoExtractor);

        $this->assertSame((int) config('media-processing.media_processing_version'), $section->fresh()->metadata->raw['publication_candidate_extraction']['media_processing']['version']);
        $this->assertNotSame('sermons/songs/old/video.mp4', $section->fresh()->extracted_video_path);
    }

    #[Test]
    public function reused_media_cut_with_other_audio_settings_is_cut_again(): void
    {
        $this->assertReusedTalkIsCutAgain($this->cutUnderCurrentProcessing(['hum_hz' => 50]));
    }

    /** @param  array<string, mixed>  $provenance  how the kept candidate was cut */
    private function assertReusedTalkIsCutAgain(array $provenance): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/sections/kept/video.mp4',
            'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'confidence_level' => 'high',
            'publication_candidate_extraction' => [
                'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                ...$provenance,
            ],
            'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Jane Doe', 'source' => 'manual']],
            'talk_type' => ['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'testimony', 'user_id' => 1, 'at' => now()->toIso8601String()]],
        ]);
        $section->save();
        $this->bankNoWordOutputEdges($processingLog);
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')
            ->with($this->anything(), $this->anything(), AudioProfile::Speech)
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3', ['settings' => []]));
        $videoExtractor->expects($this->once())->method('storePublicAudio')->willReturn([
            'audio_path' => 'sermons/sections/fresh/audio.mp3', 'full_path' => '', 'size' => 1024,
        ]);

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $this->assertSame('sermons/sections/fresh/audio.mp3', $section->refresh()->extracted_audio_path);
    }

    /**
     * S6/I4: reused media is judged by the cut it recorded. A recorded cut that misses its own
     * section is never republished: it differs from the cut planned now, so it is cut again.
     * A previously blocked candidate with no recorded spans must also prove its replacement.
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function an_incorrect_cut_or_a_blocked_clip_without_recorded_spans_is_cut_again(bool $blockedLegacy): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/sections/kept/video.mp4',
            'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'confidence_level' => 'high',
            ...($blockedLegacy ? ['publication_candidate_extraction_blocked' => ['reason' => 'cut_plan_invalid']] : []),
            'publication_candidate_extraction' => [
                'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                ...$this->cutUnderCurrentProcessing(),
                ...($blockedLegacy ? [] : ['segments' => [['start_time' => 10.0, 'end_time' => 50.0]]]),
            ],
        ]);
        $section->save();
        PublicationCandidateFixture::recordDigests($section);
        $this->bankNoWordOutputEdges($processingLog);
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'temp/section-audio.mp3', 'full_path' => Storage::disk('local')->path('temp/section-audio.mp3'),
            'original_size' => 1024, 'final_size' => 1024, 'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true,
        ]);
        Storage::disk('local')->put('temp/section-audio.mp3', 'fresh-section-audio');

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertArrayNotHasKey('publication_candidate_extraction_blocked', $section->metadata->raw);
        $this->assertEquals([['start_time' => 120.0, 'end_time' => 420.0]], $section->metadata->raw['publication_candidate_extraction']['segments']);
    }

    /**
     * I4: reuse was keyed on the section's bounds and a hand-bumped media version, but the cut
     * also follows the transcript, edge words and cutting rules; 5 of canary 10's 20 candidates
     * would be reused 2-6 s off the cut planned now. Media is reused only for the cut it holds.
     */
    #[Test]
    public function reused_media_cut_differently_from_the_plan_now_is_cut_again(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/sections/kept/video.mp4',
            'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'confidence_level' => 'high',
            'publication_candidate_extraction' => [
                'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                ...$this->cutUnderCurrentProcessing(),
                PublicationCandidate::DIGESTS_KEY => PublicationCandidate::digests($section, 'public'),
                'segments' => [['start_time' => 117.5, 'end_time' => 420.0]],
            ],
        ]);
        $section->save();
        $this->bankNoWordOutputEdges($processingLog);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        Storage::disk('local')->put($expectedAudioPath, 'fresh-section-audio');
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => $segments[0]['start_time'] === 120.0), $this->anything(), $this->anything())
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->method('storePublicAudio')->willReturn([
            'audio_path' => $expectedAudioPath,
            'full_path' => Storage::disk('local')->path($expectedAudioPath),
            'original_size' => 1024,
            'final_size' => 1024,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $this->assertEquals([['start_time' => 120.0, 'end_time' => 420.0]], $section->refresh()->metadata->raw['publication_candidate_extraction']['segments']);
    }

    /** Talk 1352, 2026-12-30: noise removal had silenced a remark, and its cut had not moved, so nothing would cut it again. */
    #[Test]
    public function media_whose_cut_has_not_moved_is_cut_again_only_when_its_section_is_named(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/sections/kept/video.mp4',
            'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'confidence_level' => 'high',
            'publication_candidate_extraction' => [
                'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                ...$this->cutUnderCurrentProcessing(),
                PublicationCandidate::DIGESTS_KEY => PublicationCandidate::digests($section, 'public'),
                'segments' => [['start_time' => 120.0, 'end_time' => 420.0]],
            ],
        ]);
        $section->save();
        $this->bankNoWordOutputEdges($processingLog);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        Storage::disk('local')->put($expectedAudioPath, 'fresh-section-audio');
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => $segments[0]['start_time'] === 120.0), $this->anything(), $this->anything())
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->method('storePublicAudio')->willReturn([
            'audio_path' => $expectedAudioPath,
            'full_path' => Storage::disk('local')->path($expectedAudioPath),
            'original_size' => 1024,
            'final_size' => 1024,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        $prepare = function (array $recutSectionIds) use ($processingLog, $videoExtractor): void {
            $job = new PrepareSectionPublicationCandidates($processingLog->refresh());
            $job->recutSectionIds = $recutSectionIds;
            $this->handleJob(
                $job,
                $videoExtractor,
                app(StorageAdapterHelper::class),
                app(SectionPublicationHandlerFactory::class),
                app(ServiceSectionPublicationTransitionService::class)
            );
        };

        $prepare([$section->id + 1]);
        $this->assertSame('sermons/sections/kept/audio.mp3', $section->refresh()->extracted_audio_path);

        $prepare([$section->id]);
        $this->assertSame($expectedAudioPath, $section->refresh()->extracted_audio_path);
    }

    /**
     * Operator, 2026-10-07: a song clip's sound fades into the speech after it. The fade is part of
     * the cut: media recorded with another fade is cut again, though its bounds match.
     */
    #[Test]
    public function reused_media_faded_differently_from_the_plan_now_is_cut_again(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create(['source_file_path' => 'livestreams/source.mp4']);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('public')->put('sermons/sections/kept/video.mp4', 'kept-video');
        Storage::disk('public')->put('sermons/sections/kept/audio.mp3', 'kept-audio');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'asset_disk' => 'public',
            'extracted_video_path' => 'sermons/sections/kept/video.mp4',
            'extracted_audio_path' => 'sermons/sections/kept/audio.mp3',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);
        $section->metadata = ServiceSectionMetadata::fromArray([
            'confidence_level' => 'high',
            'publication_candidate_extraction' => [
                'processing_id' => $processingLog->processing_id,
                'media_signature' => $section->mediaSignature(),
                ...$this->cutUnderCurrentProcessing(),
                'segments' => [['start_time' => 120.0, 'end_time' => 420.0]],
                'audio_fade_out' => 2.0,
            ],
        ]);
        $section->save();
        $this->bankNoWordOutputEdges($processingLog);
        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        Storage::disk('local')->put($expectedAudioPath, 'fresh-section-audio');
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->with($this->anything(), $this->callback(fn (array $segments): bool => $segments[0]['start_time'] === 120.0), $this->anything(), $this->anything(), null)
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->method('storePublicAudio')->willReturn([
            'audio_path' => $expectedAudioPath,
            'full_path' => Storage::disk('local')->path($expectedAudioPath),
            'original_size' => 1024,
            'final_size' => 1024,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $this->assertEquals([['start_time' => 120.0, 'end_time' => 420.0]], $section->refresh()->metadata->raw['publication_candidate_extraction']['segments']);
    }

    /**
     * A candidate is always cut to the configured candidate disk, so a section
     * still naming the disk a previous promotion moved it to describes bytes that
     * are somewhere else.
     *
     * Found by P8-Q13a step 1: section 2714 on run 1220 had been promoted to
     * `historic_quarantine` on 2026-09-07 and its quarantine copy later went
     * missing. The re-cut wrote the replacement to staging and left `asset_disk`
     * naming quarantine, so `extractedAssetDisk()` kept reading the wrong disk and
     * `HistoricAssetPromotion` failed the whole run with "on neither staging nor
     * quarantine". Same root cause as P8-Q3: the writer used the configured disk
     * and the row went on naming another.
     */
    #[Test]
    public function it_records_the_disk_a_recut_candidate_was_actually_written_to(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('elsewhere');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.section_publishing.retain_unpublished_hours' => 48,
            'media-processing.speaker_identification.enabled' => false,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'fresh-section-video');

        // Promoted to another disk once, and that copy is gone — nothing on
        // `elsewhere` holds the recorded path any more.
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => ['confidence_level' => 'high'],
            'extracted_video_path' => 'section-publications/gone/video.mp4',
            'extracted_audio_path' => 'section-publications/gone/audio.mp3',
            'asset_disk' => 'elsewhere',
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);

        $expectedAudioPath = 'section-publications/'.$section->id.'-0123456789abcdef/'.$processingLog->processing_id.'_section_'.$section->id.'.mp3';
        Storage::disk('local')->put($expectedAudioPath, 'fresh-section-audio');

        $videoExtractor = $this->createStub(VideoExtractionService::class);
        $videoExtractor->method('extractMedia')->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->method('storePublicAudio')->willReturn([
            'audio_path' => $expectedAudioPath,
            'full_path' => Storage::disk('local')->path($expectedAudioPath),
            'original_size' => 1024,
            'final_size' => 1024,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $this->assertSame(MediaAssetPath::disk(), $section->extractedAssetDisk());
        $this->assertTrue(
            Storage::disk($section->extractedAssetDisk())->exists((string) $section->extracted_video_path),
            'the row must name the disk the candidate was written to',
        );
    }

    /**
     * A recut is dispatched from a web request, where no staging context is
     * active. Without this the queue payload carries none, the worker resolves
     * `source_file_path` against the plain disk root instead of the run's batch
     * root, and preparation fails with "source video file not found" -- the same
     * failure shape that once blocked historic retries.
     */
    #[Test]
    public function a_standalone_dispatch_enters_the_runs_recorded_historic_staging_context(): void
    {
        Queue::fake();

        $operation = $this->createHistoricImportOperation();
        $context = $this->stagingContext();

        $log = MediaProcessingLog::factory()->livestream()->create([
            'historic_import_operation_id' => $operation->id,
            'source_file_path' => 'historic/source.mp4',
            'processing_metadata' => [
                'historic_import' => ['staging_context' => $context->toArray()],
            ],
        ]);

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
                $this->observed[] = $context->batchRoot;

                return $callback();
            }
        };
        app()->instance(HistoricStagingContextRegistry::class, $registry);

        $this->assertFalse($registry->isActive(), 'A web request must start with no active staging context.');

        PrepareSectionPublicationCandidates::dispatchStandalone($log->fresh());

        $this->assertSame(['batches/20260901-canary'], $registry->observed);
        Queue::assertPushed(PrepareSectionPublicationCandidates::class);
    }

    /** An ordinary run ends as a historic one does. Promotion does nothing for it, and cleanup closes it. */
    #[Test]
    public function a_standalone_ordinary_preparation_ends_as_its_chain_does(): void
    {
        Storage::fake('local');
        Bus::fake();
        config(['media-processing.section_publishing.enabled' => true, 'media-processing.storage.temp_disk' => 'local']);

        $processingLog = MediaProcessingLog::factory()->livestream()->completed()->create(['source_file_path' => 'temp/recut-source.mp4']);

        $this->prepareInChain(new PrepareSectionPublicationCandidates($processingLog, true));

        $this->assertSame(ProcessingStatus::Processing, $processingLog->fresh()->status);
        Bus::assertChained([PromoteHistoricAssets::class, CleanupTemporaryFiles::class]);
    }

    #[Test]
    public function a_standalone_dispatch_for_an_ordinary_run_needs_no_staging_context(): void
    {
        Queue::fake();

        $log = MediaProcessingLog::factory()->livestream()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        PrepareSectionPublicationCandidates::dispatchStandalone($log);

        Queue::assertPushed(PrepareSectionPublicationCandidates::class);
    }

    #[Test]
    public function it_extracts_a_reviewed_childrens_talk_recut_exactly_once_and_keeps_approval_mandatory(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'start_time' => 600.0,
            'end_time' => 760.5,
            'metadata' => [
                'confidence_level' => 'high',
                'talk_speaker' => [
                    'reviewed' => [
                        'preacher_id' => null,
                        'preacher_name' => 'Mary Helper',
                        'source' => 'manual',
                    ],
                ],
            ],
        ]);

        $capturedSegment = null;
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturnCallback(function (string $inputPath, array $segments) use (&$capturedSegment): ExtractedMedia {
                $segment = (object) $segments[0];
                $capturedSegment = [
                    'start_time' => $segment->start_time,
                    'end_time' => $segment->end_time,
                ];
                Storage::disk('local')->put('temp/reviewed-child.mp4', 'recut-video');

                return new ExtractedMedia('temp/reviewed-child.mp4', 'temp/section-audio.mp3', $this->cutUnderCurrentProcessing()['audio_treatment']);
            });
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturnCallback(function (string $tempPath, string $filename, string $disk, string $directory): array {
                $audioPath = $directory.'/'.$filename;
                Storage::disk($disk)->put($audioPath, 'recut-audio');

                return [
                    'audio_path' => $audioPath,
                    'full_path' => Storage::disk($disk)->path($audioPath),
                    'original_size' => 1024,
                    'final_size' => 1024,
                    'compression_applied' => false,
                    'compression_ratio' => 1.0,
                    'valid_for_transcription' => true,
                ];
            });

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );
        $section->refresh();
        $firstMetadata = $section->metadata?->toArray();
        $firstUpdatedAt = $section->updated_at?->toISOString();
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );

        $section->refresh();

        $this->assertSame([
            'start_time' => 600.0,
            'end_time' => 760.5,
        ], $capturedSegment);
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertTrue($section->hasResolvedTalkSpeaker());
        $this->assertSame(760.5, $section->metadata['short_talk_boundary']['candidate']['end_time'] ?? null);
        $this->assertSame($firstMetadata, $section->metadata?->toArray());
        $this->assertSame($firstUpdatedAt, $section->updated_at?->toISOString());
    }

    /** @return array<string, array{ServiceSectionPublicationStatus}> */
    public static function automaticSongPublicationStates(): array
    {
        return [
            'fresh' => [ServiceSectionPublicationStatus::NotApplicable],
            'already pending' => [ServiceSectionPublicationStatus::PendingApproval],
        ];
    }

    #[Test]
    #[DataProvider('automaticSongPublicationStates')]
    public function it_dispatches_auto_publish_for_confirmed_song_sections(ServiceSectionPublicationStatus $initialStatus): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'short_talk' => TalkPublicationHandler::class,
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => $song->id,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'church_service_id' => $churchService->id,
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => $initialStatus,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);
        $this->storeCleanSongBoundaryArtifacts($section);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        // Preparation queues both shapes; automatic approval owns the pending transition.
        $this->assertSame($initialStatus, $section->publication_status);
        $this->assertNotNull($section->extracted_video_path);
        $this->assertNull($section->extracted_audio_path);
        $this->assertNotNull($section->extracted_at);

        Bus::assertNotDispatched(AutoPublishServiceSection::class);
        $this->assertSame($section->id, unserialize($job->chained[0])->serviceSectionId);
    }

    /** @return array<string, array{bool}> */
    public static function lanes(): array
    {
        return ['weekly' => [false], 'historic' => [true]];
    }

    /**
     * Runs 956 and 964, 2026-12-06: automatic publication was queued apart from the run's chain,
     * so promotion ran before the talk existed and left it on staging. Every run publishes next in
     * its own chain, ahead of whatever follows (#1503).
     */
    #[Test]
    #[DataProvider('lanes')]
    public function a_runs_automatic_publication_runs_next_in_its_chain(bool $historic): void
    {
        Bus::fake([AutoPublishServiceSection::class]);
        [$section, $processingLog] = $this->autoPublishableSong($historic);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $job->chained = [serialize(new PromoteHistoricAssets($processingLog)), serialize(new CleanupTemporaryFiles($processingLog))];
        $this->prepareInChain($job);

        Bus::assertNotDispatched(AutoPublishServiceSection::class);
        $this->assertCount(3, $job->chained);
        $next = unserialize($job->chained[0]);
        $this->assertInstanceOf(AutoPublishServiceSection::class, $next);
        $this->assertSame($section->id, $next->serviceSectionId);
        $this->assertSame($historic ? config('media-processing.historic_import.stages.orchestration.queue') : 'livestream-processing', $next->queue);
        $this->assertInstanceOf(PromoteHistoricAssets::class, unserialize($job->chained[1]));
    }

    #[Test]
    #[DataProvider('lanes')]
    public function a_standalone_preparation_publishes_before_it_promotes(bool $historic): void
    {
        Bus::fake();
        [, $processingLog] = $this->autoPublishableSong($historic);
        PrepareSectionPublicationCandidates::registerHistoricNestedJob($processingLog);

        $this->prepareInChain(new PrepareSectionPublicationCandidates($processingLog, true));

        Bus::assertChained([AutoPublishServiceSection::class, PromoteHistoricAssets::class, CleanupTemporaryFiles::class]);
    }

    /** @return array<string, array{array<string, mixed>, ServiceSectionPublicationStatus}> */
    public static function publicationDecisions(): array
    {
        return [
            'clean' => [[], ServiceSectionPublicationStatus::Published],
            'waiting for approval, clean' => [['publication_status' => ServiceSectionPublicationStatus::PendingApproval], ServiceSectionPublicationStatus::Published],
            'inferred match' => [['song_match_type' => ServiceSectionSongMatchType::Inferred->value], ServiceSectionPublicationStatus::PendingApproval],
            'unmatched' => [['song_match_type' => ServiceSectionSongMatchType::Unmatched->value], ServiceSectionPublicationStatus::NotApplicable],
            'rejected' => [['publication_status' => ServiceSectionPublicationStatus::Rejected], ServiceSectionPublicationStatus::Rejected],
        ];
    }

    /**
     * #1503: the same saved inputs get the same clip and the same decision in either lane. Only where
     * the result goes differs: a weekly clip is public, a historic one waits for its release.
     *
     * @param  array<string, mixed>  $section
     */
    #[Test]
    #[DataProvider('publicationDecisions')]
    public function weekly_and_historic_runs_decide_a_songs_publication_alike(array $section, ServiceSectionPublicationStatus $decision): void
    {
        $outcomes = [];

        foreach ([false, true] as $historic) {
            [$song, $processingLog] = $this->autoPublishableSong($historic);
            $song->update($section);
            $job = new PrepareSectionPublicationCandidates($processingLog->fresh());
            $this->prepareInChain($job);

            while ($job->chained !== []) {
                $next = unserialize($job->chained[0]);
                $next->chained = array_slice($job->chained, 1);
                app()->call([$next, 'handle']);
                $job = $next;
            }

            $song->refresh();
            $video = SongVideo::query()->where('service_section_id', $song->id)->first();
            $outcomes[] = [
                'status' => $song->publication_status,
                'needs_manual_review' => $song->needs_manual_review,
                'reasons' => $song->metadata->raw['song_publication_review']['reasons'] ?? [],
                'times' => [$song->start_time, $song->end_time],
                'clip' => $video?->only(['duration', 'media_kind', 'mime_type', 'quiet_recording', 'is_featured']),
            ];
            $this->assertSame($decision, $song->publication_status);

            if ($video !== null) {
                $this->assertSame($historic ? SermonPublicationState::Quarantined : SermonPublicationState::Published, $video->publication_state);
                $this->assertSame($processingLog->historic_import_operation_id, $video->historic_import_operation_id);
            }
        }

        $this->assertEquals($outcomes[0], $outcomes[1]);
    }

    private function prepareInChain(PrepareSectionPublicationCandidates $job): void
    {
        $videoExtractor = $this->createStub(VideoExtractionService::class);
        $videoExtractor->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3', PublicationCandidateFixture::audioReport(AudioProfile::Music)));

        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );
    }

    private function stagingContext(): HistoricStagingContext
    {
        return new HistoricStagingContext(
            manifestHash: str_repeat('a', 64),
            planHash: str_repeat('b', 64),
            stagingDisk: 'historic_staging',
            batchRoot: 'batches/20260901-canary',
            storageIdentity: [
                'driver' => 'local',
                'bucket' => null,
                'root_fingerprint' => str_repeat('c', 64),
                'prefix_fingerprint' => str_repeat('d', 64),
            ],
        );
    }

    /** @return array{0: ServiceSection, 1: MediaProcessingLog} */
    private function autoPublishableSong(bool $historic): array
    {
        // HistoricWorkerStorageIsolationTest covers the disks a staging context switches to.
        $registry = $this->createStub(HistoricStagingContextRegistry::class);
        $registry->method('within')->willReturnCallback(static fn (HistoricStagingContext $context, \Closure $callback): mixed => $callback());
        app()->instance(HistoricStagingContextRegistry::class, $registry);

        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'short_talk' => TalkPublicationHandler::class,
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => Song::factory()->create()->id,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'church_service_id' => $churchService->id,
            'historic_import_operation_id' => $historic ? $this->createHistoricImportOperation()->id : null,
            'processing_metadata' => $historic ? ['historic_import' => ['staging_context' => $this->stagingContext()->toArray()]] : [],
        ]);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);
        $this->storeCleanSongBoundaryArtifacts($section);

        return [$section, $processingLog->fresh()];
    }

    /**
     * §6.3: a song publishes its candidate unchanged, so a clip left at its recorded
     * loudness, or one that measured off target, reaches a person instead.
     *
     * @param  array<string, mixed>  $report
     */
    #[Test]
    #[DataProvider('soundDoubts')]
    public function a_song_whose_sound_needs_hearing_is_routed_to_review(array $report, string $kind): void
    {
        Bus::fake([AutoPublishServiceSection::class]);
        [$processingLog, $section] = $this->songAwaitingCandidate();
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', null, PublicationCandidateFixture::audioReport(AudioProfile::Music, report: $report)));

        $this->prepare($processingLog, $videoExtractor);

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertSame([$kind], array_column($section->metadata->raw['song_publication_review']['reasons'], 'kind'));
        Storage::disk('public')->assertExists($section->extracted_video_path);
        Bus::assertNotDispatched(AutoPublishServiceSection::class);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function soundDoubts(): array
    {
        return [
            'left untreated' => [['parts' => [['untreated_reason' => 'too_quiet', 'measured' => null]]], SongPublicationReviewPolicy::SOUND_UNTREATED],
            'missed its target' => [['loudness_misses' => ['part 1 video integrated -18.4 LUFS, target -16.0 ±1.0']], SongPublicationReviewPolicy::LOUDNESS_MISSED],
        ];
    }

    #[Test]
    public function a_published_song_recut_under_a_new_recording_override_publishes_the_new_sound(): void
    {
        [$processingLog, $section] = $this->songAwaitingCandidate();
        $publishedPath = 'sermons/songs/'.$section->churchServiceItem->song_id.'/'.$section->id.'.mp4';
        Storage::disk('public')->put($publishedPath, 'old-sound');
        $candidate = PublicationCandidateFixture::current(AudioProfile::Music);
        $section->update([
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_at' => now(),
            'asset_disk' => 'public',
            'extracted_video_path' => $publishedPath,
            'extracted_at' => now(),
            'metadata' => [
                ...$section->metadata->toArray(),
                'publication_candidate_extraction' => [...$candidate, 'processing_id' => $processingLog->processing_id, 'media_signature' => $section->mediaSignature()],
                'song_video_extraction' => ['media_signature' => $section->mediaSignature(), 'candidate_id' => $candidate['candidate_id']],
            ],
        ]);
        $songVideo = SongVideo::factory()->create(['song_id' => $section->churchServiceItem->song_id, 'service_section_id' => $section->id, 'video_file_path' => $publishedPath, 'asset_disk' => 'public']);
        $processingLog->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'audio_treatment_overrides' => ['music' => ['target_lufs' => -18.0]]]);
        Storage::disk('local')->put('temp/section-video.mp4', 'new-sound');
        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', null, PublicationCandidateFixture::audioReport(AudioProfile::Music, ['target_lufs' => -18.0])));

        $this->prepare($processingLog, $videoExtractor);

        $songVideo->refresh();
        $this->assertSame('local', $songVideo->asset_disk);
        $this->assertSame('new-sound', Storage::disk($songVideo->asset_disk)->get($songVideo->video_file_path));
        $this->assertSame($songVideo->asset_disk, $section->fresh()->extractedAssetDisk());
        $this->assertSame(
            $section->fresh()->metadata->raw['publication_candidate_extraction']['candidate_id'],
            $section->fresh()->metadata->raw['song_video_extraction']['candidate_id'],
        );
    }

    /**
     * A confirmed whole song on a run whose source is staged, its clean boundary banked.
     *
     * @return array{0: MediaProcessingLog, 1: ServiceSection}
     */
    private function songAwaitingCandidate(): array
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['song' => SongPublicationHandler::class],
        ]);
        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create(['church_service_id' => $churchService->id, 'song_id' => Song::factory()->create()->id]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'church_service_id' => $churchService->id,
        ]);
        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);
        $this->storeCleanSongBoundaryArtifacts($section);

        return [$processingLog, $section->fresh()];
    }

    private function prepare(MediaProcessingLog $processingLog, VideoExtractionService $videoExtractor): void
    {
        $this->handleJob(
            new PrepareSectionPublicationCandidates($processingLog),
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );
    }

    #[Test]
    public function it_routes_inferred_song_sections_to_review_instead_of_auto_publish(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => $song->id,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'church_service_id' => $churchService->id,
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Inferred->value,
            'metadata' => [],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);
        $this->storeCleanSongBoundaryArtifacts($section);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertNotNull($section->extracted_video_path);
        $this->assertNotNull($section->unpublished_expires_at);
        $this->assertSame(
            ['inferred_song_match'],
            array_column($section->metadata->toArray()['song_publication_review']['reasons'], 'kind'),
        );
        Bus::assertNotDispatched(AutoPublishServiceSection::class);
    }

    /** Operator ruling 2026-10-10: a spoken introduction may be in the song clip, so it is not held. */
    #[Test]
    public function it_releases_a_song_that_opens_with_its_spoken_introduction(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.transcript_disk' => 'local',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => $song->id,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
            'church_service_id' => $churchService->id,
        ]);
        $transcriptPath = 'service-transcripts/test-'.$processingLog->processing_id.'.normalized.json';
        $rmsPath = 'service-transcripts/test-'.$processingLog->processing_id.'.rms.json';

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');
        Storage::disk('local')->put($transcriptPath, json_encode([
            'cues' => [
                ['start' => 60.0, 'end' => 72.0, 'text' => 'Please stand as we sing.'],
                ['start' => 80.0, 'end' => 180.0, 'text' => 'We will sing now.'],
            ],
            'duration' => 300.0,
            'source' => 'mock',
        ], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put($rmsPath, implode("\n", [
            'pts_time:60.000',
            'lavfi.astats.Overall.RMS_level=-20.0',
            'pts_time:72.000',
            'lavfi.astats.Overall.RMS_level=-20.0',
            'pts_time:76.000',
            'lavfi.astats.Overall.RMS_level=-20.0',
            'pts_time:80.000',
            'lavfi.astats.Overall.RMS_level=-20.0',
        ]));
        $processingLog->putServiceTranscriptPath($transcriptPath);
        $processingLog->forceFill(['rms_log_path' => $rmsPath])->save();
        $this->bankNoWordOutputEdges($processingLog);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $this->bankNoWordOutputEdges($processingLog);
        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );

        $section->refresh();

        $this->assertNotSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertArrayNotHasKey('song_publication_review', $section->metadata->toArray());
        $this->assertSame(
            'spoken_introduction',
            $section->metadata->toArray()['song_publication_boundary']['start_evidence']['basis'],
        );
        $this->assertSame(60.0, (float) $section->start_time);
        $this->assertSame(300.0, (float) $section->end_time);
        $this->assertSame($section->id, unserialize($job->chained[0])->serviceSectionId);
    }

    #[Test]
    public function historic_completion_suppresses_notifications_and_owns_nested_publication_work(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);
        Mail::fake();

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
            'media-processing.email.send_success_notifications' => true,
            'media-processing.email.admin_email' => 'admin@example.com',
        ]);

        $operation = $this->createHistoricImportOperation();
        $song = Song::factory()->create();
        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => $song->id,
        ]);
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
            'source_file_path' => 'livestreams/source.mp4',
            'church_service_id' => $churchService->id,
            'processing_metadata' => [
                'historic_import' => [
                    'operation_id' => $operation->operation_id,
                    'job_key' => 'historic-video-job',
                ],
            ],
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);
        $this->storeCleanSongBoundaryArtifacts($section);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $preparation = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $preparation,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class),
        );
        $this->handleJob(new SendCompletionNotification($processingLog));

        $nestedJob = HistoricImportNestedJob::query()->sole();

        $this->assertSame($operation->id, $nestedJob->historic_import_operation_id);
        $this->assertSame($processingLog->id, $nestedJob->media_processing_log_id);
        $this->assertSame(AutoPublishServiceSection::class, $nestedJob->job_type);
        $this->assertSame("auto-publish-section-{$section->id}", $nestedJob->job_key);
        $this->assertSame('queued', $nestedJob->state);
        // A historic run publishes next in its own chain, ahead of promotion.
        Bus::assertNotDispatched(AutoPublishServiceSection::class);
        $chained = unserialize($preparation->chained[0]);
        $this->assertInstanceOf(AutoPublishServiceSection::class, $chained);
        $this->assertSame($section->id, $chained->serviceSectionId);
        Mail::assertNothingSent();
        $this->assertSame(['success'], $operation->alerts()->pluck('kind')->all());
        $this->assertSame(1, $operation->journalEntries()->where('event', 'notification_suppressed')->count());
    }

    #[Test]
    public function it_skips_unmatched_song_sections_as_ineligible(): void
    {
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $item = ChurchServiceItem::factory()->create(['song_id' => $song->id]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
        ]);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->never())->method('extractMedia');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);

        Bus::assertNotDispatched(AutoPublishServiceSection::class);
    }

    #[Test]
    public function it_does_not_extract_audio_for_song_sections(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake([AutoPublishServiceSection::class]);

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => [
                'song' => SongPublicationHandler::class,
            ],
        ]);

        $song = Song::factory()->create();
        $item = ChurchServiceItem::factory()->create(['song_id' => $song->id]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 60.0,
            'end_time' => 300.0,
        ]);

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        // The key assertion: audio extraction should NEVER be called for songs.
        $videoExtractor->expects($this->never())
            ->method('storePublicAudio');

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();
        $this->assertNotNull($section->extracted_video_path);
        $this->assertNull($section->extracted_audio_path);
    }

    /**
     * Audio and video of one section must land on the same disk. Changing only
     * the video's disk would split the pair, and DeleteLivestreamUpload's
     * per-field disk map would then be right about one and wrong about the other.
     */
    #[Test]
    public function it_extracts_candidate_audio_onto_the_same_disk_and_directory_as_the_video(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class],
            'media-processing.speaker_identification.enabled' => false,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'source_file_path' => 'livestreams/source.mp4',
        ]);

        Storage::disk('local')->put('livestreams/source.mp4', 'source-video');
        Storage::disk('local')->put('temp/section-video.mp4', 'section-video');

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $processingLog->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'status' => ServiceSectionStatus::Identified->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => ['confidence_level' => 'high'],
            'start_time' => 120.0,
            'end_time' => 420.0,
        ]);

        $capturedAudioDirectory = null;

        $videoExtractor = $this->createMock(VideoExtractionService::class);
        $videoExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn(new ExtractedMedia('temp/section-video.mp4', 'temp/section-audio.mp3'));
        $videoExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->with(
                $this->anything(),
                $this->anything(),
                'public',
                $this->callback(function (?string $directory) use (&$capturedAudioDirectory): bool {
                    $capturedAudioDirectory = $directory;

                    return true;
                }),
            )
            ->willReturn([
                'audio_path' => 'section-publications/captured/audio.mp3',
                'full_path' => '/tmp/audio.mp3',
                'original_size' => 1024,
                'final_size' => 1024,
                'compression_applied' => false,
                'compression_ratio' => 1.0,
                'valid_for_transcription' => true,
            ]);

        $job = new PrepareSectionPublicationCandidates($processingLog);
        $this->handleJob(
            $job,
            $videoExtractor,
            app(StorageAdapterHelper::class),
            app(SectionPublicationHandlerFactory::class),
            app(ServiceSectionPublicationTransitionService::class)
        );

        $section->refresh();

        $videoPath = $this->assertCandidateVideoPath($section);
        $this->assertSame(dirname($videoPath), $capturedAudioDirectory);
    }

    /**
     * Asserts the stored candidate video path has the shape WP4 requires, and
     * returns it.
     *
     * The clips are unpublished review material on a public-read bucket, so the
     * key must not be derivable from the section id — hence the trailing
     * component. It is deliberately not recomputed here: a test that repeated
     * the derivation would only be comparing it to itself.
     */
    private function assertCandidateVideoPath(ServiceSection $section): string
    {
        $path = (string) $section->extracted_video_path;

        $this->assertMatchesRegularExpression(
            '#^section-publications/'.$section->id.'-[0-9a-f]{16}/video\.mp4$#',
            $path,
            'Candidate video must sit under a per-section directory that cannot be walked by id.',
        );

        return $path;
    }

    private function storeCleanSongBoundaryArtifacts(ServiceSection $section): void
    {
        config(['media-processing.storage.transcript_disk' => 'local']);

        $processingLog = $section->processingLog;
        $transcriptPath = 'service-transcripts/test-'.$processingLog->processing_id.'.normalized.json';
        $rmsPath = 'service-transcripts/test-'.$processingLog->processing_id.'.rms.json';

        Storage::disk('local')->put($transcriptPath, json_encode([
            'cues' => [[
                'start' => (float) $section->start_time,
                'end' => (float) $section->end_time,
                'text' => 'The song begins.',
            ]],
        ], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put(
            $rmsPath,
            "pts_time:{$section->start_time}\nlavfi.astats.Overall.RMS_level=-20.0",
        );

        $processingLog->putServiceTranscriptPath($transcriptPath);
        $processingLog->forceFill(['rms_log_path' => $rmsPath])->save();
        $this->bankNoWordOutputEdges($processingLog);
    }
}
