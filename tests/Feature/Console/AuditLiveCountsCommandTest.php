<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ChurchServiceSource;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuditLiveCountsCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_total_is_zero_on_an_empty_database(): void
    {
        config(['media-processing.speaker_identification.enabled' => false]);

        $totals = $this->totals();

        $this->assertSame('off', array_pop($totals));
        $this->assertSame(['0'], array_values(array_unique($totals)));
    }

    #[Test]
    public function it_counts_only_emails_stored_as_one_flat_list(): void
    {
        InboundEmail::factory()->create(['processing_metadata' => ['parsing' => ['items' => [['title' => 'Hymn']]]]]);
        InboundEmail::factory()->create(['processing_metadata' => ['parsing' => ['items' => [], 'service_plans' => []]]]);
        InboundEmail::factory()->create(['processing_metadata' => null]);

        $this->assertSame('1', $this->totals()['#1511 emails stored as one flat list']);
    }

    #[Test]
    public function it_counts_only_held_recordings_without_a_recorded_status(): void
    {
        $held = ['status' => ProcessingStatus::Failed, 'current_step' => 'manual_review_required'];

        MediaProcessingLog::factory()->create($held + ['processing_metadata' => []]);
        MediaProcessingLog::factory()->create($held + ['processing_metadata' => ['manual_review' => ['status' => 'required']]]);
        MediaProcessingLog::factory()->create($held + ['processing_metadata' => [], 'superseded_at' => now()]);
        MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Failed, 'current_step' => 'transcribing', 'processing_metadata' => []]);

        $this->assertSame('1', $this->totals()['#1511 held recordings without a recorded status']);
    }

    #[Test]
    public function it_counts_only_recent_other_services_that_came_from_openlp(): void
    {
        $other = ['service' => SermonService::Other, 'source' => 'email', 'original_filename' => null];

        ChurchService::factory()->create(['date' => '2026-10-11', 'original_filename' => 'Service 2026-10-11 10-14.osz'] + $other);
        $recorded = ChurchService::factory()->create(['date' => '2026-10-04'] + $other);
        ChurchServiceSourceRecord::factory()->create(['church_service_id' => $recorded->id, 'source' => ChurchServiceSource::OpenLp]);

        ChurchService::factory()->create(['date' => '2026-10-18'] + $other);
        ChurchService::factory()->create(['date' => '2026-09-27', 'source' => 'openlp', 'service' => SermonService::Other]);
        ChurchService::factory()->create(['date' => '2026-10-11', 'source' => 'openlp', 'service' => SermonService::Morning]);

        $this->assertSame('2', $this->totals()['#1536 OpenLP services filed as other since 2026-10-04']);
    }

    #[Test]
    public function it_splits_sermons_with_a_completed_run_and_no_audio_by_visibility(): void
    {
        $this->sermonWithRun(['audio_file_path' => null, 'publication_state' => SermonPublicationState::Published]);
        $this->sermonWithRun(['audio_file_path' => null, 'publication_state' => SermonPublicationState::Quarantined]);
        $this->sermonWithRun(['audio_file_path' => null, 'publication_state' => SermonPublicationState::Quarantined]);
        $this->sermonWithRun(['audio_file_path' => 'sermons/a.mp3']);
        $this->sermonWithRun(['audio_file_path' => null], ProcessingStatus::Failed);
        Sermon::factory()->create(['audio_file_path' => null]);

        $run = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Completed, 'sermon_id' => null]);
        Sermon::factory()->create([
            'audio_file_path' => null,
            'publication_state' => SermonPublicationState::Published,
            'livestream_processing_id' => $run->processing_id,
        ]);

        // Published, but children's talks are members-only unless configured otherwise.
        config(['church.talks.public_types' => []]);
        $this->sermonWithRun([
            'audio_file_path' => null,
            'publication_state' => SermonPublicationState::Published,
            'content_type' => TalkType::ChildrensTalk,
        ]);

        $totals = $this->totals();

        $this->assertSame('2', $totals['#1405 public sermons, completed run and no audio']);
        $this->assertSame('3', $totals['#1405 not public sermons, completed run and no audio']);
    }

    #[Test]
    public function it_counts_services_with_two_sermons_but_not_a_sermon_beside_a_childrens_talk(): void
    {
        $morning = ['date' => '2024-03-03', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon];

        Sermon::factory()->count(3)->create($morning);
        Sermon::factory()->create(['date' => '2024-03-10'] + $morning);
        Sermon::factory()->create(['date' => '2024-03-10', 'content_type' => TalkType::ChildrensTalk] + $morning);
        Sermon::factory()->create(['date' => '2024-03-10', 'service' => SermonService::Evening] + $morning);

        $this->assertSame('1', $this->totals()['#1514 services with two or more sermons']);
    }

    #[Test]
    public function it_counts_only_runs_excluded_as_silent(): void
    {
        MediaProcessingLog::factory()->create(['processing_metadata' => [
            'exclusion' => ['reason' => MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT],
        ]]);
        MediaProcessingLog::factory()->create(['processing_metadata' => [
            'exclusion' => ['reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL],
        ]]);

        $this->assertSame('1', $this->totals()['#1632 runs excluded as silent']);
    }

    #[Test]
    public function it_says_how_speaker_naming_is_set_without_echoing_an_unknown_value(): void
    {
        config(['media-processing.speaker_identification.enabled' => true]);

        foreach (['enforce' => 'enforce', 'shadow' => 'shadow', 'something private' => 'on, unrecognised mode'] as $mode => $expected) {
            config(['media-processing.speaker_identification.mode' => $mode]);
            $this->assertSame($expected, $this->totals()['#1507 speaker naming']);
        }

        config(['media-processing.speaker_identification.mode' => null]);
        $this->assertSame('on, no mode set', $this->totals()['#1507 speaker naming']);
    }

    #[Test]
    public function it_writes_nothing_and_prints_no_record_details(): void
    {
        $this->sermonWithRun(['audio_file_path' => null, 'title' => 'A private title', 'date' => '2024-03-03']);
        ChurchService::factory()->create(['date' => '2026-10-11', 'service' => SermonService::Other, 'original_filename' => 'private-name.osz']);

        DB::enableQueryLog();
        Artisan::call('audit:live-counts');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertNotEmpty($queries);

        foreach ($queries as $query) {
            $this->assertStringStartsWith('select', strtolower($query));
        }

        $this->assertStringNotContainsString('private', Artisan::output());
    }

    /** @param  array<string, mixed>  $attributes */
    private function sermonWithRun(array $attributes, ProcessingStatus $status = ProcessingStatus::Completed): void
    {
        $sermon = Sermon::factory()->create($attributes);

        MediaProcessingLog::factory()->create(['status' => $status, 'sermon_id' => $sermon->id]);
    }

    /** @return array<string, string> */
    private function totals(): array
    {
        $this->assertSame(0, Artisan::call('audit:live-counts'));

        preg_match_all('/^\| (#\d{4}[^|]*?)\s*\| ([^|]*?)\s*\|$/m', Artisan::output(), $rows);

        return array_combine($rows[1], $rows[2]);
    }
}
