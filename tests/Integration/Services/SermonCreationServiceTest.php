<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\SaveSermonDetails;
use App\Data\SermonCreationOptions;
use App\Enums\PreacherSource;
use App\Enums\ProcessingIntent;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\SermonTitleProvenance;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Enums\TitleGenerationStrategy;
use App\Exceptions\SermonRichnessDowngradeException;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\Sermon\SermonCreationService;
use App\Services\Sermon\WeeklyPublicationGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class SermonCreationServiceTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private SermonCreationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->app->make(SermonCreationService::class);
    }

    /**
     * #1503: the same saved inputs make the same sermon in either lane, and neither is public yet. A
     * weekly sermon waits for the publish gate at the end of its run, a historic one for its release.
     */
    #[Test]
    public function weekly_and_historic_runs_make_the_same_sermon(): void
    {
        $made = [];

        foreach ([false, true] as $historic) {
            $log = MediaProcessingLog::factory()->livestream()->create([
                'historic_import_operation_id' => $historic ? $this->createHistoricImportOperation()->id : null,
                'processing_metadata' => ['recording_tail' => ['tail' => 'cut', 'decision' => 'partial', 'partial_recording' => true]],
            ]);
            $sermon = $this->service->createSermon($log, new SermonCreationOptions(
                audioFilePath: 'audio/new.mp3', originalFilename: 'new.mp3', sourceType: SermonSourceType::Livestream,
                videoFilePath: 'video/new.mp4', livestreamProcessingId: $log->processing_id,
                date: '2024-01-01', service: SermonService::Morning, preacher: 'Mark Drury', duration: 1800.0,
                aiAnalysis: ['title' => 'Grace for the weary', 'reference' => 'John 3:16'],
            ))->fresh();

            $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
            $this->assertSame($log->historic_import_operation_id, $sermon->historic_import_operation_id);
            $this->assertSame(! $historic, app(WeeklyPublicationGate::class)->awaits($sermon));

            $made[] = $sermon->only(['title', 'title_provenance', 'slug', 'date', 'service', 'content_type', 'source_type', 'preacher', 'preacher_id',
                'reference', 'reference_provenance', 'duration', 'filetype', 'audio_file_path', 'video_file_path', 'partial_recording']);
            $sermon->forceDelete();
        }

        $this->assertEquals($made[0], $made[1]);
        $this->assertTrue($made[0]['partial_recording']);
    }

    #[Test]
    #[TestWith(['2 John 1:10-11', false])]
    #[TestWith([null, false])]
    #[TestWith([null, true])]
    public function hand_ruled_references_survive_replacement_and_enrichment(?string $reference, bool $richer): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2024-01-01', 'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon, 'source_type' => SermonSourceType::AudioUpload,
            'audio_file_path' => 'audio/old.mp3', 'video_file_path' => null,
            'livestream_processing_id' => null, 'reference' => $reference,
            'reference_provenance' => 'curated',
        ]);
        $log = MediaProcessingLog::factory()->audio()->create(['processing_metadata' => []]);
        $result = $this->service->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'audio/new.mp3', originalFilename: 'replacement.mp3',
            sourceType: $richer ? SermonSourceType::VideoUpload : SermonSourceType::AudioUpload,
            videoFilePath: $richer ? 'video/new.mp4' : null,
            date: '2024-01-01', service: SermonService::Morning,
            id3Reference: '3 John 1:10-11', aiAnalysis: ['reference' => 'John 3:16'],
        ));
        $this->assertSame($existing->id, $result->id);
        $this->assertSame($reference, $result->reference);
        $this->assertSame('curated', $result->reference_provenance?->value);
        $this->assertSame($reference === null ? [] : ['2 John'], $result->scriptureFilters()->pluck('bible_book')->all());
    }

    #[Test]
    #[TestWith([true, 'curated'])]
    #[TestWith([false, 'ai_analysis'])]
    public function automatic_reference_writers_record_their_source_and_refresh_legacy_rows(bool $id3, string $provenance): void
    {
        $log = MediaProcessingLog::factory()->audio()->create(['processing_metadata' => []]);
        $options = new SermonCreationOptions(
            audioFilePath: 'audio/new.mp3', originalFilename: 'new.mp3',
            sourceType: SermonSourceType::AudioUpload,
            date: '2024-01-01', service: SermonService::Morning,
            id3Reference: $id3 ? '2 John 1:10-11' : null, aiAnalysis: ['reference' => '2 John 1:10-11'],
        );
        $fresh = $this->service->createSermon($log, $options);
        $this->assertSame($provenance, $fresh->reference_provenance?->value);
        $fresh->forceFill(['reference' => '3 John 1:10-11', 'reference_provenance' => null])->save();
        $refreshed = $this->service->createSermon($log, $options);
        $this->assertSame('2 John 1:10-11', $refreshed->reference);
        $this->assertSame($provenance, $refreshed->reference_provenance?->value);
    }

    #[Test]
    #[TestWith(['Ephesians 2', true, 'Ephesians 2'])]
    #[TestWith(['Ephesians 2', false, 'Ephesians 2:1-22'])]
    #[TestWith([null, true, 'Ephesians 2:1-22'])]
    public function a_bound_archive_rows_provided_reference_is_kept_and_a_blank_one_is_filled(?string $reference, bool $bound, string $expected): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2009-07-19', 'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon, 'source_type' => SermonSourceType::AudioUpload,
            'audio_file_path' => 'audio/old.mp3', 'video_file_path' => null,
            'livestream_processing_id' => null, 'reference' => $reference,
            'reference_provenance' => null,
        ]);
        $log = MediaProcessingLog::factory()->audio()->create([
            'processing_metadata' => $bound ? ['sermon_binding' => ['main_sermon_id' => $existing->id]] : [],
        ]);

        $result = $this->service->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'audio/new.mp3', originalFilename: 'replacement.mp3',
            sourceType: SermonSourceType::AudioUpload,
            date: '2009-07-19', service: SermonService::Morning,
            aiAnalysis: ['reference' => 'Ephesians 2:1-22'],
        ));

        $this->assertSame($existing->id, $result->id);
        $this->assertSame($expected, $result->reference);
    }

    /**
     * A historic run re-cutting an archive row wrote its staging paths onto the row while leaving it
     * published on the public disk, so until promotion (and for good when the run failed: 37, 540, 545
     * on 11-20, 235 on 11-29) the public row named files that were not there. The row takes the run's
     * custody in the same write, as a row the run creates does.
     */
    #[Test]
    #[TestWith([false], 'replaced')]
    #[TestWith([true], 'enriched')]
    public function a_historic_run_takes_custody_of_an_archive_row_in_the_write_that_gives_it_new_media(bool $enriched): void
    {
        config(['media-processing.storage.sermon_disk' => 'historic_staging', 'media-processing.storage.historic_staging_disk' => 'historic_staging']);
        $operation = $this->createHistoricImportOperation();
        $existing = Sermon::factory()->create([
            'date' => '2005-11-20', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon,
            'source_type' => $enriched ? SermonSourceType::AudioUpload : SermonSourceType::AudioService,
            'publication_state' => SermonPublicationState::Published, 'asset_disk' => null,
            'audio_file_path' => 'sermons/audio/2005/11/incumbent.mp3', 'video_file_path' => null,
            'livestream_processing_id' => null,
        ]);
        $log = MediaProcessingLog::factory()->audio()->create([
            'historic_import_operation_id' => $operation->id,
        ]);

        $result = $this->service->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'sermons/audio/run_sermon.mp3', originalFilename: 'service.mp3',
            sourceType: SermonSourceType::AudioService,
            date: '2005-11-20', service: SermonService::Evening,
        ))->refresh();

        $this->assertSame($existing->id, $result->id);
        $this->assertSame('sermons/audio/run_sermon.mp3', $result->audio_file_path);
        $this->assertSame(SermonPublicationState::Quarantined, $result->publication_state);
        $this->assertSame('historic_staging', $result->asset_disk);
        $this->assertSame($operation->id, $result->historic_import_operation_id);
        $snapshot = $log->fresh()->processing_metadata->toArray()['bound_rows_before_run'][0] ?? null;
        $this->assertSame($existing->id, $snapshot['sermon_id'] ?? null);
        $this->assertSame('sermons/audio/2005/11/incumbent.mp3', $snapshot['attributes']['audio_file_path'] ?? null);
        $this->assertSame('published', $snapshot['attributes']['publication_state'] ?? null);
    }

    #[Test]
    public function it_refuses_to_replace_media_owned_by_another_storage_custody(): void
    {
        config(['media-processing.storage.sermon_disk' => 'historic_staging']);
        $existingRun = MediaProcessingLog::factory()->livestream()->create();
        $existing = Sermon::factory()->create([
            'date' => '2026-06-28',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon,
            'source_type' => SermonSourceType::Livestream,
            'livestream_processing_id' => $existingRun->processing_id,
            'audio_file_path' => 'sermons/audio/retained.mp3',
            'video_file_path' => 'sermons/857/video.mp4',
            'asset_disk' => 'historic_quarantine',
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-06-28',
            'extracted_service' => SermonService::Morning,
            'audio_file_path' => 'sermons/audio/retry.mp3',
            'video_file_path' => 'sermons/857/video.mp4',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('owned by disk historic_quarantine');

        $this->service->createSermon($log, SermonCreationOptions::fromLivestream($log, []));

        self::assertSame('sermons/audio/retained.mp3', $existing->fresh()->audio_file_path);
    }

    /** 893 (2026-10-15): a weekly run in the round published its sermon onto the staging disk. */
    #[Test]
    public function a_weekly_run_writing_to_a_holding_disk_holds_its_sermon(): void
    {
        config(['media-processing.storage.sermon_disk' => 'historic_staging']);
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-11-17',
            'extracted_service' => SermonService::Morning,
            'audio_file_path' => 'sermons/audio/weekly.mp3',
        ]);

        $sermon = $this->service->createSermon($log, SermonCreationOptions::fromLivestream($log, []))->refresh();

        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $this->assertSame('historic_staging', $sermon->asset_disk);
        $this->assertNull($sermon->historic_import_operation_id);
    }

    /** G18: a weekly sermon starts unpublished and waits for the gate at the end of its chain. */
    #[Test]
    public function a_weekly_run_creates_its_sermon_unpublished_for_the_publish_gate(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-11-22',
            'extracted_service' => SermonService::Morning,
            'audio_file_path' => 'sermons/audio/weekly.mp3',
        ]);

        $sermon = $this->service->createSermon($log, SermonCreationOptions::fromLivestream($log, []))->refresh();

        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $this->assertNull($sermon->asset_disk);
        $this->assertSame(WeeklyPublicationGate::AWAITING, $sermon->recording_metadata[WeeklyPublicationGate::KEY]['state']);
        $this->assertSame($log->processing_id, $sermon->recording_metadata[WeeklyPublicationGate::KEY]['processing_id']);
        $this->assertTrue(app(WeeklyPublicationGate::class)->awaits($sermon));
    }

    /** G18: a talk is created when its section is approved for publication, which is its own gate. */
    #[Test]
    public function a_talk_published_from_an_approved_section_is_not_held_by_the_weekly_gate(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $preacher = Preacher::factory()->create(['name' => 'Mary Helper']);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'title' => "Children's Talk",
            'extracted_audio_path' => 'sermons/audio/section-55.mp3',
            'start_time' => 120.0, 'end_time' => 480.0, 'duration' => 360.0,
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => ['reviewed' => [
                    'preacher_id' => $preacher->id, 'preacher_name' => $preacher->name,
                    'source' => PreacherSource::Manual->value, 'confidence' => null,
                ]],
            ],
        ]);

        $talk = $this->service->createSermon(
            $log,
            SermonCreationOptions::fromServiceSection($section, $log, date: '2026-11-22', service: SermonService::Morning),
        )->refresh();

        $this->assertSame(TalkType::ChildrensTalk, $talk->content_type);
        $this->assertSame(SermonPublicationState::Published, $talk->publication_state);
        $this->assertFalse(app(WeeklyPublicationGate::class)->awaits($talk));
    }

    /**
     * A section's title is not a filename: "C. T. Studd: a hero of faith" once gave the filetype
     * " Studd: a hero of faith", too long for its column, and the talk failed to publish (round
     * runs 1313 and 1314, 12-07). A talk's file is the section's extracted audio.
     */
    #[Test]
    public function a_talk_titled_with_a_full_stop_takes_its_filetype_from_its_audio_file(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['original_filename' => 'service.mkv']);
        $preacher = Preacher::factory()->create(['name' => 'Mary Helper']);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'title' => 'C. T. Studd: a hero of faith',
            'extracted_audio_path' => 'sermons/audio/section-56.mp3',
            'start_time' => 120.0, 'end_time' => 480.0, 'duration' => 360.0,
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => ['reviewed' => [
                    'preacher_id' => $preacher->id, 'preacher_name' => $preacher->name,
                    'source' => PreacherSource::Manual->value, 'confidence' => null,
                ]],
            ],
        ]);

        $talk = $this->service->createSermon(
            $log,
            SermonCreationOptions::fromServiceSection($section, $log, date: '2026-11-22', service: SermonService::Morning),
        )->refresh();

        $this->assertSame('C. T. Studd: a hero of faith', $talk->title);
        $this->assertSame('mp3', $talk->filetype);
    }

    /**
     * A shorter title fitted the column and stored its fake extension: "Hero of faith: C. S. Lewis"
     * was written as " Lewis" (sermon 1341, 12-07). Re-publishing replaces the talk's audio, and
     * its filetype with it.
     */
    #[Test]
    public function a_republished_talk_replaces_a_filetype_taken_from_its_title(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['original_filename' => 'service.mkv']);
        $preacher = Preacher::factory()->create(['name' => 'Mary Helper']);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'title' => 'Hero of faith: C. S. Lewis',
            'extracted_audio_path' => 'sermons/audio/section-57.mp3',
            'start_time' => 120.0, 'end_time' => 480.0, 'duration' => 360.0,
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => ['reviewed' => [
                    'preacher_id' => $preacher->id, 'preacher_name' => $preacher->name,
                    'source' => PreacherSource::Manual->value, 'confidence' => null,
                ]],
            ],
        ]);
        $options = SermonCreationOptions::fromServiceSection($section, $log, date: '2026-11-22', service: SermonService::Morning);
        $talk = $this->service->createSermon($log, $options);
        $talk->forceFill(['filetype' => ' Lewis'])->save();
        $section->forceFill(['published_sermon_id' => $talk->id, 'publication_status' => 'published', 'published_at' => now(), 'extracted_at' => now(), 'extracted_video_path' => 'sermons/sections/57/video.mp4'])->save();

        $republished = $this->service->createSermon($log, SermonCreationOptions::fromServiceSection($section->refresh(), $log, date: '2026-11-22', service: SermonService::Morning))->refresh();

        $this->assertTrue($republished->is($talk));
        $this->assertSame('mp3', $republished->filetype);
    }

    /** G18: a sermon the run updates keeps the publication it already had. */
    #[Test]
    public function a_weekly_run_leaves_an_existing_published_sermon_published(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2026-11-22', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => null, 'video_file_path' => null, 'livestream_processing_id' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-11-22',
            'extracted_service' => SermonService::Morning,
            'audio_file_path' => 'sermons/audio/weekly.mp3',
        ]);

        $sermon = $this->service->createSermon($log, SermonCreationOptions::fromLivestream($log, []))->refresh();

        $this->assertSame($existing->id, $sermon->id);
        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state);
        $this->assertFalse(app(WeeklyPublicationGate::class)->awaits($sermon));
    }

    #[Test]
    public function it_extracts_date_from_processing_log_column(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'extracted_date' => '2024-03-15',
            'processing_metadata' => [
                'date_extraction_method' => 'video_metadata',
            ],
        ]);

        $date = $this->service->extractDate($log, '2024-01-01-sermon.mp3');

        $this->assertEquals('2024-03-15', $date);
    }

    #[Test]
    public function it_extracts_date_from_filename_when_no_metadata(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $date = $this->service->extractDate($log, '2024-03-15-morning-sermon.mp3');

        $this->assertEquals('2024-03-15', $date);
    }

    #[Test]
    public function it_extracts_date_from_filename_with_yyyy_mm_dd_format(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $date = $this->service->extractDate($log, '2024-12-25-christmas-sermon.mp3');

        $this->assertEquals('2024-12-25', $date);
    }

    #[Test]
    public function it_extracts_date_from_filename_with_dd_mm_yyyy_format(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $date = $this->service->extractDate($log, '25-12-2024-christmas-sermon.mp3');

        $this->assertEquals('2024-12-25', $date);
    }

    #[Test]
    public function it_extracts_date_from_filename_with_underscores(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $date = $this->service->extractDate($log, '2024_03_15_sermon.mp3');

        $this->assertEquals('2024-03-15', $date);
    }

    #[Test]
    public function it_falls_back_to_current_date_when_no_date_found(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $date = $this->service->extractDate($log, 'sermon-recording.mp3');

        $this->assertEquals(now()->format('Y-m-d'), $date);
    }

    #[Test]
    public function it_detects_evening_service_from_filename(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [], // No extracted service in metadata
        ]);

        $service = $this->service->extractServiceType($log, '2024-03-15-evening-sermon.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        $service = $this->service->extractServiceType($log, '2024-03-15-EVENING-sermon.mp3');
        $this->assertEquals(SermonService::Evening, $service);
    }

    #[Test]
    public function it_detects_morning_service_from_filename(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [], // No extracted service in metadata
        ]);

        $service = $this->service->extractServiceType($log, '2024-03-15-morning-sermon.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, '2024-03-15-MORNING-sermon.mp3');
        $this->assertEquals(SermonService::Morning, $service);
    }

    #[Test]
    public function it_detects_pm_service_from_filename(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $service = $this->service->extractServiceType($log, '2024-10-19-pm.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19_pm.mp3');
        $this->assertEquals(SermonService::Evening, $service);
    }

    #[Test]
    public function it_detects_am_service_from_filename(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        $service = $this->service->extractServiceType($log, '2024-10-19-am.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19_am.mp3');
        $this->assertEquals(SermonService::Morning, $service);
    }

    #[Test]
    public function it_detects_evening_service_from_time_in_filename(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        // Test various time formats that indicate evening (>= 14:00)
        $service = $this->service->extractServiceType($log, '2024-10-19-18:00.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19-1830.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19-14:30.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19_18-30.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        $service = $this->service->extractServiceType($log, 'sermon-14:00.mp3');
        $this->assertEquals(SermonService::Evening, $service);
    }

    #[Test]
    public function it_detects_morning_service_from_time_in_filename(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        // Test various time formats that indicate morning (< 14:00)
        $service = $this->service->extractServiceType($log, '2024-10-19-10:00.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19-1030.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19-09:30.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, '2024-10-19_08-30.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, 'sermon-06:00.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, 'sermon-12:00.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, 'sermon-13:59.mp3');
        $this->assertEquals(SermonService::Morning, $service);
    }

    #[Test]
    public function it_does_not_confuse_dates_with_times(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        // These should default to morning because the date is not a valid time
        $service = $this->service->extractServiceType($log, '2024-10-19.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        $service = $this->service->extractServiceType($log, '19-10-2024.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        // A June 30 date must not be read as a "6-30" evening time.
        $service = $this->service->extractServiceType($log, '2024-06-30-sermon.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        // A dash-separated time after a date is the real hour, not a date fragment.
        $service = $this->service->extractServiceType($log, '2024-10-19-14-30.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        // A zero-padded morning time stays morning under the 14:00 cutoff.
        $service = $this->service->extractServiceType($log, '2024-10-19-06:30.mp3');
        $this->assertEquals(SermonService::Morning, $service);
    }

    #[Test]
    public function it_prioritizes_explicit_markers_over_time(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
        ]);

        // Even with evening time, "am" marker should take priority
        $service = $this->service->extractServiceType($log, '2024-10-19-18:00-am.mp3');
        $this->assertEquals(SermonService::Morning, $service);

        // Even with morning time, "pm" marker should take priority
        $service = $this->service->extractServiceType($log, '2024-10-19-10:00-pm.mp3');
        $this->assertEquals(SermonService::Evening, $service);

        // "evening" keyword should take priority
        $service = $this->service->extractServiceType($log, '2024-10-19-10:00-evening.mp3');
        $this->assertEquals(SermonService::Evening, $service);
    }

    #[Test]
    public function it_defaults_to_morning_service_when_not_specified(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [], // No extracted service in metadata
        ]);

        $service = $this->service->extractServiceType($log, '2024-03-15-sermon.mp3');
        $this->assertEquals(SermonService::Morning, $service);
    }

    #[Test]
    public function it_uses_extracted_service_from_processing_log_column(): void
    {
        // Test that the column takes precedence over filename
        $log = MediaProcessingLog::factory()->create([
            'extracted_service' => SermonService::Evening,
            'processing_metadata' => [
                'service_extraction_method' => 'file_timestamp',
            ],
        ]);

        // Even though filename says "morning", the column should win
        $service = $this->service->extractServiceType($log, '2024-03-15-morning-sermon.mp3');
        $this->assertEquals(SermonService::Evening, $service);
    }

    #[Test]
    public function it_generates_title_from_ai_analysis(): void
    {
        $title = $this->service->generateTitle(
            TitleGenerationStrategy::AiWithFallback,
            [
                'ai_analysis' => ['title' => 'The Grace of God'],
                'filename' => '2024-03-15-sermon.mp3',
            ]
        );

        $this->assertEquals('The Grace of God', $title);
    }

    #[Test]
    public function it_falls_back_to_filename_when_no_ai_title(): void
    {
        $log = MediaProcessingLog::factory()->create();

        $title = $this->service->generateTitle(
            TitleGenerationStrategy::AiWithFallback,
            [
                'ai_analysis' => [],
                'filename' => '2024-03-15-faith-and-works.mp3',
                'processing_log' => $log,
            ]
        );

        $this->assertStringContainsString('Faith And Works', $title);
    }

    #[Test]
    public function it_generates_title_from_filename_only(): void
    {
        $log = MediaProcessingLog::factory()->create();

        $title = $this->service->generateTitle(
            TitleGenerationStrategy::FilenameOnly,
            [
                'filename' => '2024-03-15-the-power-of-prayer.mp3',
                'processing_log' => $log,
            ]
        );

        $this->assertStringContainsString('The Power Of Prayer', $title);
    }

    #[Test]
    #[TestWith(['sunday-28th-june.mp3', 'Sunday 28th June'])]
    #[TestWith(['psalm-100.mp3', 'Psalm 100'])]
    public function it_keeps_ordinal_suffixes_lowercase_in_a_filename_title(string $filename, string $expected): void
    {
        $log = MediaProcessingLog::factory()->create();

        $title = $this->service->generateTitle(
            TitleGenerationStrategy::FilenameOnly,
            [
                'filename' => $filename,
                'processing_log' => $log,
            ]
        );

        $this->assertSame($expected, $title);
    }

    #[Test]
    public function it_cleans_filename_when_generating_title(): void
    {
        $log = MediaProcessingLog::factory()->create();

        $title = $this->service->generateTitle(
            TitleGenerationStrategy::FilenameOnly,
            [
                'filename' => '2024-03-15-sermon-message-am-test-topic.mp3',
                'processing_log' => $log,
            ]
        );

        // Should remove 'sermon', 'message', 'am' and dates
        $this->assertStringContainsString('Test Topic', $title);
        $this->assertStringNotContainsString('2024-03-15', $title);
        $this->assertStringNotContainsString('sermon', strtolower($title));
        $this->assertStringNotContainsString('message', strtolower($title));
    }

    #[Test]
    public function it_generates_default_title_when_filename_is_too_short(): void
    {
        $log = MediaProcessingLog::factory()->create();

        $title = $this->service->generateTitle(
            TitleGenerationStrategy::FilenameOnly,
            [
                'filename' => '2024-03-15.mp3',
                'processing_log' => $log,
                'service' => SermonService::Morning,
            ]
        );

        $this->assertStringContainsString('Morning Sermon', $title);
    }

    #[Test]
    public function it_uses_custom_title_when_strategy_is_custom(): void
    {
        $title = $this->service->generateTitle(
            TitleGenerationStrategy::Custom,
            [
                'custom_title' => 'My Custom Sermon Title',
                'filename' => '2024-03-15-ignored.mp3',
            ]
        );

        $this->assertEquals('My Custom Sermon Title', $title);
    }

    #[Test]
    public function it_creates_sermon_from_audio_upload_options(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => 'audio',
            'source_file_path' => 'audio/test.mp3',
            'original_filename' => '2024-03-15-morning-sermon.mp3',
            'transcript_file_path' => 'transcripts/test.json',
            'processing_metadata' => [],
        ]);

        $aiAnalysis = [
            'title' => 'The Power of Prayer',
            'series' => 'Prayer Series',
            'reference' => 'Matthew 6:5-15',
            'points' => ['Point 1', 'Point 2'],
        ];

        $options = SermonCreationOptions::fromAudioUpload($log, $aiAnalysis);
        $sermon = $this->service->createSermon($log, $options);

        $this->assertInstanceOf(Sermon::class, $sermon);
        $this->assertEquals('The Power of Prayer', $sermon->title);
        $this->assertEquals('audio/test.mp3', $sermon->audio_file_path);
        $this->assertEquals('2024-03-15', $sermon->date->format('Y-m-d'));
        $this->assertEquals(SermonService::Morning, $sermon->service);
        $this->assertEquals('Prayer Series', $sermon->series);
        $this->assertEquals('Matthew 6:5-15', $sermon->reference);
        $this->assertEquals(SermonSourceType::AudioUpload, $sermon->source_type);
        $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermon->title_provenance);
        $this->assertNotNull($sermon->points);
    }

    #[Test]
    public function it_generates_a_unique_slug_when_creating_a_sermon(): void
    {
        Sermon::factory()->create(['slug' => 'shared-title']);
        Sermon::factory()->create(['slug' => 'shared-title-1']);

        $log = MediaProcessingLog::factory()->audio()->create([
            'extracted_date' => '2024-07-14',
            'extracted_service' => SermonService::Morning,
        ]);
        $options = new SermonCreationOptions(
            audioFilePath: 'audio/shared-title.mp3',
            originalFilename: 'shared-title.mp3',
            sourceType: SermonSourceType::AudioUpload,
            titleStrategy: TitleGenerationStrategy::Custom,
            customTitle: 'Shared Title',
            service: SermonService::Morning,
            date: '2024-07-14',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame('shared-title-2', $sermon->slug);
    }

    #[Test]
    public function it_creates_audio_upload_sermon_using_extracted_historic_identity(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => 'audio',
            'source_file_path' => 'sermons/audio/2003/08/legacy.mp3',
            'original_filename' => '001a.mp3',
            'extracted_date' => '2003-08-31',
            'extracted_service' => SermonService::Morning,
            'processing_metadata' => [
                'id3_metadata' => [
                    'title' => 'Preach the Word',
                    'preacher' => 'Bryan Martin',
                    'series' => "The Pastor's Role",
                    'reference' => '2 Timothy 3:14-4:5',
                ],
            ],
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: $log->source_file_path,
            originalFilename: $log->original_filename,
            sourceType: SermonSourceType::AudioUpload,
            service: $log->extracted_service,
            date: $log->extracted_date->toDateString(),
            id3Title: 'Preach the Word',
            id3Preacher: 'Bryan Martin',
            id3Series: "The Pastor's Role",
            id3Reference: '2 Timothy 3:14-4:5',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals('Preach the Word', $sermon->title);
        $this->assertEquals('2003-08-31', $sermon->date->format('Y-m-d'));
        $this->assertEquals(SermonService::Morning, $sermon->service);
        $this->assertEquals('Bryan Martin', $sermon->preacher);
        $this->assertEquals("The Pastor's Role", $sermon->series);
        $this->assertEquals('2 Timothy 3:14-4:5', $sermon->reference);
        $this->assertSame(SermonTitleProvenance::Curated, $sermon->title_provenance);
    }

    #[Test]
    public function it_creates_sermon_from_video_upload_options(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => 'video',
            'audio_file_path' => 'audio/test.mp3',
            'video_file_path' => 'video/test.mp4',
            'original_filename' => '2024-03-15-evening-sermon.mp4',
            'processing_metadata' => [],
        ]);

        $aiAnalysis = [
            'title' => 'Faith and Works',
        ];

        $options = SermonCreationOptions::fromVideoUpload($log, $aiAnalysis);
        $sermon = $this->service->createSermon($log, $options);

        $this->assertInstanceOf(Sermon::class, $sermon);
        $this->assertEquals('Faith and Works', $sermon->title);
        $this->assertEquals('audio/test.mp3', $sermon->audio_file_path);
        $this->assertEquals('video/test.mp4', $sermon->video_file_path);
        $this->assertEquals(SermonService::Evening, $sermon->service);
        $this->assertEquals(SermonSourceType::VideoUpload, $sermon->source_type);
        $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermon->title_provenance);
    }

    #[Test]
    public function it_creates_sermon_from_livestream_options(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_id' => 'test-processing-id',
            'processing_type' => 'livestream',
            'audio_file_path' => 'audio/livestream-segment.mp3',
            'original_filename' => '17-55.mkv',
            'extracted_date' => '2022-01-16',
            'extracted_service' => SermonService::Evening,
            'processing_metadata' => [],
        ]);

        $metadata = [
            'source_type' => 'livestream',
            'livestream_processing_id' => 'test-processing-id',
            'original_filename' => '17-55.mkv',
            'segment_start_time' => 120.5,
            'segment_end_time' => 3600.0,
        ];

        $options = SermonCreationOptions::fromLivestream($log, $metadata);
        $sermon = $this->service->createSermon($log, $options);

        $this->assertInstanceOf(Sermon::class, $sermon);
        $this->assertEquals('Evening Sermon - January 16, 2022', $sermon->title);
        $this->assertEquals('audio/livestream-segment.mp3', $sermon->audio_file_path);
        $this->assertEquals(SermonSourceType::Livestream, $sermon->source_type);
        $this->assertEquals('test-processing-id', $sermon->livestream_processing_id);
        $this->assertEquals('2022-01-16', $sermon->date->toDateString());
        $this->assertEquals(SermonService::Evening, $sermon->service);
        $this->assertSame(SermonTitleProvenance::Generated, $sermon->title_provenance);
        $sermon->refresh();
        // G18: unpublished until the chain's publish gate; not on a historic disk.
        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $this->assertTrue(app(WeeklyPublicationGate::class)->awaits($sermon));
        $this->assertNull($sermon->asset_disk);
        $this->assertNull($sermon->historic_import_operation_id);

        /**
         * Every historic-video pilot sermon was created with a null duration
         * while the span it was cut from sat on the same record. The livestream
         * factory passes boundaries and no duration, so the span supplies it.
         */
        $this->assertEquals(3479.5, $sermon->duration);
    }

    #[Test]
    public function a_created_sermon_records_the_mp3s_own_duration_beside_the_videos(): void
    {
        $sermon = app(SermonCreationService::class)->createSermon(
            MediaProcessingLog::factory()->livestream()->create(),
            new SermonCreationOptions(
                audioFilePath: 'audio/test.mp3',
                originalFilename: '2024-03-10-morning.mp4',
                sourceType: SermonSourceType::Livestream,
                titleStrategy: TitleGenerationStrategy::FilenameOnly,
                service: SermonService::Morning,
                date: '2024-03-10',
                duration: 1800.0,
                audioDuration: 1771.5,
            ),
        );

        $this->assertSame(1800.0, (float) $sermon->fresh()->duration);
        $this->assertSame(1771.5, (float) $sermon->fresh()->audio_duration);
    }

    #[Test]
    public function it_prefers_an_explicit_duration_over_the_extracted_span(): void
    {
        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: 'sermon.mp3',
            sourceType: SermonSourceType::Livestream,
            segmentStartTime: 120.5,
            segmentEndTime: 3600.0,
            duration: 900.0,
        );

        $this->assertEquals(900.0, $options->resolvedDuration());
    }

    #[Test]
    public function it_reports_no_duration_when_the_span_is_unusable(): void
    {
        $withoutSpan = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: 'sermon.mp3',
            sourceType: SermonSourceType::Livestream,
        );
        $inverted = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: 'sermon.mp3',
            sourceType: SermonSourceType::Livestream,
            segmentStartTime: 3600.0,
            segmentEndTime: 120.5,
        );

        $this->assertNull($withoutSpan->resolvedDuration());
        $this->assertNull($inverted->resolvedDuration());
    }

    #[Test]
    public function it_uses_id3_preacher_when_provided(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2024-03-15-sermon.mp3',
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2024-03-15-sermon.mp3',
            sourceType: SermonSourceType::AudioUpload,
            id3Preacher: 'John Smith',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals('John Smith', $sermon->preacher);
        $this->assertEquals(PreacherSource::Id3, $sermon->preacher_source);
        $this->assertFalse($sermon->needs_preacher_review);
        $this->assertNotNull($sermon->preacher_id);
    }

    #[Test]
    public function it_defaults_to_visiting_speaker_when_preacher_not_provided(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2024-03-15-sermon.mp3',
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2024-03-15-sermon.mp3',
            sourceType: SermonSourceType::AudioUpload,
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals('Visiting Speaker', $sermon->preacher);
        $this->assertEquals(PreacherSource::Default, $sermon->preacher_source);
        $this->assertTrue($sermon->needs_preacher_review);
        $this->assertNotNull($sermon->preacher_id);
    }

    #[Test]
    public function it_defaults_to_visiting_speaker_when_id3_preacher_is_blank(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2024-03-15-sermon.mp3',
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2024-03-15-sermon.mp3',
            sourceType: SermonSourceType::AudioUpload,
            id3Preacher: '   ',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals('Visiting Speaker', $sermon->preacher);
        $this->assertEquals(PreacherSource::Default, $sermon->preacher_source);
        $this->assertTrue($sermon->needs_preacher_review);
        $this->assertNotNull($sermon->preacher_id);
    }

    #[Test]
    public function it_uses_an_explicit_preacher_override_when_provided(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2024-03-15-sermon.mp3',
        ]);

        $preacher = Preacher::factory()->create(['name' => 'Mary Helper']);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2024-03-15-sermon.mp3',
            sourceType: SermonSourceType::Livestream,
            preacher: $preacher->name,
            preacherId: $preacher->id,
            preacherSource: PreacherSource::Manual,
            needsPreacherReview: false,
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals($preacher->id, $sermon->preacher_id);
        $this->assertEquals($preacher->name, $sermon->preacher);
        $this->assertEquals(PreacherSource::Manual, $sermon->preacher_source);
        $this->assertFalse($sermon->needs_preacher_review);
    }

    #[Test]
    public function it_uses_date_override_when_provided(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2024-03-15-sermon.mp3',
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2024-03-15-sermon.mp3',
            sourceType: SermonSourceType::AudioUpload,
            date: '2024-12-25',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals('2024-12-25', $sermon->date->format('Y-m-d'));
    }

    #[Test]
    public function it_uses_service_override_when_provided(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2024-03-15-morning-sermon.mp3',
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2024-03-15-morning-sermon.mp3',
            sourceType: SermonSourceType::AudioUpload,
            service: SermonService::Evening,
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertEquals(SermonService::Evening, $sermon->service);
    }

    #[Test]
    public function it_passes_ai_title_through_without_truncating(): void
    {
        $title = $this->service->generateTitle(
            TitleGenerationStrategy::AiWithFallback,
            [
                'ai_analysis' => ['title' => 'A perfectly valid sermon title from AI'],
                'filename' => '2024-03-15-sermon.mp3',
            ]
        );

        $this->assertEquals('A perfectly valid sermon title from AI', $title);
    }

    #[Test]
    public function upsert_enriches_audio_only_sermon_with_incoming_livestream(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2023-05-21',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon,
            'audio_file_path' => 'audio/legacy.mp3',
            'video_file_path' => null,
            'livestream_processing_id' => null,
            'transcript_file_path' => null,
            'series' => null,
            'reference' => null,
            'source_type' => SermonSourceType::AudioUpload,
            'preacher' => 'Visiting Speaker',
            'preacher_source' => PreacherSource::Default,
            'needs_preacher_review' => true,
        ]);
        $originalSlug = $existing->slug;
        $originalTitle = $existing->title;

        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2023-05-21',
            'extracted_service' => SermonService::Morning,
            'processing_metadata' => [],
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'sermons/audio/livestream.mp3',
            originalFilename: 'livestream.mkv',
            sourceType: SermonSourceType::Livestream,
            videoFilePath: 'sermons/video/livestream.mp4',
            transcriptFilePath: 'transcripts/livestream.json',
            aiAnalysis: ['series' => 'Romans', 'reference' => 'Romans 8:28', 'points' => ['P1', 'P2']],
            livestreamProcessingId: $log->processing_id,
            segmentStartTime: 100.0,
            segmentEndTime: 2700.0,
            service: SermonService::Morning,
            date: '2023-05-21',
            id3Preacher: 'Pastor Verified',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame($existing->id, $sermon->id);
        $this->assertSame($originalSlug, $sermon->slug);
        $this->assertSame($originalTitle, $sermon->title);
        // The re-cut's MP3 and length replace the old ones (audio-only plan §4.2): an
        // enrichment that kept the old MP3 published left the old cut live beside the new video.
        $this->assertSame('sermons/audio/livestream.mp3', $sermon->audio_file_path);
        $this->assertSame(2600.0, (float) $sermon->duration);
        $this->assertSame('sermons/video/livestream.mp4', $sermon->video_file_path);
        $this->assertSame($log->processing_id, $sermon->livestream_processing_id);
        $this->assertSame('Romans', $sermon->series);
        $this->assertSame('Romans 8:28', $sermon->reference);
        $this->assertSame(SermonSourceType::Livestream, $sermon->source_type);
        $this->assertSame('Pastor Verified', $sermon->preacher);
        $this->assertSame(PreacherSource::Id3, $sermon->preacher_source);
        $this->assertSame(1, Sermon::query()->where('date', '2023-05-21')->where('service', SermonService::Morning->value)->where('content_type', TalkType::Sermon->value)->count());
    }

    #[Test]
    public function a_whole_service_cut_as_audio_enriches_a_plain_audio_sermon_and_replaces_its_mp3(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2005-06-12', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'sermons/audio/2005/06/old.mp3', 'video_file_path' => null, 'livestream_processing_id' => null,
            'source_type' => SermonSourceType::AudioUpload, 'duration' => 2810.0, 'series' => 'Ephesians',
            'preacher' => 'Pastor Tagged', 'preacher_source' => PreacherSource::Id3, 'needs_preacher_review' => false,
        ]);
        $log = MediaProcessingLog::factory()->audio()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'extracted_date' => '2005-06-12', 'extracted_service' => SermonService::Evening, 'processing_metadata' => [],
        ]);

        $sermon = $this->service->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'sermons/audio/2005/06/recut.mp3', originalFilename: 'service.mp3',
            sourceType: SermonCreationOptions::serviceSourceType($log),
            livestreamProcessingId: $log->processing_id, segmentStartTime: 412.0, segmentEndTime: 2902.5,
            service: SermonService::Evening, date: '2005-06-12',
        ));

        $this->assertSame($existing->id, $sermon->id);
        $this->assertSame($existing->slug, $sermon->slug);
        $this->assertSame(SermonSourceType::AudioService, $sermon->source_type);
        $this->assertSame('sermons/audio/2005/06/recut.mp3', $sermon->audio_file_path);
        $this->assertNull($sermon->video_file_path);
        $this->assertSame(2490.5, (float) $sermon->duration);
        $this->assertSame('Ephesians', $sermon->series);
        $this->assertSame('Pastor Tagged', $sermon->preacher);
        $this->assertSame(PreacherSource::Id3, $sermon->preacher_source);
    }

    #[Test]
    public function a_second_audio_service_cut_keeps_the_points_and_the_named_preacher_it_already_has(): void
    {
        $log = MediaProcessingLog::factory()->audio()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'extracted_date' => '2005-06-12', 'extracted_service' => SermonService::Evening, 'processing_metadata' => [],
        ]);
        $earlierRun = MediaProcessingLog::factory()->audio()->create(['processing_intent' => ProcessingIntent::WholeService]);
        $existing = Sermon::factory()->create([
            'date' => '2005-06-12', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'sermons/audio/2005/06/first-recut.mp3', 'video_file_path' => null,
            'livestream_processing_id' => $earlierRun->processing_id, 'source_type' => SermonSourceType::AudioService,
            'points' => ['Kept point'], 'preacher' => 'Pastor Tagged', 'preacher_source' => PreacherSource::Id3,
        ]);

        $sermon = $this->service->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'sermons/audio/2005/06/second-recut.mp3', originalFilename: 'service.mp3',
            sourceType: SermonSourceType::AudioService, aiAnalysis: ['points' => ['New point']],
            livestreamProcessingId: $log->processing_id, service: SermonService::Evening, date: '2005-06-12',
            segmentStartTime: 612.5, segmentEndTime: 2410.0,
        ));

        $this->assertSame($existing->id, $sermon->id);
        $this->assertSame('sermons/audio/2005/06/second-recut.mp3', $sermon->audio_file_path);
        $this->assertSame(['Kept point'], $sermon->points);
        $this->assertSame('Pastor Tagged', $sermon->preacher);
        $this->assertSame(PreacherSource::Id3, $sermon->preacher_source);
        $this->assertSame($log->processing_id, $sermon->livestream_processing_id, 'The sermon now names the run it was re-cut from.');
        $this->assertEqualsWithDelta(612.5, (float) $sermon->segment_start_time, 0.001);
        $this->assertEqualsWithDelta(2410.0, (float) $sermon->segment_end_time, 0.001);
    }

    #[Test]
    public function a_sermon_that_lost_its_ending_to_the_recording_is_marked_partial(): void
    {
        $sermon = $this->service->createSermon($this->runWithTail('lost_ending', true, '2009-03-01'), $this->tailOptions('2009-03-01'));

        $this->assertTrue($sermon->fresh()->partial_recording);
        $this->assertSame('pipeline', $sermon->fresh()->recording_metadata['partial_recording_source']);
        $this->assertSame('lost_ending', $sermon->fresh()->recording_metadata['decision']);
    }

    #[Test]
    public function a_hand_set_partial_flag_survives_a_recut_that_finds_the_ending_complete(): void
    {
        Sermon::factory()->create([
            'date' => '2009-03-08', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'partial_recording' => true, 'recording_metadata' => null, 'audio_file_path' => 'sermons/a.mp3', 'video_file_path' => null,
        ]);

        $sermon = $this->service->createSermon($this->runWithTail('complete_padded', false, '2009-03-08'), $this->tailOptions('2009-03-08'));

        $this->assertTrue($sermon->fresh()->partial_recording);
        $this->assertSame('complete_padded', $sermon->fresh()->recording_metadata['decision']);
    }

    /**
     * Review finding 11: the operator clears a pipeline-set partial flag; a retry of the same run's
     * assessment used to set it again, since the save did not say who cleared it.
     */
    #[Test]
    public function an_operators_clear_of_a_pipeline_partial_flag_survives_a_retry(): void
    {
        $run = $this->runWithTail('lost_ending', true, '2009-03-22');
        $sermon = $this->service->createSermon($run, $this->tailOptions('2009-03-22'));
        $this->assertTrue($sermon->fresh()->partial_recording);

        $this->actingAs(User::factory()->create());
        $this->clearPartialFlagInTheEditor($sermon->fresh());
        $this->assertSame('manual', $sermon->fresh()->recording_metadata['partial_recording_source']);

        $retried = $this->service->createSermon($run->fresh(), $this->tailOptions('2009-03-22'));

        $this->assertSame($sermon->id, $retried->id);
        $this->assertFalse($retried->fresh()->partial_recording, 'The manual clear survives the retried assessment.');
        $this->assertSame('manual', $retried->fresh()->recording_metadata['partial_recording_source']);
        $this->assertSame('lost_ending', $retried->fresh()->recording_metadata['decision'], 'The assessment is still recorded beside it.');
    }

    #[Test]
    public function an_ambiguous_ending_changes_no_flag(): void
    {
        $sermon = $this->service->createSermon($this->runWithTail('ambiguous_ending', null, '2009-03-15'), $this->tailOptions('2009-03-15'));

        $this->assertFalse($sermon->fresh()->partial_recording);
        $this->assertSame('ambiguous_ending', $sermon->fresh()->recording_metadata['decision']);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith(['complete_padded'])]
    #[TestWith(['ambiguous_ending'])]
    public function a_sermon_with_a_dead_feed_inside_it_is_marked_partial_whatever_its_ending(?string $decision): void
    {
        $run = $decision === null
            ? MediaProcessingLog::factory()->audio()->create(['processing_intent' => ProcessingIntent::WholeService, 'processing_metadata' => []])
            : $this->runWithTail($decision, $decision === 'complete_padded' ? false : null, '2009-04-05');
        $this->sectionWithDropout($run, ServiceSectionType::Sermon);

        $sermon = $this->service->createSermon($run, $this->tailOptions('2009-04-05'));

        $this->assertTrue($sermon->fresh()->partial_recording);
        $this->assertSame('pipeline', $sermon->fresh()->recording_metadata['partial_recording_source']);
        $this->assertTrue($sermon->fresh()->recording_metadata['dead_feed_inside']);
    }

    #[Test]
    public function a_talk_with_a_dead_feed_inside_it_is_marked_partial(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = $this->sectionWithDropout($log, ServiceSectionType::ShortTalk);

        $talk = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'sermons/audio/talk.mp3'));

        $this->assertTrue($talk->fresh()->partial_recording);
        $this->assertSame('pipeline', $talk->fresh()->recording_metadata['partial_recording_source']);
    }

    #[Test]
    public function a_dead_feed_inside_a_talk_does_not_mark_the_runs_sermon(): void
    {
        $run = $this->runWithTail('complete_padded', false, '2009-04-12');
        $this->sectionWithDropout($run, ServiceSectionType::ShortTalk);

        $sermon = $this->service->createSermon($run, $this->tailOptions('2009-04-12'));

        $this->assertFalse($sermon->fresh()->partial_recording);
    }

    #[Test]
    public function an_operators_clear_of_a_dead_feed_partial_flag_survives_a_retry(): void
    {
        $run = $this->runWithTail('complete_padded', false, '2009-04-19');
        $this->sectionWithDropout($run, ServiceSectionType::Sermon);
        $sermon = $this->service->createSermon($run, $this->tailOptions('2009-04-19'));

        $this->actingAs(User::factory()->create());
        $this->clearPartialFlagInTheEditor($sermon->fresh());
        $retried = $this->service->createSermon($run->fresh(), $this->tailOptions('2009-04-19'));

        $this->assertFalse($retried->fresh()->partial_recording);
        $this->assertSame('manual', $retried->fresh()->recording_metadata['partial_recording_source']);
    }

    #[Test]
    public function a_pipeline_flag_is_cleared_once_the_dead_feed_is_no_longer_found(): void
    {
        $run = MediaProcessingLog::factory()->audio()->create(['processing_intent' => ProcessingIntent::WholeService, 'processing_metadata' => []]);
        $section = $this->sectionWithDropout($run, ServiceSectionType::Sermon);
        $this->service->createSermon($run, $this->tailOptions('2009-04-26'));
        $section->delete();

        $retried = $this->service->createSermon($run->fresh(), $this->tailOptions('2009-04-26'));

        $this->assertFalse($retried->fresh()->partial_recording);
    }

    private function sectionWithDropout(MediaProcessingLog $run, ServiceSectionType $type): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => $type,
            'metadata' => ['review_flags' => ['structure_talk_audio_dropout']],
        ]);
    }

    private function runWithTail(string $decision, ?bool $partial, string $date): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->audio()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'extracted_date' => $date, 'extracted_service' => SermonService::Morning,
            'processing_metadata' => ['recording_tail' => [
                'decision' => $decision, 'partial_recording' => $partial, 'last_words' => 'words',
                'tail' => ['padded' => true, 'padded_seconds' => 300.0],
            ]],
        ]);
    }

    private function tailOptions(string $date): SermonCreationOptions
    {
        return new SermonCreationOptions(
            audioFilePath: "sermons/audio/{$date}.mp3", originalFilename: 'service.mp3',
            sourceType: SermonSourceType::AudioService, service: SermonService::Morning, date: $date,
        );
    }

    #[Test]
    public function an_audio_service_cut_does_not_displace_a_sermon_with_video(): void
    {
        $videoLog = MediaProcessingLog::factory()->livestream()->create();
        Sermon::factory()->create([
            'date' => '2024-05-12', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'audio/from-livestream.mp3', 'video_file_path' => 'video/from-livestream.mp4',
            'livestream_processing_id' => $videoLog->processing_id, 'source_type' => SermonSourceType::Livestream,
        ]);
        $log = MediaProcessingLog::factory()->audio()->create([
            'processing_intent' => ProcessingIntent::WholeService, 'processing_metadata' => [],
        ]);

        $this->expectException(SermonRichnessDowngradeException::class);

        $this->service->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'audio/service.mp3', originalFilename: 'service.mp3',
            sourceType: SermonSourceType::AudioService, livestreamProcessingId: $log->processing_id,
            service: SermonService::Morning, date: '2024-05-12',
        ));
    }

    #[Test]
    public function upsert_preserves_manual_fields_when_enriching(): void
    {
        Sermon::factory()->create([
            'date' => '2023-05-21',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon,
            'audio_file_path' => 'audio/legacy.mp3',
            'video_file_path' => null,
            'livestream_processing_id' => null,
            'series' => 'Manually Set Series',
            'reference' => 'Manually Set Reference',
            'source_type' => SermonSourceType::AudioUpload,
            'preacher' => 'Manually Set Preacher',
            'preacher_source' => PreacherSource::Manual,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2023-05-21',
            'extracted_service' => SermonService::Morning,
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'sermons/audio/livestream.mp3',
            originalFilename: 'livestream.mkv',
            sourceType: SermonSourceType::Livestream,
            videoFilePath: 'sermons/video/livestream.mp4',
            aiAnalysis: ['series' => 'AI Series', 'reference' => 'AI Reference'],
            livestreamProcessingId: $log->processing_id,
            service: SermonService::Morning,
            date: '2023-05-21',
            id3Preacher: 'AI Preacher',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame('Manually Set Series', $sermon->series);
        $this->assertSame('Manually Set Reference', $sermon->reference);
        $this->assertSame('Manually Set Preacher', $sermon->preacher);
        $this->assertSame(PreacherSource::Manual, $sermon->preacher_source);
        $this->assertSame('sermons/video/livestream.mp4', $sermon->video_file_path);
        $this->assertSame($log->processing_id, $sermon->livestream_processing_id);
    }

    #[Test]
    public function upsert_replaces_audio_only_sermon_when_incoming_is_also_audio(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2024-01-01',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon,
            'audio_file_path' => 'audio/old.mp3',
            'video_file_path' => null,
            'livestream_processing_id' => null,
            'source_type' => SermonSourceType::AudioUpload,
        ]);

        $log = MediaProcessingLog::factory()->audio()->create([
            'extracted_date' => '2024-01-01',
            'extracted_service' => SermonService::Morning,
            'processing_metadata' => [],
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/new.mp3',
            originalFilename: 'replacement.mp3',
            sourceType: SermonSourceType::AudioUpload,
            service: SermonService::Morning,
            date: '2024-01-01',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame($existing->id, $sermon->id);
        $this->assertSame('audio/new.mp3', $sermon->audio_file_path);
        $this->assertSame(1, Sermon::query()->where('date', '2024-01-01')->where('service', SermonService::Morning->value)->where('content_type', TalkType::Sermon->value)->count());
    }

    #[Test]
    public function upsert_rejects_audio_incoming_when_existing_is_livestream(): void
    {
        $existingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => SermonService::Morning,
        ]);

        Sermon::factory()->create([
            'date' => '2024-05-12',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon,
            'audio_file_path' => 'audio/from-livestream.mp3',
            'video_file_path' => 'video/from-livestream.mp4',
            'livestream_processing_id' => $existingLog->processing_id,
            'source_type' => SermonSourceType::Livestream,
        ]);

        $log = MediaProcessingLog::factory()->audio()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => SermonService::Morning,
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/downgrade.mp3',
            originalFilename: 'downgrade.mp3',
            sourceType: SermonSourceType::AudioUpload,
            service: SermonService::Morning,
            date: '2024-05-12',
        );

        $this->expectException(SermonRichnessDowngradeException::class);
        $this->service->createSermon($log, $options);
    }

    #[Test]
    public function upsert_rejects_video_incoming_when_existing_is_livestream(): void
    {
        $existingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => SermonService::Evening,
        ]);

        Sermon::factory()->create([
            'date' => '2024-05-12',
            'service' => SermonService::Evening,
            'content_type' => TalkType::Sermon,
            'video_file_path' => 'video/from-livestream.mp4',
            'livestream_processing_id' => $existingLog->processing_id,
            'source_type' => SermonSourceType::Livestream,
        ]);

        $log = MediaProcessingLog::factory()->video()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => SermonService::Evening,
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/video-upload.mp3',
            originalFilename: 'downgrade.mp4',
            sourceType: SermonSourceType::VideoUpload,
            videoFilePath: 'video/downgrade.mp4',
            service: SermonService::Evening,
            date: '2024-05-12',
        );

        $this->expectException(SermonRichnessDowngradeException::class);
        $this->service->createSermon($log, $options);
    }

    #[Test]
    public function upsert_force_overwrite_bypasses_reject_path(): void
    {
        $existingLog = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => SermonService::Morning,
        ]);

        $existing = Sermon::factory()->create([
            'date' => '2024-05-12',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Sermon,
            'audio_file_path' => 'audio/old.mp3',
            'video_file_path' => 'video/from-livestream.mp4',
            'livestream_processing_id' => $existingLog->processing_id,
            'source_type' => SermonSourceType::Livestream,
        ]);

        $log = MediaProcessingLog::factory()->audio()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => SermonService::Morning,
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/forced.mp3',
            originalFilename: 'forced.mp3',
            sourceType: SermonSourceType::AudioUpload,
            service: SermonService::Morning,
            date: '2024-05-12',
            forceOverwrite: true,
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame($existing->id, $sermon->id);
        $this->assertSame('audio/forced.mp3', $sermon->audio_file_path);
    }

    #[Test]
    public function upsert_isolates_childrens_talk_from_main_sermon_at_same_date_and_service(): void
    {
        Sermon::factory()->create([
            'date' => '2024-06-02',
            'service' => SermonService::Morning,
            'content_type' => TalkType::ChildrensTalk,
            'audio_file_path' => 'audio/childrens-talk.mp3',
            'source_type' => SermonSourceType::Livestream,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);

        $options = new SermonCreationOptions(
            audioFilePath: 'audio/main-sermon.mp3',
            originalFilename: 'main-sermon.mkv',
            sourceType: SermonSourceType::Livestream,
            videoFilePath: 'video/main-sermon.mp4',
            livestreamProcessingId: $log->processing_id,
            service: SermonService::Morning,
            date: '2024-06-02',
        );

        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame(TalkType::Sermon, $sermon->content_type);
        $this->assertSame(2, Sermon::query()->where('date', '2024-06-02')->where('service', SermonService::Morning->value)->count());
        $this->assertSame(
            1,
            Sermon::query()
                ->where('date', '2024-06-02')
                ->where('service', SermonService::Morning->value)
                ->where('content_type', TalkType::ChildrensTalk->value)
                ->count()
        );
    }

    #[Test]
    public function two_testimonies_published_from_one_service_are_two_talks(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);
        $firstSection = ServiceSection::factory()->create();
        $secondSection = ServiceSection::factory()->create();

        $first = $this->service->createSermon($log, $this->optionsForTestimony($log, $firstSection, 'audio/first.mp3'));
        $this->markPublished($firstSection, $first);

        $second = $this->service->createSermon($log, $this->optionsForTestimony($log, $secondSection, 'audio/second.mp3'));

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('audio/first.mp3', $first->fresh()->audio_file_path);
        $this->assertSame('audio/second.mp3', $second->audio_file_path);
        $this->assertSame(2, Sermon::query()->where('content_type', TalkType::Testimony->value)->count());
    }

    #[Test]
    public function republishing_a_section_updates_the_talk_it_published(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);
        $otherSection = ServiceSection::factory()->create();
        $section = ServiceSection::factory()->create();

        $other = $this->service->createSermon($log, $this->optionsForTestimony($log, $otherSection, 'audio/other.mp3'));
        $this->markPublished($otherSection, $other);
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3'));
        $this->markPublished($section, $published);

        $republished = $this->service->createSermon($log, $this->optionsForTestimony($log, $section->fresh(), 'audio/second.mp3'));

        $this->assertSame($published->id, $republished->id);
        $this->assertSame('audio/other.mp3', $other->fresh()->audio_file_path);
        $this->assertSame(2, Sermon::query()->where('content_type', TalkType::Testimony->value)->count());
    }

    #[Test]
    public function a_section_adopts_an_unclaimed_talk_at_the_same_date_service_and_type(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2024-06-02',
            'service' => SermonService::Morning,
            'content_type' => TalkType::Testimony,
            'source_type' => SermonSourceType::Livestream,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);

        $sermon = $this->service->createSermon($log, $this->optionsForTestimony($log, ServiceSection::factory()->create(), 'audio/resynced.mp3'));

        $this->assertSame($existing->id, $sermon->id);
    }

    #[Test]
    public function republishing_a_section_under_a_new_talk_type_retypes_its_talk(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);
        $section = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3'));
        $this->markPublished($section, $published);

        $republished = $this->service->createSermon(
            $log,
            $this->optionsForTestimony($log, $section->fresh(), 'audio/second.mp3', TalkType::PartnerUpdate),
        );

        $this->assertSame($published->id, $republished->id);
        $this->assertSame(TalkType::PartnerUpdate, $published->fresh()->content_type);
        $this->assertSame(1, Sermon::query()->count());
    }

    /**
     * A classification refresh supersedes the section and clears its link, but
     * records which talk it had published; that, not the (possibly changed) type,
     * identifies the talk to update.
     */
    #[Test]
    public function a_superseded_section_republishes_onto_the_talk_it_had_published_even_under_a_new_type(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);
        $section = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3'));
        $section->update([
            'published_sermon_id' => null,
            'metadata' => ['superseded' => ['previous_published_sermon_id' => $published->id]],
        ]);

        $republished = $this->service->createSermon(
            $log,
            $this->optionsForTestimony($log, $section->fresh(), 'audio/second.mp3', TalkType::ChildrensTalk),
        );

        $this->assertSame($published->id, $republished->id);
        $this->assertSame(TalkType::ChildrensTalk, $published->fresh()->content_type);
        $this->assertSame(1, Sermon::query()->count());
    }

    #[Test]
    public function a_superseded_section_does_not_take_back_a_talk_another_section_now_publishes(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-06-02',
            'extracted_service' => SermonService::Morning,
        ]);
        $section = ServiceSection::factory()->create();
        $claimant = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $claimant, 'audio/first.mp3'));
        $this->markPublished($claimant, $published);
        $section->update(['metadata' => ['superseded' => ['previous_published_sermon_id' => $published->id]]]);

        $sermon = $this->service->createSermon($log, $this->optionsForTestimony($log, $section->fresh(), 'audio/second.mp3'));

        $this->assertNotSame($published->id, $sermon->id);
        $this->assertSame('audio/first.mp3', $published->fresh()->audio_file_path);
    }

    #[Test]
    public function a_reviewed_series_reaches_a_new_talk(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2024-06-02', 'extracted_service' => SermonService::Morning]);
        $section = ServiceSection::factory()->create();

        $talk = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/new.mp3', TalkType::ChildrensTalk, 'Names of God'));

        $this->assertSame('Names of God', $talk->series);
        $this->assertSame('Names of God', $section->fresh()->metadata?->toArray()['talk_type']['series_publication']['value']);
    }

    #[Test]
    public function a_reviewed_series_reaches_an_existing_talk_without_a_recut(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2024-06-02', 'extracted_service' => SermonService::Morning]);
        $section = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3', TalkType::ChildrensTalk));
        $this->assertNull($published->series);
        $this->markPublished($section, $published);

        $again = $this->service->createSermon($log, $this->optionsForTestimony($log, $section->fresh(), 'audio/first.mp3', TalkType::ChildrensTalk, 'Names of God'));

        $this->assertSame($published->id, $again->id);
        $this->assertSame('Names of God', $again->series);
        $this->assertSame('audio/first.mp3', $again->audio_file_path);
    }

    #[Test]
    public function a_reviewed_series_reaches_an_existing_talk_on_the_enrich_path_too(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2024-06-02', 'service' => SermonService::Morning, 'content_type' => TalkType::ChildrensTalk,
            'audio_file_path' => 'audio/old.mp3', 'video_file_path' => null, 'livestream_processing_id' => null,
            'source_type' => SermonSourceType::AudioUpload, 'series' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2024-06-02', 'extracted_service' => SermonService::Morning]);

        $talk = $this->service->createSermon($log, $this->optionsForTestimony($log, ServiceSection::factory()->create(), 'audio/new.mp3', TalkType::ChildrensTalk, 'Names of God'));

        $this->assertSame($existing->id, $talk->id);
        $this->assertSame('Names of God', $talk->series);
    }

    #[Test]
    public function a_curated_series_that_conflicts_with_the_reviewed_one_is_preserved_and_surfaced(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2024-06-02', 'extracted_service' => SermonService::Morning]);
        $section = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3', TalkType::ChildrensTalk));
        $published->update(['series' => 'Hand-curated series']);
        $this->markPublished($section, $published);
        Log::spy();

        $again = $this->service->createSermon($log, $this->optionsForTestimony($log, $section->fresh(), 'audio/first.mp3', TalkType::ChildrensTalk, 'Names of God'));

        $this->assertSame('Hand-curated series', $again->series);
        $conflict = $section->fresh()->metadata?->toArray()['talk_type']['series_publication'];
        $this->assertSame('conflict', $conflict['status']);
        $this->assertSame('Hand-curated series', $conflict['existing']);
        $this->assertSame('Names of God', $conflict['reviewed']);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'series'))->once();
    }

    #[Test]
    public function a_changed_reviewed_series_replaces_the_one_the_section_itself_published(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2024-06-02', 'extracted_service' => SermonService::Morning]);
        $section = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3', TalkType::ChildrensTalk, 'Names of God'));
        $this->markPublished($section, $published);

        $again = $this->service->createSermon($log, $this->optionsForTestimony($log, $section->fresh(), 'audio/first.mp3', TalkType::ChildrensTalk, 'Animals in the Bible'));

        $this->assertSame('Animals in the Bible', $again->series);
    }

    #[Test]
    public function no_reviewed_series_leaves_the_talks_series_alone(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2024-06-02', 'extracted_service' => SermonService::Morning]);
        $section = ServiceSection::factory()->create();
        $published = $this->service->createSermon($log, $this->optionsForTestimony($log, $section, 'audio/first.mp3', TalkType::ChildrensTalk));
        $published->update(['series' => 'Hand-curated series']);
        $this->markPublished($section, $published);

        $again = $this->service->createSermon($log, $this->optionsForTestimony($log, $section->fresh(), 'audio/second.mp3', TalkType::ChildrensTalk));

        $this->assertSame('Hand-curated series', $again->series);
        $this->assertArrayNotHasKey('series_publication', $section->fresh()->metadata?->toArray()['talk_type'] ?? []);
    }

    private function markPublished(ServiceSection $section, Sermon $sermon): void
    {
        $section->update([
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_sermon_id' => $sermon->id,
            'published_at' => now(),
            'extracted_video_path' => 'sermons/sections/'.$section->id.'/video.mp4',
            'extracted_audio_path' => $sermon->audio_file_path,
            'extracted_at' => now(),
        ]);
    }

    private function optionsForTestimony(
        MediaProcessingLog $log,
        ServiceSection $section,
        string $audioPath,
        TalkType $type = TalkType::Testimony,
        ?string $reviewedSeries = null,
    ): SermonCreationOptions {
        return new SermonCreationOptions(
            audioFilePath: $audioPath,
            originalFilename: 'testimony.mkv',
            sourceType: SermonSourceType::Livestream,
            livestreamProcessingId: $log->processing_id,
            contentType: $type,
            titleStrategy: TitleGenerationStrategy::FilenameOnly,
            service: SermonService::Morning,
            date: '2024-06-02',
            customTitle: 'Testimony',
            publishingSection: $section,
            reviewedSeries: $reviewedSeries,
        );
    }

    /**
     * F44: without the curated facts the filename strategy leaves this sermon
     * titled only "Morning", which is the loss the readiness plan describes.
     */
    #[Test]
    public function curated_historic_facts_outrank_the_filename_title(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'audio_file_path' => 'sermons/audio/2019-10-06.mp3',
            'original_filename' => '2019-10-06 Morning.mkv',
            'extracted_date' => '2019-10-06',
            'extracted_service' => SermonService::Morning,
            'processing_metadata' => [
                'historic_import' => [
                    'tag' => 'livestream',
                    'editorial_facts' => [
                        'occasion' => 'Harvest Thanksgiving',
                        'title' => 'The God Who Provides',
                        'speaker' => 'Alan Brown',
                        'scripture_reference' => 'Ruth 2:1-23',
                        'series' => 'Ruth',
                    ],
                ],
            ],
        ]);

        $options = SermonCreationOptions::fromLivestream($log, []);
        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame('The God Who Provides', $sermon->title);
        $this->assertSame('Ruth', $sermon->series);
        $this->assertSame('Ruth 2:1-23', $sermon->reference);
        $this->assertSame('Alan Brown', $sermon->preacher);
        $this->assertSame(PreacherSource::Manual, $sermon->preacher_source);
        $this->assertFalse($sermon->needs_preacher_review);
        $this->assertSame(SermonTitleProvenance::Curated, $sermon->title_provenance);
    }

    #[Test]
    public function curated_facts_outrank_id3_and_ai_analysis(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => 'audio',
            'source_file_path' => 'sermons/audio/2019-10-06.mp3',
            'original_filename' => 'harvest.mp3',
            'extracted_date' => '2019-10-06',
            'extracted_service' => SermonService::Morning,
            'processing_metadata' => [
                'id3_metadata' => [
                    'title' => 'Track 04',
                    'series' => 'Unsorted',
                    'reference' => 'Ruth 1',
                ],
                'historic_import' => [
                    'editorial_facts' => [
                        'occasion' => null,
                        'title' => 'The God Who Provides',
                        'speaker' => null,
                        'scripture_reference' => 'Ruth 2:1-23',
                        'series' => 'Ruth',
                    ],
                ],
            ],
        ]);

        $options = SermonCreationOptions::fromAudioUpload($log, [
            'title' => 'An AI Guess',
            'series' => 'AI Series',
            'reference' => 'Ruth 3',
            'points' => [],
            'summary' => null,
            'transcript' => '',
        ]);
        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame('The God Who Provides', $sermon->title);
        $this->assertSame('Ruth', $sermon->series);
        $this->assertSame('Ruth 2:1-23', $sermon->reference);
    }

    #[Test]
    public function an_ordinary_run_is_unaffected_by_the_curated_fact_path(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => 'audio',
            'source_file_path' => 'audio/ordinary.mp3',
            'original_filename' => '2024-03-15-morning-sermon.mp3',
            'processing_metadata' => [],
        ]);

        $options = SermonCreationOptions::fromAudioUpload($log, [
            'title' => 'The Power of Prayer',
            'series' => 'Prayer Series',
            'reference' => 'Matthew 6:5-15',
            'points' => [],
            'summary' => null,
            'transcript' => '',
        ]);
        $sermon = $this->service->createSermon($log, $options);

        $this->assertSame('The Power of Prayer', $sermon->title);
        $this->assertSame('Prayer Series', $sermon->series);
        $this->assertSame('Matthew 6:5-15', $sermon->reference);
    }

    private function clearPartialFlagInTheEditor(Sermon $sermon): void
    {
        app(SaveSermonDetails::class)->execute($sermon, [
            'title' => $sermon->title,
            'slug' => $sermon->slug,
            'date' => $sermon->date,
            'service' => $sermon->service,
            'preacher' => $sermon->preacher,
            'preacherId' => $sermon->preacher_id,
            'preacherSource' => $sermon->preacher_source,
            'preacherConfidence' => $sermon->preacher_confidence,
            'duration' => $sermon->duration,
            'segmentStartTime' => $sermon->segment_start_time,
            'segmentEndTime' => $sermon->segment_end_time,
            'downloadCount' => $sermon->download_count,
            'reference' => $sermon->reference,
            'partialRecording' => false,
            'series' => $sermon->series,
            'summary' => $sermon->summary,
            'points' => $sermon->points ?? [],
            'showSummary' => $sermon->show_summary,
            'showPoints' => $sermon->show_points,
        ]);
    }
}
