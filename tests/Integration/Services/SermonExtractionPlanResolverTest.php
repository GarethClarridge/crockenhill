<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\HoldSectionForContentReview;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\DeadFeedExcision;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\SermonSongIntroductionCheck;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\TranscriptCueBoundaries;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\SermonAutoExtractionPolicy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\BanksNoWordOutputEdges;
use Tests\TestCase;

class SermonExtractionPlanResolverTest extends TestCase
{
    use BanksNoWordOutputEdges;
    use DatabaseTransactions;

    private SermonExtractionPlanResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = app(SermonExtractionPlanResolver::class);
    }

    #[Test]
    public function planning_a_sermons_cut_writes_nothing(): void
    {
        $log = $this->logWithSermon(100, 200);
        $writes = [];
        DB::listen(static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $plan = $this->resolver->resolve($log->fresh());
        $this->resolver->hasAutoExtractableSermonSection($log->fresh());

        $this->assertNotSame([], $plan['segments']);
        $this->assertSame([], $writes);
        $this->assertArrayNotHasKey('sermon_composition', $log->fresh()->processing_metadata->raw ?? []);
    }

    #[Test]
    public function candidate_transcript_preview_uses_the_assembled_sermon_path_without_persisting_composition_or_holds(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(100, 200);
        $log->putServiceTranscriptPath('temp/candidate-preview.json');
        $current = ChurchServiceTranscript::fromCues([], 500, ChurchServiceTranscript::SOURCE_MOCK);
        Storage::disk('local')->put('temp/candidate-preview.json', json_encode($current->toArray(), JSON_THROW_ON_ERROR));
        $candidate = ChurchServiceTranscript::fromCues([['start' => 90, 'end' => 105, 'text' => 'The sermon opening']], 500, ChurchServiceTranscript::SOURCE_MOCK);
        $this->mock(CueSafeExtractionPlan::class, function (MockInterface $mock) use ($candidate): void {
            $mock->shouldReceive('forSpans')->once()->withArgs(static fn ($run, $spans, $songEnds, $sermonEnd, $answers, $transcript): bool => $sermonEnd && $transcript === $candidate)
                ->andReturn(['segments' => [['start_time' => 90.0, 'end_time' => 200.0]], 'audio_segments' => null, 'cue_edge_widening' => [], 'audio_fade_out' => null]);
        });
        $beforeRun = $log->fresh()->getRawOriginal();
        $beforeSections = $log->serviceSections()->orderBy('id')->get()->map->getRawOriginal()->all();

        $plan = $this->resolver->resolve($log->fresh(), transcript: $candidate);

        self::assertSame(90.0, $plan['segments'][0]['start_time']);
        self::assertSame($beforeRun, $log->fresh()->getRawOriginal());
        self::assertSame($beforeSections, $log->serviceSections()->orderBy('id')->get()->map->getRawOriginal()->all());
        self::assertSame('temp/candidate-preview.json', $log->fresh()->serviceTranscriptPath());
    }

    #[Test]
    public function candidate_preview_recomputes_composition_flags_on_transient_sections(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(100, 200);
        $log->update(['duration' => 500]);
        $sermon = $log->serviceSections()->sole();
        $sermon->update(['needs_manual_review' => true, 'metadata' => ['confidence_level' => 'high',
            'review_flags' => [SermonAutoExtractionPolicy::COMPOSITION_REVIEW_FLAG]]]);
        $log->putServiceTranscriptPath('temp/preview-stale-flag.json');
        $transcript = ChurchServiceTranscript::fromCues([], 500, ChurchServiceTranscript::SOURCE_MOCK);
        Storage::disk('local')->put('temp/preview-stale-flag.json', json_encode($transcript->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($log);
        $before = $sermon->fresh()->getRawOriginal();

        $plan = $this->resolver->resolve($log->fresh(), transcript: $transcript);

        self::assertFalse($plan['metadata']['requires_review']);
        self::assertSame($before, $sermon->fresh()->getRawOriginal());
        self::assertTrue($sermon->fresh()->needs_manual_review);
    }

    #[Test]
    public function e20_excises_only_the_dead_sound_and_picture_intersection_inside_a_talk(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = $this->logWithSermon(1970.63, 3875.81);
        $log->update(['duration' => 4000, 'source_file_path' => 'temp/source.mp4', 'rms_log_path' => 'temp/e20.rms']);
        $rms = "frame:0 pts:0 pts_time:1970\nlavfi.astats.Overall.RMS_level=-20\n"
            ."frame:1 pts:0 pts_time:2511\nlavfi.astats.Overall.RMS_level=-inf\n"
            ."frame:2 pts:0 pts_time:2584\nlavfi.astats.Overall.RMS_level=-20\n";
        Storage::disk('local')->put('temp/e20.rms', $rms);
        $beforeEvidence = $this->resolver->currentInputIdentity($log->fresh());
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, 'dead-picture', [
            'source' => app(DeadFeedExcision::class)->sourceIdentity($log),
            'rms_sha256' => hash('sha256', $rms),
            'windows' => [['start' => 2491.0, 'end' => 2604.0, 'dead_intervals' => [[2510.8, 2583.8]]]],
        ]);
        $this->bankNoWordOutputEdges($log);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([
            ['start_time' => 1970.63, 'end_time' => 2511.0],
            ['start_time' => 2583.8, 'end_time' => 3875.81],
        ], $plan['segments']);
        $this->assertNotSame($beforeEvidence, $this->resolver->currentInputIdentity($log->fresh()));
        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertSame('E20', $plan['metadata']['dead_feed_excisions'][0]['ruling']);
    }

    #[Test]
    public function every_clip_type_widens_through_overlapping_cues_and_audits_each_edge(): void
    {
        Storage::fake('local');
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 500]);
        $log->putServiceTranscriptPath('temp/overlapping.json');
        Storage::disk('local')->put('temp/overlapping.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 90.0, 'end' => 101.0, 'text' => 'First line'],
            ['start' => 95.0, 'end' => 105.0, 'text' => 'Overlapping line'],
            ['start' => 195.0, 'end' => 205.0, 'text' => 'Closing line'],
            ['start' => 204.0, 'end' => 210.0, 'text' => 'Overlapping close'],
        ], 500, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        foreach ([ServiceSectionType::Song, ServiceSectionType::BibleReading, ServiceSectionType::ShortTalk, ServiceSectionType::Prayer] as $index => $type) {
            $section = $this->section($log, $type, $index + 1, 100, 200);
            $this->bankNoWordOutputEdges($log);
            $plan = app(CueSafeExtractionPlan::class)->forSection($section);
            // A spoken end keeps its tail room (register E8); a song's end has its own rules.
            $tail = $type === ServiceSectionType::Song ? 0.0 : 0.3;
            $this->assertEqualsWithDelta([['start_time' => 90.0, 'end_time' => 210.0 + $tail]], $plan['segments'], 0.0001);
            $this->assertEqualsWithDelta([10.0, 10.0 + $tail], array_column($plan['cue_edge_widening'], 'seconds_added'), 0.0001);
            $this->assertCount(2, $plan['cue_edge_widening'][0]['cues']);
            $this->assertCount(2, $plan['cue_edge_widening'][1]['cues']);
            $this->assertSame(100.0, (float) $section->fresh()->start_time);
        }
    }

    #[Test]
    public function run_936s_sermon_cut_includes_the_shared_name_cue_without_moving_the_prayer(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(2594.18, 3789.12);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 1, 2500, 2594.18);
        $log->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 2593.98, 'end' => 2594.38, 'text' => 'name.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());
        // Amended D1 (2026-10-11): the prayer directly before the sermon is cut with it, so the
        // shared "name." cue sits inside one stretch and the prayer's bounds stay as detected.
        $this->assertContains($prayer->id, $plan['metadata']['selected_section_ids']);
        $this->assertSame([['start_time' => 2500.0, 'end_time' => 2594.18], ['start_time' => 2594.18, 'end_time' => 3789.12]], $plan['segments'], 'the prayer and sermon meet, each with its own sound');
        $this->assertSame(2594.18, (float) $prayer->fresh()->end_time);
    }

    #[Test]
    public function a_two_span_sermon_merges_after_both_spans_widen_into_the_same_cue(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(100, 200);
        $sermon = $log->serviceSections()->sole();
        $continuation = $this->section($log, ServiceSectionType::Other, 3, 201, 300);
        $continuation->update(['metadata' => ['sermon_continuation' => ['of_section_id' => $sermon->id, 'evidence' => 'Same sermon', 'source' => 'review']]]);
        $log->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 199.5, 'end' => 201.5, 'text' => 'One complete line.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());
        // Parts of one sermon join, the 1 s gap with them (amended D1), and share one treatment.
        $this->assertSame([['start_time' => 100.0, 'end_time' => 300.0]], $plan['segments']);
        $this->assertSame('single_span', $plan['mode']);
        // A 1 s gap holding no section plays straight through (amended D1): no edge is placed inside it.
        $this->assertSame([], array_filter($plan['metadata']['cue_edge_widening'], static fn (array $entry): bool => $entry['span_index'] > 0));
        $this->assertFalse($plan['metadata']['requires_review']);
    }

    /** F09: the held talk was checked against the sermon's section bounds, not its widened cut. */
    #[Test]
    public function a_cut_widened_into_a_held_neighbour_is_held_for_review(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(100, 200);
        $talk = $this->heldNeighbour($log, 200, 300);
        $this->shareCueAcross($log, 199.5, 201.5);

        $plan = $this->resolver->resolve($log->fresh());

        // The shared line's end, 201.5, and its tail room (register E8).
        $this->assertEqualsWithDelta([['start_time' => 100.0, 'end_time' => 201.8]], $plan['segments'], 0.0001);
        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame('sermon_span_crosses_held_section', $plan['metadata']['reason']);
        $this->assertSame([$talk->id], $plan['metadata']['crossed_held_section_ids']);
        $this->assertSame([['kind' => 'crosses_held_section', 'section_ids' => [$talk->id]]], $plan['metadata']['plan_violations']);
    }

    #[Test]
    public function an_authorised_repair_widened_into_another_held_item_is_held_for_review(): void
    {
        Storage::fake('local');
        [$log, $sermon] = $this->runWithHeldSermon();
        $log->authoriseHeldSermonSpan($sermon);
        $talk = $this->heldNeighbour($log, 3740, 3800);
        $this->shareCueAcross($log, 3739.0, 3741.0);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame($sermon->id, $plan['metadata']['held_span_authorised_section_id']);
        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame([$talk->id], $plan['metadata']['crossed_held_section_ids']);
    }

    /**
     * The sermon's opening cue is heard twice within reach of its start, so no cut can be shown to
     * keep its own words: the plan goes to review rather than cutting after both (F03).
     */
    #[Test]
    public function an_ambiguous_sermon_edge_holds_the_plan_for_review(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(100, 200);
        $sermon = $log->serviceSections()->sole();
        $this->shareCueAcross($log, 100.0, 101.0, 'thank you');
        $this->bankOutputEdgeWords($log, 100.0, [
            ['start' => 99.5, 'end' => 99.7, 'word' => ' thank'],
            ['start' => 99.7, 'end' => 99.9, 'word' => ' you'],
            ['start' => 100.1, 'end' => 100.3, 'word' => ' thank'],
            ['start' => 100.3, 'end' => 100.5, 'word' => ' you'],
        ]);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame('sermon_edge_unresolved', $plan['metadata']['reason']);
        $this->assertSame([['kind' => 'edge_unresolved', 'section_ids' => [$sermon->id]]], $plan['metadata']['plan_violations']);
        $this->assertLessThanOrEqual(99.5, $plan['segments'][0]['start_time']);
    }

    #[Test]
    public function a_cut_widened_into_an_unheld_neighbour_is_not_held(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(100, 200);
        $this->section($log, ServiceSectionType::ShortTalk, 3, 200, 300);
        $this->shareCueAcross($log, 199.5, 201.5);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([], $plan['metadata']['crossed_held_section_ids']);
        $this->assertNotSame('sermon_span_crosses_held_section', $plan['metadata']['reason']);
    }

    private function heldNeighbour(MediaProcessingLog $log, float $start, float $end): ServiceSection
    {
        $talk = $this->section($log, ServiceSectionType::ShortTalk, 3, $start, $end);
        $talk->update(['metadata' => ['confidence_level' => 'high', 'review_flags' => [HoldSectionForContentReview::FLAG]]]);

        return $talk;
    }

    /** One cue across the edge, without words: the no-word rule widens the cut to the whole cue. */
    private function shareCueAcross(MediaProcessingLog $log, float $start, float $end, string $text = 'One complete line.'): void
    {
        $log->putServiceTranscriptPath('temp/shared.json');
        Storage::disk('local')->put('temp/shared.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => $start, 'end' => $end, 'text' => $text],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($log);
    }

    #[Test]
    public function a_shared_cue_between_two_songs_does_not_ask_questions_or_park_the_sermon(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 199.5, 'end' => 200.5, 'text' => 'Singing across the join.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK);
        $structure = ServiceStructure::fromArray(['sections' => [
            ['type' => 'song', 'start_time' => 100, 'end_time' => 200, 'confidence' => 0.9],
            ['type' => 'song', 'start_time' => 200, 'end_time' => 300, 'confidence' => 0.9],
            ['type' => 'sermon', 'start_time' => 400, 'end_time' => 1200, 'confidence' => 0.9],
        ]]);
        $final = app(TranscriptCueBoundaries::class)->finish($structure, $transcript);
        $log = $this->logWithSermon(400, 1200);
        $sermon = $log->serviceSections()->sole();
        $flags = $final['structure']->sections[2]->reviewFlags;
        $sermon->update(['needs_manual_review' => $flags !== [], 'metadata' => ['review_flags' => $flags]]);
        $this->assertFalse($this->resolver->resolve($log)['metadata']['requires_review']);
        $this->assertSame([], $final['questions']);
        $this->assertSame(200.0, $final['structure']->sections[0]->endTime);
        $this->assertSame(200.0, $final['structure']->sections[1]->startTime);
    }

    #[Test]
    public function composition_does_not_clear_an_upstream_material_boundary_review(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 400]);
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon, 'start_time' => 100, 'end_time' => 300,
            'needs_manual_review' => true, 'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK]]]);

        $plan = app(SermonExtractionPlanResolver::class)->resolve($log);

        $this->assertContains(ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK, $sermon->fresh()->metadata->reviewFlags);
        $this->assertTrue($plan['metadata']['requires_review']);
    }

    #[Test]
    public function it_cuts_only_named_sections_without_absorbing_gaps_or_using_baseline_times(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4000]);
        $reading = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'bible_reading', 'start_time' => 100, 'end_time' => 200, 'needs_manual_review' => false, 'metadata' => ['reading_reference' => 'Jn 3:1-16']]);
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'sermon', 'start_time' => 220, 'end_time' => 3200, 'confidence' => 0.4, 'needs_manual_review' => false, 'metadata' => ['sermon_reference' => 'John 3:1-16']]);
        $prayer = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'prayer', 'start_time' => 3210, 'end_time' => 3250, 'needs_manual_review' => false]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'song', 'start_time' => 3280, 'end_time' => 3500]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        // The 10 s before the prayer holds no section and plays through (amended D1); the 20 s after the reading does not.
        $this->assertSame([[100.0, 200.0], [220.0, 3210.0], [3210.0, 3250.0]], array_map(fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']));
        $this->assertSame([$reading->id, $sermon->id, $prayer->id], $plan['metadata']['selected_section_ids']);
    }

    /**
     * I3: the opening song is no dependency of the sermon's plan (the reading is chosen by
     * reference, the prayer is the one after the sermon), so moving its edge leaves the cut alone.
     */
    #[Test]
    public function moving_an_unrelated_section_does_not_change_the_sermon_cut(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4000]);
        $song = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'song', 'start_time' => 10, 'end_time' => 60, 'needs_manual_review' => false]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'bible_reading', 'start_time' => 100, 'end_time' => 200, 'needs_manual_review' => false, 'metadata' => ['reading_reference' => 'Jn 3:1-16']]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'sermon', 'start_time' => 220, 'end_time' => 3200, 'needs_manual_review' => false, 'metadata' => ['sermon_reference' => 'John 3:1-16']]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'prayer', 'start_time' => 3210, 'end_time' => 3250, 'needs_manual_review' => false]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => 'song', 'start_time' => 3280, 'end_time' => 3500]);

        $before = $this->resolver->resolve($log);
        $song->update(['start_time' => 25, 'end_time' => 75, 'duration' => 50]);
        $after = $this->resolver->resolve($log->fresh());

        $this->assertFalse($after['metadata']['requires_review']);
        $this->assertSame($before['segments'], $after['segments']);
        $this->assertSame($before['metadata']['selected_section_ids'], $after['metadata']['selected_section_ids']);
    }

    #[Test]
    #[TestWith([3869.4, 3875.5])]
    #[TestWith([3198.9, 3200.0])]
    #[TestWith([3199.9, 3200.0])]
    #[TestWith([3200.0, 3200.0])]
    public function a_song_overlapping_the_sermon_end_stops_the_closing_prayer_walk(float $songStart, float $sermonEnd): void
    {
        $log = $this->logWithSermon(1500, $sermonEnd);
        $sermon = $log->serviceSections()->sole();
        $song = $this->section($log, ServiceSectionType::Song, 2, $songStart, 4000);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 3, 4022.64, 4130.6);

        $composition = $this->resolver->compose($log);

        $this->assertContains($sermon->id, $composition['selected_section_ids']);
        $this->assertNotContains($song->id, $composition['selected_section_ids']);
        $this->assertNotContains($prayer->id, $composition['selected_section_ids']);
        $this->assertSame([], $composition['trailing_section_ids']);
    }

    #[Test]
    public function an_explicit_reflection_leading_into_prayer_stays_with_the_response(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $sermon = $this->sermon($log, 1, 100, 700);
        $reflection = $this->section($log, ServiceSectionType::Other, 2, 700, 730);
        $response = $this->section($log, ServiceSectionType::Other, 3, 730, 750);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 4, 750, 800);
        $this->section($log, ServiceSectionType::Other, 5, 800, 820);
        $this->section($log, ServiceSectionType::Song, 6, 820, 980);
        $candidate = ChurchServiceTranscript::fromCues([
            ['start' => 701, 'end' => 710, 'text' => 'Let us spend time reflecting on this passage.'],
            ['start' => 710, 'end' => 728, 'text' => 'We will sing a short response and then spend time in silent prayer.'],
            ['start' => 731, 'end' => 748, 'text' => 'O Lord, hear us as we pray.'],
            ['start' => 751, 'end' => 799, 'text' => 'Father, help us live by your word. Amen.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertTrue($this->resolver->compose($log)['requires_review']);
        $plan = $this->resolver->compose($log, $candidate);
        $this->assertSame([$sermon->id, $reflection->id, $response->id, $prayer->id], $plan['selected_section_ids']);
        $this->assertFalse($plan['requires_review']);
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        $log->putServiceTranscriptPath('temp/response.json');
        Storage::disk('local')->put('temp/response.json', json_encode($candidate->toArray(), JSON_THROW_ON_ERROR));
        $current = $this->resolver->compose($log);
        $this->resolver->reviewComposition($log, $plan['selected_section_ids'], $current['input_identity'], 1);
        $this->assertSame('operator_review', $this->resolver->compose($log->fresh())['selection_source']);
        $response->update(['section_type' => ServiceSectionType::Song]);
        $this->assertSame([$sermon->id], $this->resolver->compose($log, $candidate)['selected_section_ids']);
    }

    #[Test]
    public function a_concluding_prayer_overlapping_the_sermon_end_is_kept_before_the_song(): void
    {
        $log = $this->logWithSermon(1500, 3200);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 2, 3199.9, 3250);
        $this->section($log, ServiceSectionType::Song, 3, 3250, 4000);

        $composition = $this->resolver->compose($log);

        $this->assertContains($prayer->id, $composition['selected_section_ids']);
    }

    #[Test]
    public function a_prayer_contained_inside_the_sermon_is_not_a_second_concluding_prayer(): void
    {
        $log = $this->logWithSermon(1500, 3200);
        $this->section($log, ServiceSectionType::Prayer, 2, 2000, 2100);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 3, 3201, 3250);
        $this->section($log, ServiceSectionType::Song, 4, 3250, 4000);

        $composition = $this->resolver->compose($log);

        $this->assertContains($prayer->id, $composition['selected_section_ids']);
        $this->assertNotContains('sermon_prayer_membership_unresolved', array_column($composition['risks'], 'kind'));
    }

    #[Test]
    public function absent_accepted_sections_never_fall_back_to_the_old_detector(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['sermon_start_time' => 0, 'sermon_end_time' => 3000]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame([], $plan['segments']);
        $this->assertTrue($plan['metadata']['requires_review']);
    }

    #[Test]
    public function duplicate_matching_readings_and_multiple_prayers_require_membership_review(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $sermon->update(['metadata' => ['sermon_reference' => 'John 3:1-16']]);
        $this->reading($log, 3, 100, 200, reference: 'John 3:1-16');
        $this->reading($log, 4, 300, 400, reference: 'Jn 3:1-16');
        $this->section($log, ServiceSectionType::Prayer, 5, 1210, 1250);
        $this->section($log, ServiceSectionType::Prayer, 6, 1260, 1300);

        $plan = $this->resolver->resolve($log);
        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame(['sermon_reading_membership_unresolved', 'sermon_prayer_membership_unresolved'], array_column($plan['metadata']['risks'], 'kind'));
    }

    /**
     * A rules-only evaluation must tell a composition the rules made from one an operator's
     * review supplied (Codex review, 2026-10-07: 1250 carries an older review choosing the same
     * readings). The composition records which; a review keyed to other inputs supplies nothing.
     */
    #[Test]
    public function a_composition_records_whether_the_rules_or_an_operator_review_chose_its_sections(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $composition = $this->resolver->compose($log);
        $this->assertSame('rules', $composition['selection_source']);

        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], 1);
        $this->assertSame('operator_review', $this->resolver->compose($log->fresh())['selection_source']);

        $reading->update(['end_time' => 210, 'duration' => 110]);
        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    /**
     * Canary 216 (operator 11-30): a visiting preacher's minute introducing himself, typed `other` and
     * running straight into his reading, belongs in the sermon's media. The rules (K18/K20) take such a
     * section only when it names the passage or frames the sermon, and his voice could not tell it from
     * a leader's handover (ECAPA 0.65–0.81 against a handover's 0.72), so the operator's review adds it.
     */
    #[Test]
    public function an_operator_may_add_the_section_running_into_the_sermon_reading_as_its_introduction(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $introduction = $this->section($log, ServiceSectionType::Other, 1, 100.0, 160.0, 'Speaker introduction');
        $reading = $this->reading($log, 3, 160, 260);
        $composition = $this->resolver->compose($log);
        $this->assertNotContains($introduction->id, $composition['selected_section_ids']);

        $this->resolver->reviewComposition($log, [$introduction->id, $reading->id, $sermon->id], $composition['input_identity'], 1);

        $reviewed = $this->resolver->compose($log->fresh());
        $this->assertSame('operator_review', $reviewed['selection_source']);
        $this->assertSame([$introduction->id, $reading->id, $sermon->id], $reviewed['selected_section_ids']);
    }

    /** Amended D1 (operator 10-11): the rules take the prayer directly before the sermon, so a review may keep it (canary 216). */
    #[Test]
    public function a_review_may_keep_the_prayer_directly_before_the_sermon_that_the_rules_chose(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $this->section($log, ServiceSectionType::Song, 1, 200.0, 300.0);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 2, 300.0, 495.0);
        $composition = $this->resolver->compose($log);
        $this->assertSame([$prayer->id, $sermon->id], $composition['selected_section_ids']);

        $this->resolver->reviewComposition($log, $composition['selected_section_ids'], $composition['input_identity'], 1);

        $this->assertSame([$prayer->id, $sermon->id], $this->resolver->compose($log->fresh())['selected_section_ids']);
    }

    #[Test]
    public function a_review_still_refuses_a_prayer_further_back_than_the_one_before_the_sermon(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $prayer = $this->section($log, ServiceSectionType::Prayer, 1, 50.0, 100.0);
        $reading = $this->reading($log, 2, 100, 200);
        $this->section($log, ServiceSectionType::Song, 3, 200.0, 495.0);

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->reviewComposition($log, [$prayer->id, $reading->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);
    }

    #[Test]
    #[TestWith([[100.0, 140.0], 'song'])]
    #[TestWith([[100.0, 140.0], 'notices'])]
    public function only_the_section_running_into_the_sermon_reading_may_be_added_as_its_introduction(array $span, string $between): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $other = $this->section($log, ServiceSectionType::Other, 1, $span[0], $span[1], 'Announcements');
        $this->section($log, ServiceSectionType::from($between), 2, $span[1], 160.0);
        $reading = $this->reading($log, 3, 160, 260);

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->reviewComposition($log, [$other->id, $reading->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);
    }

    #[Test]
    #[TestWith([210.0])]
    #[TestWith([200.0001])]
    public function a_reviewed_selection_survives_recomposition_but_not_changed_section_bounds(float $changedEnd): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $composition = $this->resolver->compose($log);
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());
        $this->assertSame([$reading->id, $sermon->id], $plan['metadata']['selected_section_ids']);
        $this->assertFalse($plan['metadata']['requires_review']);

        $replacements = $this->replaceSectionIds($log);
        $reading = $replacements[$reading->id];
        $sermon = $replacements[$sermon->id];
        $recomposed = $this->resolver->compose($log->fresh());
        $this->assertSame('operator_review', $recomposed['selection_source']);
        $this->assertSame([$reading->id, $sermon->id], $recomposed['selected_section_ids']);
        $this->assertFalse($recomposed['requires_review']);
        $this->assertSame($plan['segments'], $this->resolver->resolve($log->fresh())['segments']);

        $reading->update(['end_time' => $changedEnd, 'duration' => $changedEnd - 100]);
        $changed = $this->resolver->resolve($log->fresh());
        $this->assertTrue($changed['metadata']['requires_review']);
        $this->assertNotSame($composition['input_identity'], $changed['metadata']['input_identity']);
    }

    /** @return array<int, ServiceSection> */
    private function replaceSectionIds(MediaProcessingLog $log, bool $reverse = false): array
    {
        $sections = $log->serviceSections()->orderBy('start_time')->get();
        $log->serviceSections()->delete();
        $replacements = [];
        foreach ($reverse ? $sections->reverse() : $sections as $section) {
            $replacement = $section->replicate();
            $replacement->save();
            $replacements[$section->id] = $replacement;
        }
        foreach ($replacements as $replacement) {
            $marker = $replacement->metadata?->sermonContinuation;
            if ($marker !== null && isset($replacements[$marker->ofSectionId])) {
                $replacement->update(['metadata' => [
                    ...$replacement->metadata->toArray(),
                    'sermon_continuation' => [...$marker->toArray(), 'of_section_id' => $replacements[$marker->ofSectionId]->id],
                ]]);
            }
        }

        return $replacements;
    }

    #[Test]
    public function a_reviewed_split_sermon_keeps_every_part_when_all_ids_are_replaced(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(500, 1200);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $this->section($log, ServiceSectionType::Song, 4, 1200, 1400);
        $part = $this->section($log, ServiceSectionType::Other, 5, 1400, 1800);
        $part->update(['metadata' => ['sermon_continuation' => [
            'of_section_id' => $sermon->id, 'evidence' => 'The preacher resumes the same sermon.', 'source' => 'operator',
        ]]]);
        $selection = [$reading->id, $sermon->id, $part->id];
        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $before = $this->resolver->resolve($log->fresh());

        $replacements = $this->replaceSectionIds($log);
        $after = $this->resolver->resolve($log->fresh());

        $this->assertSame('operator_review', $after['metadata']['selection_source']);
        $this->assertSame(array_map(fn (int $id): int => $replacements[$id]->id, $selection), $after['metadata']['selected_section_ids']);
        $this->assertCount(3, $after['segments']);
        $this->assertSame($before['segments'], $after['segments']);
        $this->assertFalse($after['metadata']['requires_review']);
    }

    #[Test]
    #[TestWith(['reading_reference', 'Mark 1'])]
    public function changed_section_evidence_invalidates_a_reviewed_selection(string $key, mixed $value): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $reading->update(['metadata' => [...$reading->metadata->toArray(), $key => $value]]);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    public function changed_coverage_evidence_invalidates_a_reviewed_selection(): void
    {
        Storage::fake('local');
        [$log] = $this->reviewedReadingSelection();
        $log->putServiceTranscriptPath('temp/review-evidence.json');
        Storage::disk('local')->put('temp/review-evidence.json', json_encode(ChurchServiceTranscript::fromCues([], 2000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    public function an_added_section_invalidates_a_reviewed_selection(): void
    {
        Storage::fake('local');
        [$log] = $this->reviewedReadingSelection();
        $this->reading($log, 4, 250, 350);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    public function a_removed_selected_section_invalidates_the_whole_review(): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $reading->delete();

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    public function changed_access_invalidates_a_reviewed_selection(): void
    {
        Storage::fake('local');
        config(['church.talks.public_types' => ['childrens_talk']]);
        [$log, $reading] = $this->reviewedReadingSelection();
        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->sole();
        $talk = $this->section($log, ServiceSectionType::ShortTalk, 4, 250, 350);
        $talk->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'childrens_talk']]]]);
        $this->resolver->reviewComposition($log->fresh(), [$reading->id, $sermon->id], $this->resolver->compose($log->fresh())['input_identity'], 1);

        $talk->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'testimony']]]]);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    public function changed_access_policy_invalidates_an_access_sensitive_review(): void
    {
        Storage::fake('local');
        config(['church.talks.public_types' => ['testimony']]);
        $log = $this->logWithSermon(500, 1200);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $talk = $this->section($log, ServiceSectionType::ShortTalk, 4, 250, 350);
        $talk->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'testimony']]]]);
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);
        config(['church.talks.public_types' => []]);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function changing_the_stored_selection_membership_invalidates_the_review(bool $add): void
    {
        Storage::fake('local');
        [$log] = $this->reviewedReadingSelection();
        $log->writeProcessingMetadata(static function (array $metadata) use ($add): array {
            $ids = $metadata['sermon_composition_review']['selected_section_ids'];
            if ($add) {
                $ids[] = $ids[0];
            } else {
                array_shift($ids);
            }
            $metadata['sermon_composition_review']['selected_section_ids'] = $ids;

            return $metadata;
        });

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    /** @return array{MediaProcessingLog, ServiceSection} */
    private function reviewedReadingSelection(): array
    {
        $log = $this->logWithSermon(500, 1200);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);

        return [$log, $reading];
    }

    #[Test]
    public function an_exact_legacy_review_is_upgraded_before_replacement_ids_arrive(): void
    {
        Storage::fake('local');
        [$log] = $this->reviewedReadingSelection();
        $legacy = $this->makeLegacyReview($log);
        $this->assertSame('operator_review', $this->resolver->persistComposition($log->fresh())['selection_source']);
        $upgraded = $log->fresh()->processing_metadata->raw['sermon_composition_review'];
        $this->assertSame(2, $upgraded['identity_version'] ?? null);
        $this->assertSame($legacy, array_intersect_key($upgraded, $legacy));
        $this->assertSame('exact_legacy_match', $upgraded['upgraded_from'] ?? null);
        $this->assertNotEmpty($upgraded['upgraded_at'] ?? null);
        $before = $this->resolver->resolve($log->fresh());

        $replacements = $this->replaceSectionIds($log);
        $after = $this->resolver->resolve($log->fresh());

        $this->assertSame('operator_review', $after['metadata']['selection_source']);
        $this->assertSame(array_map(fn (int $id): int => $replacements[$id]->id, $legacy['selected_section_ids']), $after['metadata']['selected_section_ids']);
        $this->assertSame($before['segments'], $after['segments']);
        $this->assertSame($upgraded, $log->fresh()->processing_metadata->raw['sermon_composition_review']);
    }

    /** @return array<string, mixed> */
    private function makeLegacyReview(MediaProcessingLog $log): array
    {
        $log->writeProcessingMetadata(static function (array $metadata): array {
            unset($metadata['sermon_composition_review']['identity_version'], $metadata['sermon_composition_review']['semantic_input_identity'], $metadata['sermon_composition_review']['selected_sections']);
            $metadata['sermon_composition_review']['answered_risks'] = array_map(static function (array $risk): array {
                unset($risk['semantic_identity']);

                return $risk;
            }, $metadata['sermon_composition_review']['answered_risks']);

            return $metadata;
        });

        return $log->fresh()->processing_metadata->raw['sermon_composition_review'];
    }

    #[Test]
    public function a_stale_legacy_review_is_not_upgraded(): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $legacy = $this->makeLegacyReview($log);
        $reading->update(['end_time' => 210, 'duration' => 110]);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
        $this->assertSame($legacy, $log->fresh()->processing_metadata->raw['sermon_composition_review']);
    }

    #[Test]
    public function a_candidate_preview_does_not_upgrade_an_exact_legacy_review(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(500, 1200);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $candidate = ChurchServiceTranscript::fromCues([], 2000, ChurchServiceTranscript::SOURCE_MOCK);
        $log->putServiceTranscriptPath('temp/legacy-preview.json');
        Storage::disk('local')->put('temp/legacy-preview.json', json_encode($candidate->toArray(), JSON_THROW_ON_ERROR));
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);
        $legacy = $this->makeLegacyReview($log);
        $beforeRun = $log->fresh()->getRawOriginal();
        $beforeSections = $log->serviceSections()->orderBy('id')->get()->map->getRawOriginal()->all();

        $preview = $this->resolver->compose($log->fresh(), $candidate);

        $this->assertSame('operator_review', $preview['selection_source']);
        $this->assertSame($beforeRun, $log->fresh()->getRawOriginal());
        $this->assertSame($beforeSections, $log->serviceSections()->orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($legacy, $log->fresh()->processing_metadata->raw['sermon_composition_review']);
    }

    #[Test]
    public function an_exact_legacy_review_is_not_rejected_for_a_selected_sections_talk_type(): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(500, 1200);
        $sermon = $log->serviceSections()->sole();
        $sermon->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'sermon']]]]);
        $reading = $this->reading($log, 3, 100, 200);
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);
        $this->makeLegacyReview($log);

        $this->assertSame('operator_review', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    #[TestWith(['title', 'A respelt reading title'])]
    #[TestWith(['ai_notes', ['A fresh model description of the same reading.']])]
    #[TestWith(['transcript', 'A refreshed derived section excerpt.'])]
    #[TestWith(['source_segment_ids', [123456]])]
    public function unbound_descriptive_fields_do_not_reopen_a_review(string $field, mixed $value): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $before = $this->resolver->resolve($log->fresh());
        $reading->update(in_array($field, ['title', 'source_segment_ids'], true)
            ? [$field => $value]
            : ['metadata' => [...$reading->metadata->toArray(), $field => $value]]);

        $after = $this->resolver->resolve($log->fresh());

        $this->assertSame('operator_review', $after['metadata']['selection_source']);
        $this->assertSame($before['segments'], $after['segments']);
    }

    #[Test]
    public function a_fresh_talk_type_proposal_does_not_change_the_confirmed_access_dependency(): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->sole();
        $talk = $this->section($log, ServiceSectionType::ShortTalk, 4, 250, 350);
        $talk->update(['metadata' => ['talk_type' => ['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'testimony']]]]);
        $this->resolver->reviewComposition($log->fresh(), [$reading->id, $sermon->id], $this->resolver->compose($log->fresh())['input_identity'], 1);
        $talk->update(['metadata' => ['talk_type' => ['proposed' => 'partner_update', 'reviewed' => ['value' => 'testimony']]]]);

        $this->assertSame('operator_review', $this->resolver->compose($log->fresh())['selection_source']);
    }

    /** The renewed 1148 answer selects seven parts and excludes both intervening readings. */
    #[Test]
    public function a_renewed_seven_part_legacy_selection_survives_new_ids_and_descriptions(): void
    {
        Storage::fake('local');
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4000]);
        $sermon = $this->sermon($log, 1, 688.029, 1721.5);
        $this->reading($log, 2, 1965.24, 2159.71, reference: 'Genesis 44:18-34');
        $this->section($log, ServiceSectionType::Song, 3, 2161.17, 2393.33);
        $parts = [$sermon];
        $evidence = 'Part of the main sermon, preached around an intervening item; the draw typed it a second sermon section, so the parts are joined (D21).';
        foreach ([[2393.34, 2395.28], [2395.28, 3166.41], [3166.41, 3168.2], [3382.61, 3400.03], [3400.03, 3538.96], [3538.96, 3625.0]] as $index => [$start, $end]) {
            $part = $this->section($log, ServiceSectionType::Other, $index + 4, $start, $end);
            $part->update(['metadata' => ['ai_notes' => [$evidence]]]);
            $parts[] = $part;
        }
        $this->reading($log, 10, 3168.2, 3382.61, reference: 'Revelation 5');
        $selection = array_map(static fn (ServiceSection $part): int => $part->id, $parts);
        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $this->makeLegacyReview($log);
        $this->resolver->bankLegacyReview($log->fresh());
        $before = $this->resolver->resolve($log->fresh());
        $this->assertCount(3, $before['segments']);

        $replacements = $this->replaceSectionIds($log);
        foreach ($replacements as $replacement) {
            $replacement->update([
                'title' => 'A fresh title for the same section',
                'source_segment_ids' => [$replacement->id],
                'metadata' => [...$replacement->metadata->toArray(), 'ai_notes' => [...($replacement->metadata->raw['ai_notes'] ?? []), 'A fresh descriptive note.']],
            ]);
        }
        $after = $this->resolver->resolve($log->fresh());

        $this->assertSame('operator_review', $after['metadata']['selection_source']);
        $this->assertSame(array_map(fn (int $id): int => $replacements[$id]->id, $selection), $after['metadata']['selected_section_ids']);
        $this->assertCount(7, $after['metadata']['selected_section_ids']);
        $this->assertSame($before['segments'], $after['segments']);
    }

    /** The renewed 1197 answer takes Matthew 2:1–12, excluding the earlier subset reading. */
    #[Test]
    public function a_renewed_reading_choice_survives_new_ids_and_descriptions(): void
    {
        Storage::fake('local');
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4300]);
        $this->reading($log, 1, 235, 281.006, reference: 'Matthew 2:10-12');
        $reading = $this->reading($log, 2, 1432.95, 1544.62, reference: 'Matthew 2:1-12');
        $this->section($log, ServiceSectionType::Prayer, 3, 1546.2, 1930.34);
        $this->section($log, ServiceSectionType::Song, 4, 1933.42, 2215.72);
        $sermon = $this->sermon($log, 5, 2219.15, 3955, 'Matthew 2:1-12');
        $selection = [$reading->id, $sermon->id];
        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $this->makeLegacyReview($log);
        $this->resolver->bankLegacyReview($log->fresh());
        $before = $this->resolver->resolve($log->fresh());

        $replacements = $this->replaceSectionIds($log);
        foreach ($replacements as $replacement) {
            $replacement->update([
                'title' => 'A fresh title for the same section',
                'source_segment_ids' => [$replacement->id],
                'metadata' => [...$replacement->metadata->toArray(), 'ai_notes' => ['A fresh description of the same content.']],
            ]);
        }
        $after = $this->resolver->resolve($log->fresh());

        $this->assertSame('operator_review', $after['metadata']['selection_source']);
        $this->assertSame(array_map(fn (int $id): int => $replacements[$id]->id, $selection), $after['metadata']['selected_section_ids']);
        $this->assertSame($before['segments'], $after['segments']);
    }

    #[Test]
    public function replacement_ids_do_not_reorder_the_identity_of_sections_starting_together(): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->sole();
        $this->section($log, ServiceSectionType::Other, 4, 100, 150);
        $this->resolver->reviewComposition($log->fresh(), [$reading->id, $sermon->id], $this->resolver->compose($log->fresh())['input_identity'], 1);
        $before = $this->resolver->resolve($log->fresh());

        $this->replaceSectionIds($log, reverse: true);
        $after = $this->resolver->resolve($log->fresh());

        $this->assertSame('operator_review', $after['metadata']['selection_source']);
        $this->assertSame($before['segments'], $after['segments']);
    }

    #[Test]
    #[TestWith(['identity_version', 99])]
    #[TestWith(['identity_version', null])]
    #[TestWith(['selected_sections', []])]
    #[TestWith(['semantic_input_identity', 'stale'])]
    public function an_incomplete_or_unknown_review_format_fails_closed(string $key, mixed $value): void
    {
        Storage::fake('local');
        [$log] = $this->reviewedReadingSelection();
        $log->writeProcessingMetadata(static function (array $metadata) use ($key, $value): array {
            $metadata['sermon_composition_review'][$key] = $value;

            return $metadata;
        });

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    public function a_review_never_keeps_reused_ids_that_now_name_dropout_fragments(): void
    {
        Storage::fake('local');
        [$log] = $this->reviewedReadingSelection();
        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->sole();
        $sermon->update(['start_time' => 1198, 'duration' => 2]);
        $this->section($log, ServiceSectionType::Other, 4, 500, 1198);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_reviewed_question_whose_label_contains_a_section_id_survives_replacement_ids(bool $legacy): void
    {
        Storage::fake('local');
        $log = $this->logWithSermon(500, 1200);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $log->putServiceTranscriptPath('temp/reading-handover.json');
        Storage::disk('local')->put('temp/reading-handover.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 120, 'end' => 122, 'text' => 'Let us pray.'],
        ], 2000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $composition = $this->resolver->compose($log);
        $this->assertContains('sermon_reading_contains_prayer_handover', array_column($composition['risks'], 'kind'));
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], 1);
        if ($legacy) {
            $oldReview = $this->makeLegacyReview($log);
            $this->resolver->bankLegacyReview($log->fresh());
            $this->assertSame($oldReview['answered_risks'], $log->fresh()->processing_metadata->raw['sermon_composition_review']['answered_risks']);
        }

        $this->replaceSectionIds($log);
        $composition = $this->resolver->compose($log->fresh());

        $this->assertSame('operator_review', $composition['selection_source']);
        $this->assertFalse($composition['requires_review']);
        $this->assertContains('sermon_reading_contains_prayer_handover', array_column($composition['answered_risks'], 'kind'));
    }

    #[Test]
    public function changed_section_type_invalidates_a_reviewed_selection(): void
    {
        Storage::fake('local');
        [$log, $reading] = $this->reviewedReadingSelection();
        $reading->update(['section_type' => ServiceSectionType::Other]);

        $this->assertSame('rules', $this->resolver->compose($log->fresh())['selection_source']);
    }

    /**
     * An approval answers the risks it was shown. A sung span found later, with no section bound,
     * transcript or timeline changed, is a new question: the input identity does not cover the
     * flag, so the old approval must not silently authorise a cut that carries a hymn.
     */
    #[Test]
    public function an_approval_does_not_answer_a_sung_span_raised_after_it(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $composition = $this->resolver->compose($log);
        $this->assertSame(['sermon_reading_membership_unresolved'], array_column($composition['risks'], 'kind'));
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $this->assertFalse($this->resolver->resolve($log->fresh())['metadata']['requires_review']);

        $sermon->refresh();
        $sermon->update(['metadata' => [...$sermon->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_SERMON_CONTAINS_SUNG_SPAN]]]);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame($composition['input_identity'], $plan['metadata']['input_identity']);
        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame(['sermon_contains_sung_span'], array_column($plan['metadata']['risks'], 'kind'));
        $this->assertSame([$reading->id, $sermon->id], $plan['metadata']['selected_section_ids'], 'The answered reading choice still stands.');

        $this->resolver->reviewComposition($log->fresh(), [$reading->id, $sermon->id], $plan['metadata']['input_identity'], 1);

        $this->assertFalse($this->resolver->resolve($log->fresh())['metadata']['requires_review']);
    }

    /** A flag that raises no composition risk leaves the approval standing. */
    #[Test]
    public function an_unrelated_flag_does_not_reopen_an_approval(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $reading = $this->reading($log, 3, 100, 200);
        $composition = $this->resolver->compose($log);
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);

        $sermon->refresh();
        $sermon->update(['metadata' => [...$sermon->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]]]);

        $this->assertFalse($this->resolver->compose($log->fresh())['requires_review']);
    }

    /**
     * Run 1240's shape (F04): Job 36 is read, the congregation prays, Job 37 is read, and the
     * sermon expounds both. Neither reading holds the whole passage, but together they read all
     * of it (operator's 1250 ruling, 2026-10-07): both are the sermon's, each cut on its own,
     * never the prayer between them.
     */
    #[Test]
    public function two_readings_separated_by_a_prayer_that_together_cover_the_passage_are_both_cut_without_the_prayer(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4000]);
        $job36 = $this->reading($log, 1, 1065.72, 1274.72, reference: 'Job 36');
        $prayer = $this->section($log, ServiceSectionType::Prayer, 2, 1280.72, 1466.72);
        $job37 = $this->reading($log, 3, 1488.72, 1700.0, reference: 'Job 37');
        $sermon = $this->sermon($log, 4, 1720.0, 3500.0, 'Job 36-37');
        $this->section($log, ServiceSectionType::Song, 5, 3510.0, 3700.0);

        $composition = $this->resolver->compose($log);

        $this->assertSame([], $composition['risks']);
        $this->assertSame([$job36->id, $job37->id, $sermon->id], $composition['selected_section_ids']);

        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertNotContains($prayer->id, $plan['metadata']['selected_section_ids']);
        $spans = array_map(fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']);
        $this->assertSame([[1065.72, 1274.72], [1488.72, 1700.0], [1720.0, 3500.0]], $spans);
        foreach ($spans as [$start, $end]) {
            $this->assertTrue($end <= $prayer->start_time || $start >= $prayer->end_time, 'No span reaches into the prayer.');
        }
    }

    /**
     * Run 1300 (operator, 2026-10-18): Deuteronomy 23, Matthew 5 and Matthew 23 are read back to
     * back, and the detector let the first two overlap by 2.3 s. Overlapping sections are benign; the
     * readings play through as one stretch, the earlier ending where the later begins.
     */
    #[Test]
    public function readings_that_overlap_at_their_seam_are_cut_through_without_losing_or_repeating_audio(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $deuteronomy = $this->reading($log, 13, 1710.1, 1779.5, reference: 'Deuteronomy 23:21-23');
        $matthewFive = $this->reading($log, 14, 1777.2, 1834.2, reference: 'Matthew 5:33-37');
        $matthewTwentyThree = $this->reading($log, 15, 1834.2, 1918.2, reference: 'Matthew 23:16-22');
        $this->section($log, ServiceSectionType::Song, 16, 1924.2, 2095.0);
        $sermon = $this->sermon($log, 17, 2105.2, 3862.2, 'Matthew 5:33-37');
        $selection = [$deuteronomy->id, $matthewFive->id, $matthewTwentyThree->id, $sermon->id];

        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame($selection, $plan['metadata']['selected_section_ids']);
        $this->assertFalse($plan['metadata']['requires_review']);
        $spans = array_map(fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']);
        $this->assertSame([[1710.1, 1777.2], [1777.2, 1834.2], [1834.2, 1918.2], [2105.2, 3862.2]], $spans);
    }

    #[Test]
    public function a_single_matching_reading_crossing_the_sermon_start_is_cut_once_without_review(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $reading = $this->reading($log, 1, 100, 205, reference: 'Philippians 1:27-2:8');
        $sermon = $this->sermon($log, 2, 202, 800, 'Philippians 2:1-8');
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log);

        $this->assertSame([$reading->id, $sermon->id], $plan['metadata']['selected_section_ids']);
        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertSame([[100.0, 202.0], [202.0, 800.0]], array_map(
            static fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']));

        $reading->update(['end_time' => 400, 'duration' => 300]);
        $this->assertTrue($this->resolver->compose($log)['requires_review']);
    }

    #[Test]
    public function a_later_full_reading_supersedes_an_opening_excerpt_before_a_song(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $this->reading($log, 1, 100, 150, reference: 'John 8:12');
        $song = $this->section($log, ServiceSectionType::Song, 2, 160, 280);
        $reading = $this->reading($log, 3, 300, 450, reference: 'John 8:12-20');
        $this->section($log, ServiceSectionType::Song, 4, 460, 650);
        $sermon = $this->sermon($log, 5, 660, 1500, 'John 8:12');

        $plan = $this->resolver->compose($log);
        $this->assertSame([$reading->id, $sermon->id], $plan['selected_section_ids']);
        $this->assertFalse($plan['requires_review']);

        $song->update(['section_type' => ServiceSectionType::Prayer]);
        $this->assertTrue($this->resolver->compose($log)['requires_review']);
    }

    #[Test]
    public function the_preacher_can_link_a_thematic_sermon_to_the_only_reading(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $reading = $this->reading($log, 1, 100, 200, reference: 'Matthew 2:13-23');
        $this->section($log, ServiceSectionType::Song, 2, 210, 400);
        $sermon = $this->sermon($log, 3, 410, 1600);
        $candidate = ChurchServiceTranscript::fromCues([
            ['start' => 410, 'end' => 416, 'text' => 'That passage that we read gives you a taste of what is coming.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertTrue($this->resolver->compose($log)['requires_review']);
        $this->assertSame([$reading->id, $sermon->id], $this->resolver->compose($log, $candidate)['selected_section_ids']);
    }

    #[Test]
    public function an_announced_main_reading_directly_before_the_sermon_is_not_an_ambiguous_fragment(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $this->reading($log, 1, 50, 140, reference: 'Luke 1:46-55');
        $this->section($log, ServiceSectionType::Other, 2, 150, 350);
        $reading = $this->reading($log, 3, 350, 440);
        $sermon = $this->sermon($log, 4, 440, 1600);
        $candidate = ChurchServiceTranscript::fromCues([
            ['start' => 350, 'end' => 352, 'text' => "Let's hear the main reading for today."],
            ['start' => 352, 'end' => 355, 'text' => 'This reading is taken from Philippians chapter two.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertTrue($this->resolver->compose($log)['requires_review']);
        $this->assertSame([$reading->id, $sermon->id], $this->resolver->compose($log, $candidate)['selected_section_ids']);
    }

    /**
     * Run 1287 (operator, 2026-10-21): Matthew 6:19-24 runs 3.67 s into the sermon on it. Asked
     * whether it belongs, the operator includes it; it ends where the sermon begins, as at a seam.
     */
    #[Test]
    public function a_reading_overlapping_the_sermons_start_can_be_reviewed_into_it(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $this->reading($log, 1, 300.0, 360.0, reference: 'Revelation 15');
        $reading = $this->reading($log, 2, 1873.02, 1982.3, reference: 'Matthew 6:19-24');
        $sermon = $this->sermon($log, 3, 1978.63, 3461.42, 'Matthew 6:19-24');
        $this->section($log, ServiceSectionType::Song, 4, 3461.42, 3681.0);
        $selection = [$reading->id, $sermon->id];

        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame($selection, $plan['metadata']['selected_section_ids']);
        $this->assertFalse($plan['metadata']['requires_review']);
        $spans = array_map(fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']);
        $this->assertSame([[1873.02, 1978.63], [1978.63, 3461.42]], $spans);
    }

    /**
     * Run 1288 (operator, 2026-10-21, R12): Luke 5:33-39, a 28-s "Matthew 6:1" and Matthew 6:16-18
     * are read before the sermon on them. The short reading is flagged as a possible fragment; the
     * operator's composition review takes it into the sermon, which answers that question.
     */
    #[Test]
    public function a_reviewed_composition_answers_its_members_micro_section_flag(): void
    {
        [$log, $selection] = $this->runWithMicroReading();

        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame($selection, $plan['metadata']['selected_section_ids']);
        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertNull($plan['metadata']['reason']);
    }

    /** Without the operator's review the short reading's own question still stands. */
    #[Test]
    public function a_micro_section_chosen_by_the_rules_still_asks_for_review(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $short = $this->reading($log, 1, 1604.52, 1632.46, reference: 'Matthew 6:16-18');
        $short->update(['needs_manual_review' => true, 'metadata' => [...$short->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION]]]);
        $sermon = $this->sermon($log, 2, 1640.0, 3775.0, 'Matthew 6:16-18');

        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame('rules', $plan['metadata']['selection_source']);
        $this->assertSame([$short->id, $sermon->id], $plan['metadata']['selected_section_ids']);
        $this->assertTrue($plan['metadata']['requires_review']);
    }

    /** The review answers membership, not a flag that disputes where the member's own cut falls. */
    #[Test]
    public function a_reviewed_composition_does_not_answer_a_members_boundary_risk(): void
    {
        [$log, $selection, $short] = $this->runWithMicroReading();
        $short->update(['metadata' => [...$short->metadata->toArray(), 'review_flags' => [
            ServiceStructureValidator::FLAG_MICRO_SECTION, ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK,
        ]]]);

        $this->resolver->reviewComposition($log, $selection, $this->resolver->compose($log)['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertTrue($plan['metadata']['requires_review']);
    }

    /** A section wholly inside another selected one would lose the outer section's tail, so it is still refused. */
    #[Test]
    public function a_selected_section_contained_in_another_is_still_refused(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $outer = $this->reading($log, 1, 1700.0, 1900.0, reference: 'Matthew 5:33-37');
        $inner = $this->reading($log, 2, 1750.0, 1800.0, reference: 'Matthew 5:33');
        $sermon = $this->sermon($log, 3, 2105.2, 3862.2, 'Matthew 5:33-37');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nested');

        $this->resolver->reviewComposition($log, [$outer->id, $inner->id, $sermon->id], $this->resolver->compose($log)['input_identity'], 1);
    }

    /**
     * Run 1250 (operator, 2026-10-07): Job 29, a song, Job 30, a prayer, Job 31, then the sermon
     * on "Job 29-31". The output is the three readings in order and the whole sermon; the song,
     * its introduction and the prayer stay out. An unrelated call to worship is not asked about.
     */
    #[Test]
    public function readings_covering_the_preached_passage_around_a_song_and_a_prayer_are_all_cut_with_the_sermon(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $this->reading($log, 1, 300.0, 360.0, reference: 'Psalm 95:1-7');
        $job29 = $this->reading($log, 2, 1348.6, 1519.0, reference: 'Job 29:1-25');
        $introduction = $this->section($log, ServiceSectionType::Other, 3, 1527.7, 1565.5);
        $song = $this->section($log, ServiceSectionType::Song, 4, 1565.5, 1734.7);
        $job30 = $this->reading($log, 5, 1735.7, 1958.8, reference: 'Job 30:1-31');
        $prayer = $this->section($log, ServiceSectionType::Prayer, 6, 1964.6, 2142.4);
        $job31 = $this->reading($log, 7, 2182.6, 2448.5, reference: 'Job 31:1-40');
        $sermon = $this->sermon($log, 8, 2454.1, 4310.4, 'Job 29-31');
        $this->section($log, ServiceSectionType::Song, 9, 4332.4, 4475.5);

        $composition = $this->resolver->compose($log);

        $this->assertSame([], $composition['risks']);
        $this->assertSame([$job29->id, $job30->id, $job31->id, $sermon->id], $composition['selected_section_ids']);
        $this->assertSame($job29->id, $composition['bible_section_id']);

        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame('concat_spans', $plan['mode']);
        // Job 31 runs 5.6 s before the sermon with nothing between: one stretch (amended D1).
        $this->assertSame([[1348.6, 1519.0], [1735.7, 1958.8], [2182.6, 2454.1], [2454.1, 4310.4]],
            array_map(fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']));
        foreach ([$introduction, $song, $prayer] as $excluded) {
            $this->assertNotContains($excluded->id, $plan['metadata']['selected_section_ids']);
        }
    }

    /**
     * Run 1270: "I'm going to read chapter 11 and chapter 12 now", then a prayer, Job 13 and 14, a
     * song and the sermon on Job 12:1-14:22. The passage takes Job 12; Job 11, read with it, goes
     * with it (post-round audit class scan, 2026-10-23), or the cut opens mid-reading.
     */
    #[Test]
    public function a_reading_read_with_one_the_passage_selects_is_cut_with_it(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4400]);
        $this->section($log, ServiceSectionType::Song, 1, 1110.8, 1270.0);
        $job11 = $this->reading($log, 2, 1273.9, 1436.5, reference: 'Job 11:1-20');
        $job12 = $this->reading($log, 3, 1436.5, 1575.1, reference: 'Job 12:1-25');
        $this->section($log, ServiceSectionType::Prayer, 4, 1577.1, 1981.8);
        $job13 = $this->reading($log, 5, 1983.3, 2149.0, reference: 'Job 13:1-28');
        $job14 = $this->reading($log, 6, 2149.8, 2289.5, reference: 'Job 14:1-22');
        $this->section($log, ServiceSectionType::Song, 7, 2291.9, 2405.0);
        $sermon = $this->sermon($log, 8, 2417.9, 4280.2, 'Job 12:1-14:22');

        $composition = $this->resolver->compose($log);

        $this->assertSame([], $composition['risks']);
        $this->assertSame([$job11->id, $job12->id, $job13->id, $job14->id, $sermon->id], $composition['selected_section_ids']);
        $this->assertSame($job11->id, $composition['bible_section_id']);
    }

    /**
     * Run 1302: Deuteronomy 24, Matthew 5:31-32 and Matthew 19 read back to back, two songs, then
     * the sermon on Matthew 5:31-32. The passage takes the middle reading; the readings either side
     * of it go with it, and the prayer before them stays out.
     */
    #[Test]
    public function the_readings_either_side_of_a_passage_reading_are_cut_with_it(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4400]);
        $this->section($log, ServiceSectionType::Prayer, 1, 1193.0, 1521.0);
        $deuteronomy = $this->reading($log, 2, 1558.0, 1623.0, reference: 'Deuteronomy 24:1-4');
        $matthew5 = $this->reading($log, 3, 1626.0, 1661.0, reference: 'Matthew 5:31-32');
        $matthew19 = $this->reading($log, 4, 1663.0, 1782.0, reference: 'Matthew 19:1-12');
        $this->section($log, ServiceSectionType::Song, 5, 1802.0, 1969.0);
        $this->section($log, ServiceSectionType::Other, 6, 1969.0, 1977.0);
        $this->section($log, ServiceSectionType::Song, 7, 1977.0, 2170.0);
        $sermon = $this->sermon($log, 8, 2171.0, 4079.0, 'Matthew 5:31-32');

        $composition = $this->resolver->compose($log);

        $this->assertSame([], $composition['risks']);
        $this->assertSame([$deuteronomy->id, $matthew5->id, $matthew19->id, $sermon->id], $composition['selected_section_ids']);
    }

    /**
     * Run 32789, Remembrance Sunday (operator, 25 December): Philippians 4 ended the two minutes'
     * silence and Ephesians 2 was read next, for the sermon. A second reading is cut with the sermon
     * only if the sermon refers to it, whatever stood between the readings and the sermon.
     */
    #[Test]
    #[DataProvider('sermonsAfterTwoReadings')]
    public function a_second_reading_is_cut_with_the_sermon_only_if_the_sermon_refers_to_it(ServiceSectionType $between, string $said, bool $used): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1870.0, 'end' => 1880.0, 'text' => 'And the peace of God, which transcends all understanding, will guard your hearts.'],
            ['start' => 1918.4, 'end' => 1922.7, 'text' => "Our Bible reading for this morning is from Paul's letter to the Ephesians, chapter 2."],
            ['start' => 2210.0, 'end' => 2220.0, 'text' => $said],
        ]);
        $this->section($log, ServiceSectionType::Other, 1, 1742.4, 1862.3);
        $philippians = $this->reading($log, 2, 1862.4, 1903.9, reference: 'Philippians 4:4-7');
        $ephesians = $this->reading($log, 3, 1918.3, 2129.1, reference: 'Ephesians 2:1-22');
        $this->section($log, $between, 4, 2130.0, 2200.0);
        $sermon = $this->sermon($log, 5, 2205.0, 4000.0, 'Ephesians 2:11-13');

        $composition = $this->resolver->compose($log);

        $this->assertSame([], $composition['risks']);
        $this->assertSame($used ? [$philippians->id, $ephesians->id, $sermon->id] : [$ephesians->id, $sermon->id], $composition['selected_section_ids']);
    }

    /** @return array<string, array{0: ServiceSectionType, 1: string, 2: bool}> */
    public static function sermonsAfterTwoReadings(): array
    {
        $unused = 'Paul tells these Gentiles to remember that they were once far away.';
        $quoted = 'We heard of the peace of God, which transcends all understanding, and here is how it was made.';

        return [
            'not referred to, a song between' => [ServiceSectionType::Song, $unused, false],
            'not referred to, a short notice between' => [ServiceSectionType::Other, $unused, false],
            'quoted, a song between' => [ServiceSectionType::Song, $quoted, true],
            'quoted, a short notice between' => [ServiceSectionType::Other, $quoted, true],
        ];
    }

    /** A carol service's lessons stay lessons: its passage reading is cut alone (960). */
    #[Test]
    public function a_carol_services_passage_reading_does_not_take_the_other_lessons(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4000,
            'church_service_id' => ChurchService::factory()->create(['date' => '2022-12-11'])->id]);
        $this->reading($log, 1, 800.0, 900.0, reference: 'Isaiah 9:1-7');
        $this->reading($log, 2, 905.0, 1000.0, reference: 'Luke 1:39-56');
        $matthew = $this->reading($log, 3, 1005.0, 1100.0, reference: 'Matthew 1:18-25');
        $this->reading($log, 4, 1105.0, 1200.0, reference: 'Luke 2:1-20');
        $sermon = $this->sermon($log, 5, 1210.0, 2000.0, 'Matthew 1:23');

        $this->assertSame([$matthew->id, $sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    /**
     * A reading running into the sermon is already partly in its cut: selecting it would cut the
     * overlap twice. It is asked about, never cut a second time; one wholly inside the sermon (a
     * passage the preacher re-reads) is part of the sermon's own span and not a candidate.
     */
    #[Test]
    public function readings_already_inside_the_sermon_span_are_not_cut_again(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $job29 = $this->reading($log, 1, 1348.6, 1519.0, reference: 'Job 29:1-25');
        $job30 = $this->reading($log, 2, 1735.7, 1958.8, reference: 'Job 30:1-31');
        $job31 = $this->reading($log, 3, 2182.6, 2448.5, reference: 'Job 31:1-40');
        $sermon = $this->sermon($log, 4, 2454.1, 4310.4, 'Job 29-31');
        $this->reading($log, 5, 3070.4, 3122.8, reference: 'Job 30:24-31');

        $this->assertSame([$job29->id, $job30->id, $job31->id, $sermon->id], $this->resolver->compose($log)['selected_section_ids']);

        $job31->update(['end_time' => 2500.0, 'duration' => 2500.0 - 2182.6]);
        $straddling = $this->resolver->compose($log->fresh());

        $this->assertSame([$sermon->id], $straddling['selected_section_ids']);
        $this->assertSame(['sermon_reading_membership_unresolved'], array_column($straddling['risks'], 'kind'));
    }

    /**
     * I2, run 1240's stored structure: detection merged F04's two readings, so one reading
     * "Job 36-37" holds Job 36, the leader's "Let's pray", the prayer and Job 37. The reference
     * selects it and nothing looks inside, so the prayer is cut into the sermon unasked. The
     * handover asks; the words never change which sections are selected.
     */
    #[Test]
    public function a_selected_reading_holding_a_prayer_handover_asks_without_changing_the_selection(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1062.7, 'end' => 1068.0, 'text' => 'Job chapter 36.'],
            ['start' => 1268.0, 'end' => 1274.7, 'text' => "We're going to pray and then we'll come back and read chapter 37."],
            ['start' => 1274.7, 'end' => 1276.0, 'text' => "Let's pray."],
            ['start' => 1280.0, 'end' => 1460.0, 'text' => 'Heavenly Father, we come to you.'],
            ['start' => 1488.7, 'end' => 1495.0, 'text' => 'Job chapter 37.'],
        ]);
        $reading = $this->reading($log, 1, 1062.7, 1638.8, reference: 'Job 36-37');
        $sermon = $this->sermon($log, 2, 1720.0, 3500.0, 'Job 36-37');
        $this->section($log, ServiceSectionType::Song, 3, 3510.0, 3700.0);

        $composition = $this->resolver->compose($log);

        $this->assertSame(['sermon_reading_contains_prayer_handover'], array_column($composition['risks'], 'kind'));
        $this->assertStringContainsString('1274.700', $composition['risks'][0]['detail']);
        $this->assertTrue($composition['requires_review']);
        $this->assertSame([$reading->id, $sermon->id], $composition['selected_section_ids']);

        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $composition['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);

        $this->assertFalse($this->resolver->resolve($log->fresh())['metadata']['requires_review']);
    }

    /**
     * Run 1197's shape: the reading section ran on through "Let's bow our heads again in prayer
     * together" and 38 s of the prayer after Matthew 2:12.
     */
    #[Test]
    public function a_reading_running_on_into_the_prayer_it_hands_over_to_asks(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1540.8, 'end' => 1544.6, 'text' => 'They returned to their country by another route.'],
            ['start' => 1546.2, 'end' => 1548.8, 'text' => "Let's bow our heads again in prayer together."],
            ['start' => 1557.4, 'end' => 1584.3, 'text' => 'Our gracious and loving God, we thank you. Amen.'],
        ]);
        $this->reading($log, 1, 1432.0, 1583.85, reference: 'Matthew 2:1-12');
        $this->section($log, ServiceSectionType::Prayer, 2, 1586.99, 1929.88);
        $this->sermon($log, 3, 2000.0, 3500.0, 'Matthew 2:1-12');
        $this->section($log, ServiceSectionType::Song, 4, 3510.0, 3700.0);

        $this->assertSame(['sermon_reading_contains_prayer_handover'], array_column($this->resolver->compose($log)['risks'], 'kind'));
    }

    /**
     * Handing over to the prayer that follows the reading is the ordinary shape; so is a reading
     * the sermon does not take.
     */
    #[Test]
    public function a_handover_closing_the_reading_or_inside_an_unselected_reading_asks_nothing(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 400.0, 'end' => 402.0, 'text' => 'Let us pray.'],
            ['start' => 1630.0, 'end' => 1632.0, 'text' => "Let's pray."],
        ]);
        $this->reading($log, 1, 300.0, 600.0, reference: 'Psalm 23');
        $this->reading($log, 2, 1062.7, 1638.8, reference: 'Job 36-37');
        $this->section($log, ServiceSectionType::Prayer, 3, 1638.8, 1700.0);
        $this->sermon($log, 4, 1720.0, 3500.0, 'Job 36-37');
        $this->section($log, ServiceSectionType::Song, 5, 3510.0, 3700.0);

        $this->assertSame([], $this->resolver->compose($log)['risks']);
    }

    /**
     * S6 (I3's counterexample): a reviewed composition is bound to what the sermon's plan
     * depends on — its parts, the readings before it, everything from the first of those to
     * the song after it — so editing the opening song keeps the operator's selection, while
     * moving the prayer the plan could select still asks again.
     */
    #[Test]
    public function a_reviewed_selection_survives_an_edit_outside_the_plans_dependencies(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $opening = $this->section($log, ServiceSectionType::Song, 0, 10, 60);
        $reading = $this->reading($log, 3, 100, 200);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 4, 1210, 1250);
        $this->section($log, ServiceSectionType::Song, 5, 1300, 1500);
        $composition = $this->resolver->compose($log);
        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id, $prayer->id], $composition['input_identity'], 1);

        $opening->update(['start_time' => 20, 'end_time' => 75, 'duration' => 55]);
        $kept = $this->resolver->resolve($log->fresh());

        $this->assertFalse($kept['metadata']['requires_review']);
        $this->assertSame([$reading->id, $sermon->id, $prayer->id], $kept['metadata']['selected_section_ids']);

        $prayer->update(['start_time' => 1215, 'duration' => 35]);
        $asked = $this->resolver->resolve($log->fresh());

        $this->assertTrue($asked['metadata']['requires_review']);
    }

    /**
     * S6, run 964: a composition stored under an earlier membership rule kept its identity
     * when the rule changed, so its cut left out the reading the current rule includes. The
     * plan is composed afresh when it is resolved; only the operator's review is kept.
     */
    #[Test]
    public function a_composition_stored_under_an_earlier_rule_is_not_served(): void
    {
        $log = $this->logWithSermon(2069.1, 3724.18);
        $sermon = $log->serviceSections()->sole();
        $sermon->update(['metadata' => ['confidence_level' => 'high', 'sermon_reference' => 'Matthew 5:13-16']]);
        $reading = $this->reading($log, 1, 1683.99, 1818.86, reference: 'Matthew 5:13-16; John 8:12-18');
        $this->resolver->persistComposition($log);
        $log->writeProcessingMetadata(static function (array $metadata) use ($sermon): array {
            $metadata['sermon_composition'] = [...$metadata['sermon_composition'], 'selected_section_ids' => [$sermon->id], 'bible_section_id' => null];

            return $metadata;
        });

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([$reading->id, $sermon->id], $plan['metadata']['selected_section_ids']);
    }

    /** Overlap is benign (2026-09-03): a sermon continuation that overlaps its sermon joins it in one span. */
    #[Test]
    public function a_sermon_continuation_overlapping_its_sermon_joins_it_in_one_span(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $sermon = $log->serviceSections()->sole();
        $this->section($log, ServiceSectionType::Other, 3, 1100, 1400)->update(['metadata' => ['sermon_continuation' => ['of_section_id' => $sermon->id, 'evidence' => 'Same sermon continues', 'source' => 'review']]]);
        $this->bankNoWordOutputEdges($log);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([[500.0, 1400.0]], array_map(fn (array $span): array => [$span['start_time'], $span['end_time']], $plan['segments']));
    }

    #[Test]
    public function a_media_version_change_invalidates_a_section_signature(): void
    {
        $section = ServiceSection::factory()->create();
        $before = $section->mediaSignature();
        config(['media-processing.media_processing_version' => (int) config('media-processing.media_processing_version') + 1]);
        $this->assertNotSame($before, $section->mediaSignature());
    }

    #[Test]
    public function uncovered_timed_speech_requires_review_but_silence_and_identified_content_do_not(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        $log = $this->logWithSermon(100, 200);
        $log->update(['duration' => 300, 'audio_timeline_path' => 'temp/timeline.json', 'processing_metadata' => ['service_transcript_path' => 'temp/transcript.json']]);
        $this->section($log, ServiceSectionType::Song, 3, 240, 270);
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 100, 'end' => 200, 'text' => 'Identified sermon.'],
            ['start' => 205, 'end' => 210, 'text' => 'Words outside the sermon.'],
            ['start' => 245, 'end' => 260, 'text' => 'Identified singing.'],
        ], 300, ChurchServiceTranscript::SOURCE_MOCK);
        Storage::disk('local')->put('temp/transcript.json', json_encode($transcript->toArray(), JSON_THROW_ON_ERROR));
        $timeline = ['model' => 'test', 'model_revision' => '1', 'window_seconds' => 300, 'audio_seconds' => 300,
            'windows' => [['start' => 0, 'end' => 300, 'music' => 0, 'speech' => 0.9]]];
        Storage::disk('local')->put('temp/timeline.json', json_encode($timeline, JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($log);
        // The edge step's K16 answer: the sermon ends where it was detected.
        $this->mock(SermonSongIntroductionCheck::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('join')->andReturn(['song' => null, 'end' => 240.0])
            ->shouldReceive('innerParts')->andReturn([])
            ->shouldReceive('read')->andReturn(['end' => 200.0, 'ties_to_sermon' => false, 'line' => 'Identified sermon.']));
        $composition = $this->resolver->compose($log);
        $this->assertSame([], $composition['risks']);
        $this->assertFalse($composition['requires_review']);
        $this->assertCount(1, $this->resolver->resolve($log)['segments']);

        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->sole();
        $sermon->update(['metadata' => ['sermon_reference' => 'John 3:16']]);
        $reading = $this->section($log, ServiceSectionType::BibleReading, 1, 40, 60);
        $reading->update(['metadata' => ['reading_reference' => 'John 3:16']]);
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 30, 'end' => 35, 'text' => 'Speech before the selected reading.'],
            ['start' => 45, 'end' => 55, 'text' => 'Identified reading.'],
            ['start' => 70, 'end' => 75, 'text' => 'Speech between selected sections.'],
            ['start' => 100, 'end' => 200, 'text' => 'Identified sermon.'],
            ['start' => 205, 'end' => 210, 'text' => 'Speech after the selected sermon.'],
            ['start' => 245, 'end' => 260, 'text' => 'Identified singing.'],
        ], 300, ChurchServiceTranscript::SOURCE_MOCK);
        Storage::disk('local')->put('temp/transcript.json', json_encode($transcript->toArray(), JSON_THROW_ON_ERROR));
        $this->bankNoWordOutputEdges($log);
        $composition = $this->resolver->compose($log);
        $this->assertSame([], $composition['risks']);
        $this->assertFalse($composition['requires_review']);
        $this->assertCount(2, $this->resolver->resolve($log)['segments']);

        $continuation = $this->section($log, ServiceSectionType::Other, 4, 215, 230);
        $continuation->update(['metadata' => ['sermon_continuation' => ['of_section_id' => $sermon->id, 'evidence' => 'Same sermon resumes', 'source' => 'review']]]);
        $composition = $this->resolver->compose($log);
        $this->assertSame(['sermon_uncovered_speech'], array_column($composition['risks'], 'kind'));
        $this->assertTrue($composition['requires_review']);
        $this->assertStringContainsString('205.000–210.000s', $composition['risks'][0]['detail']);

        $this->section($log, ServiceSectionType::Prayer, 2, 200, 215);
        $this->assertFalse($this->resolver->compose($log)['requires_review']);
        $log->serviceSections()->where('section_type', ServiceSectionType::Prayer)->delete();

        $timeline['windows'][0]['speech'] = 0.1;
        Storage::disk('local')->put('temp/timeline.json', json_encode($timeline, JSON_THROW_ON_ERROR));
        $this->assertFalse($this->resolver->compose($log)['requires_review']);
    }

    #[Test]
    public function a_review_cannot_include_a_prayer_after_the_post_sermon_song(): void
    {
        $log = $this->logWithSermon(100, 200);
        $sermon = $log->serviceSections()->sole();
        $this->section($log, ServiceSectionType::Song, 3, 220, 250);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 4, 260, 270);
        $composition = $this->resolver->compose($log);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('before the post-sermon song');
        $this->resolver->reviewComposition($log, [$sermon->id, $prayer->id], $composition['input_identity'], 1);
    }

    /**
     * §1301 on run 1014: "Lo He Comes With Clouds Descending", 290 s of congregational singing
     * typed `other`, sitting between the sermon section and the closing prayer. Because `other`
     * is a trailing type the span absorbs it, so the published sermon media (0–1501 s) contains
     * the hymn — the harm this risk exists to surface.
     *
     * The structure stage says which sections read as sung; only here is it known that the
     * sermon's span swallowed one, because the span does not exist until the plan is resolved.
     */
    #[Test]
    public function it_excludes_an_unselected_sung_item_from_the_sermon(): void
    {
        $log = $this->runWithAbsorbedSection([ServiceStructureValidator::FLAG_SECTION_READS_AS_SUNG]);

        $plan = $this->resolver->resolve($log);

        $this->assertCount(1, $plan['segments']);
        $this->assertSame(1157.0, $plan['segments'][0]['end_time']);

    }

    /**
     * The control. An absorbed closing prayer is the rule working as intended — the sermon's
     * conclusion, not a separate item — so absorbing one on its own raises nothing.
     */
    #[Test]
    public function it_does_not_absorb_an_unrelated_other_section(): void
    {
        $log = $this->runWithAbsorbedSection([]);

        $plan = $this->resolver->resolve($log);

        $this->assertCount(1, $plan['segments']);
        $this->assertSame(1157.0, $plan['segments'][0]['end_time']);

    }

    /**
     * Sermon 885: run 949's closing hymn sits inside sermon §723 itself. The cut would include
     * the hymn, so the composition holds it until an operator answers (the 10-02 rewrite dropped
     * this risk and the sermon cut itself). The bounds stay the identified ones, and the answer
     * is the composition review, which survives re-detection while the plan's inputs are unchanged.
     */
    #[Test]
    public function a_sermon_holding_a_sung_span_is_held_until_its_composition_is_reviewed(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'duration' => 5000.0,
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 2744.0,
            'end_time' => 4827.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => [ServiceStructureValidator::FLAG_SERMON_CONTAINS_SUNG_SPAN],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame($sermon->id, $plan['metadata']['sermon_section_id']);
        $this->assertSame(4827.0, $plan['segments'][0]['end_time']);
        $this->assertSame(['sermon_contains_sung_span'], array_column($plan['metadata']['risks'], 'kind'));
        $this->assertTrue($plan['metadata']['requires_review']);

        $this->resolver->reviewComposition($log, [$sermon->id], $plan['metadata']['input_identity'], 1);

        $this->assertFalse($this->resolver->resolve($log->fresh())['metadata']['requires_review']);
    }

    /**
     * A sermon followed by one trailing `other` section carrying the given review flags.
     *
     * Deliberately a single absorbed section with no order-of-service item behind it, so neither
     * `sermon_boundary_multiple_following_items` nor the independently-attested long tail fires
     * and the risk under test is the only one that can.
     *
     * @param  list<string>  $flags
     */
    private function runWithAbsorbedSection(array $flags): MediaProcessingLog
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 0.0,
            'end_time' => 1157.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'title' => 'Lo He Comes With Clouds Descending',
            'start_time' => 1159.0,
            'end_time' => 1448.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'review_flags' => $flags],
        ]);

        return $log;
    }

    #[Test]
    public function it_prefers_high_confidence_sermon_section_when_bible_section_is_missing(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('single_span', $plan['mode']);
        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);
        $this->assertSame(1200.0, $plan['segments'][0]['end_time']);
    }

    #[Test]
    public function it_accepts_a_sermon_section_whose_only_review_flag_is_a_cross_type_inversion(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // A cross-type OoS inversion questions item alignment, not the sermon's
        // boundaries — it must not push extraction onto the coarser baseline path.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => ['structure_oos_cross_type_inversion'],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);
        $this->assertSame(1200.0, $plan['segments'][0]['end_time']);
    }

    #[Test]
    public function it_accepts_a_sermon_section_flagged_only_for_a_missing_preached_reading(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // A missing preached reading questions what surrounds the sermon, not
        // its boundaries — extraction must not demote to the RMS baseline.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => ['structure_missing_preached_reading'],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);
        $this->assertSame(1200.0, $plan['segments'][0]['end_time']);
    }

    /**
     * Operator ruling 2026-10-13, pattern B: seven evening recordings hold only the sermon, from the
     * preacher's first word to the end, and were held on low confidence for want of a reading to
     * pair with. A sermon the recording opens with has no boundary for that doubt to question.
     */
    #[Test]
    public function a_low_confidence_sermon_the_recording_opens_with_is_cut(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 1677.8]);
        $sermon = $this->section($log, ServiceSectionType::Sermon, 1, 0.0, 1674.9);
        $sermon->update(['needs_manual_review' => true, 'metadata' => ['review_flags' => [
            ServiceStructureValidator::FLAG_LOW_CONFIDENCE, ServiceStructureValidator::FLAG_MISSING_PREACHED_READING,
        ]]]);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertSame([['start_time' => 0.0, 'end_time' => 1674.9]], $plan['segments']);
    }

    /** Later in a service the same doubt questions where the sermon begins: still reviewed. */
    #[Test]
    public function a_low_confidence_sermon_after_other_items_is_still_reviewed(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 3000]);
        $this->section($log, ServiceSectionType::Song, 1, 0.0, 300.0);
        $sermon = $this->section($log, ServiceSectionType::Sermon, 2, 310.0, 2000.0);
        $sermon->update(['needs_manual_review' => true, 'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]]]);

        $this->assertTrue($this->resolver->resolve($log->fresh())['metadata']['requires_review']);
    }

    /**
     * Operator 2026-11-27, amending K11 (pattern D): a sermon is not cut until every part of it is
     * confirmed. A low-confidence reading the composition cuts with the sermon holds it, asked once
     * as the sermon's composition question rather than as a question on the reading (1346's reading
     * dropped its last verse from sermon 1269 under the old exemption).
     */
    #[Test]
    public function a_low_confidence_reading_cut_with_its_sermon_holds_it_as_a_composition_question(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 3000]);
        $reading = $this->reading($log, 1, 100.0, 200.0, reference: 'John 3:1-16');
        $reading->update(['needs_manual_review' => false, 'metadata' => [...$reading->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]]]);
        $this->sermon($log, 2, 210.0, 2000.0, 'John 3:1-16');

        $composition = $this->resolver->compose($log->fresh());
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([$reading->id], array_column(array_filter($composition['risks'], static fn (array $risk): bool => $risk['kind'] === 'sermon_reading_bounds_unconfirmed'), 'section_id'));
        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame('sermon_composition_review', $plan['metadata']['reason']);
    }

    /** The operator's composition review confirms the reading's bounds, and the sermon is cut with it. */
    #[Test]
    public function an_operator_composition_review_confirms_a_low_confidence_reading(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 3000]);
        $reading = $this->reading($log, 1, 100.0, 200.0, reference: 'John 3:1-16');
        $reading->update(['needs_manual_review' => false, 'metadata' => [...$reading->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]]]);
        $sermon = $this->sermon($log, 2, 210.0, 2000.0, 'John 3:1-16');

        $this->resolver->reviewComposition($log, [$reading->id, $sermon->id], $this->resolver->compose($log->fresh())['input_identity'], 1);
        $this->bankNoWordOutputEdges($log);
        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([], $plan['metadata']['risks']);
        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertSame([100.0, 210.0], array_column($plan['segments'], 'start_time'));
    }

    /** A low-confidence reading the sermon does not take raises nothing on the sermon. */
    #[Test]
    public function a_low_confidence_reading_outside_the_composition_does_not_hold_the_sermon(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 3000]);
        $reading = $this->reading($log, 1, 100.0, 200.0, reference: 'Psalm 95:1-7');
        $reading->update(['needs_manual_review' => false, 'metadata' => [...$reading->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]]]);
        $this->section($log, ServiceSectionType::Song, 2, 210.0, 400.0);
        $sermon = $this->sermon($log, 3, 410.0, 2000.0, 'John 3:1-16');

        $composition = $this->resolver->compose($log->fresh());

        $this->assertNotContains($reading->id, $composition['selected_section_ids']);
        $this->assertSame([], $composition['risks']);
    }

    #[Test]
    public function it_parks_a_boundary_question_without_substituting_detector_bounds(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => ['structure_oos_cross_type_inversion', 'structure_low_confidence'],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);

    }

    #[Test]
    public function it_parks_an_unexplained_review_hold_without_substituting_detector_bounds(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // Review was requested by something other than structure flags (e.g. an
        // operator) — stay conservative and fall back to the baseline.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);

    }

    #[Test]
    public function it_keeps_adjacent_reading_and_sermon_as_exact_separate_spans(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading->value,
            'section_order' => 1,
            'start_time' => 300.0,
            'end_time' => 600.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'reading_reference' => 'John 3:1-16'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 2,
            'start_time' => 630.0,
            'end_time' => 2100.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'sermon_reference' => 'John 3:1-16'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertSame([['start_time' => 300.0, 'end_time' => 600.0], ['start_time' => 630.0, 'end_time' => 2100.0]], $plan['segments']);

    }

    /**
     * The forward mirror of the reading pairing: a closing prayer is the sermon's
     * conclusion, and sermon-to-prayer is the boundary the detector places least
     * reliably, so the published span runs through it rather than depending on it.
     */
    #[Test]
    public function it_adds_an_identified_closing_prayer_as_its_own_span(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 3, 2120.0, 2260.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame([['start_time' => 630.0, 'end_time' => 2100.0], ['start_time' => 2120.0, 'end_time' => 2260.0]], $plan['segments']);
        $this->assertSame([$prayer->id], $plan['metadata']['trailing_section_ids']);

    }

    /**
     * Amended D1 (operator, 2026-10-11): the prayer directly before the sermon is part of its media,
     * even with a song between the reading and the prayer (936); 1067's "Let's pray… speak into our
     * minds" was cut out.
     */
    #[Test]
    public function the_prayer_directly_before_the_sermon_is_cut_with_it(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $this->reading($log, 1, 300.0, 600.0, reference: 'John 3:1-16');
        $this->section($log, ServiceSectionType::Song, 2, 610.0, 800.0);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 3, 805.0, 900.0);
        $this->sermon($log, 4, 930.0, 2100.0, 'John 3:1-16');

        $plan = $this->resolver->resolve($log);

        $this->assertContains($prayer->id, $plan['metadata']['selected_section_ids']);
        $this->assertSame([['start_time' => 300.0, 'end_time' => 600.0], ['start_time' => 805.0, 'end_time' => 900.0], ['start_time' => 930.0, 'end_time' => 2100.0]], $plan['segments']);
    }

    #[Test]
    public function a_prayer_with_another_item_before_the_sermon_is_not_cut_with_it(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $prayer = $this->section($log, ServiceSectionType::Prayer, 1, 805.0, 900.0);
        $this->section($log, ServiceSectionType::Notices, 2, 900.0, 960.0);
        $this->sermon($log, 3, 990.0, 2100.0);

        $plan = $this->resolver->resolve($log);

        $this->assertNotContains($prayer->id, $plan['metadata']['selected_section_ids']);
    }

    /**
     * K18 (operator 11-05), run 1074's shape: the preacher's introduction naming the reading's
     * passage, typed `other`, is in the sermon's media with the reading it introduces.
     */
    #[Test]
    public function a_typed_introduction_naming_the_readings_passage_is_cut_with_the_sermon(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 0.0, 'end' => 12.49, 'text' => "I'd like you to turn with me this evening to Luke chapter"],
            ['start' => 12.49, 'end' => 20.44, 'text' => "22. We've been focusing on this chapter on a Sunday morning."],
        ]);
        $introduction = $this->section($log, ServiceSectionType::Other, 1, 0.0, 42.98, 'Introduction to Luke 22');
        $reading = $this->reading($log, 2, 42.98, 165.96, reference: 'Luke 22:7-22');
        $sermon = $this->sermon($log, 3, 165.96, 1054.4);

        $this->assertSame([$introduction->id, $reading->id, $sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    #[Test]
    public function the_preachers_introduction_on_run_1301_is_cut_even_when_the_passage_is_named_later(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1914.96, 'end' => 1920.96, 'text' => 'Good morning.'],
            ['start' => 1920.96, 'end' => 1925.96, 'text' => 'Now some of you might be expecting another sermon on Proverbs.'],
            ['start' => 1925.96, 'end' => 1931.96, 'text' => "When I've had the opportunity to preach over the last couple of years, I've been working my way through the first nine chapters."],
            ['start' => 1931.96, 'end' => 1935.96, 'text' => "But we're leaving Proverbs today and starting a new series."],
            ['start' => 1935.96, 'end' => 1959.96, 'text' => 'I bumped into Simon this week and he said he was looking forward to hearing a sermon illustration featuring our new dog, Bentley.'],
            ['start' => 1964.96, 'end' => 1968.96, 'text' => "Well, we're going to turn to Romans chapter 3"],
        ]);
        $this->section($log, ServiceSectionType::Song, 1, 1744.52, 1907.96);
        $introduction = $this->section($log, ServiceSectionType::Other, 2, 1914.96, 1959.96, 'Sermon introduction');
        $reading = $this->reading($log, 3, 1959.96, 2085.96, reference: 'Romans 3:21-31');
        $sermon = $this->sermon($log, 4, 2088.96, 3188.97, 'Romans 3:21-31');
        $this->bankNoWordOutputEdges($log);

        $plan = $this->resolver->resolve($log);

        $this->assertSame([$introduction->id, $reading->id, $sermon->id], $plan['metadata']['selected_section_ids']);
        $this->assertSame(1914.96, $plan['segments'][0]['start_time']);
    }

    #[Test]
    public function sermon_framing_outside_the_labelled_section_does_not_select_that_section(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 900.0, 'end' => 910.0, 'text' => 'Thank you for coming along to our church meeting last week.'],
            ['start' => 918.0, 'end' => 924.0, 'text' => "I've been preaching on the cross over the past few weeks."],
        ]);
        $this->section($log, ServiceSectionType::Other, 1, 900.0, 915.0, 'Sermon introduction');
        $reading = $this->reading($log, 2, 930.0, 1100.0, reference: 'Acts 17:16-34');
        $sermon = $this->sermon($log, 3, 1100.0, 3000.0);

        $this->assertSame([$reading->id, $sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    /**
     * K18, run 18434's shape: however long the introduction is (219 s), and however late it names
     * the passage ("Paul's letter to the Ephesians").
     */
    #[Test]
    public function a_long_typed_introduction_is_cut_with_the_sermon(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1835.0, 'end' => 1850.0, 'text' => 'The general consensus in the prayer meeting was that it is one more sign of the times.'],
            ['start' => 1854.8, 'end' => 1859.1, 'text' => "We're going to read from Paul's letter to the Ephesians and"],
            ['start' => 1859.1, 'end' => 1860.5, 'text' => 'chapter 1.'],
        ]);
        $this->section($log, ServiceSectionType::Song, 1, 1702.06, 1830.0);
        $introduction = $this->section($log, ServiceSectionType::Other, 2, 1834.86, 2053.07, 'Sermon introduction');
        $reading = $this->reading($log, 3, 2053.07, 2205.83, reference: 'Ephesians 1:1-14');
        $sermon = $this->sermon($log, 4, 2205.83, 4000.0);

        $this->assertSame([$introduction->id, $reading->id, $sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    /**
     * K18, run 1053's shape: the recording opens mid-introduction, after the book was named, and the
     * passage is named by its chapter alone ("chapters 32 and 33").
     */
    #[Test]
    public function an_introduction_naming_the_readings_chapter_is_cut_with_the_sermon(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 0.0, 'end' => 8.0, 'text' => "Verses 1 to 21. I thought that I'd worked it just right,"],
            ['start' => 40.0, 'end' => 46.0, 'text' => 'I was wondering whether I should deal with chapters 32 and 33 as a whole.'],
        ]);
        $reading = $this->reading($log, 1, 67.9, 300.0, reference: 'Genesis 32:1-21');
        $this->sermon($log, 2, 300.0, 2000.0);
        $this->bankNoWordOutputEdges($log);

        $composition = $this->resolver->compose($log);

        $this->assertSame(['reading_section_id' => $reading->id, 'start_time' => 0.0, 'end_time' => 67.9], $composition['introduction']);
        $this->assertSame(0.0, $this->resolver->resolve($log->fresh())['segments'][0]['start_time']);
    }

    /**
     * K18, run 18429's shape: an introduction no section claims, after a song, starts where the
     * song ends (F2: speech after a song belongs to the next item).
     */
    #[Test]
    public function an_unsectioned_introduction_after_a_song_is_cut_with_the_sermon(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1313.83, 'end' => 1317.4, 'text' => 'Luke chapter 18.'],
            ['start' => 1321.9, 'end' => 1326.9, 'text' => "We're making our way slowly through the book of Luke."],
        ]);
        $this->section($log, ServiceSectionType::Song, 1, 1100.0, 1313.83);
        $reading = $this->reading($log, 2, 1347.28, 1500.0, reference: 'Luke 18:35-43');
        $this->sermon($log, 3, 1500.0, 3000.0);
        $this->bankNoWordOutputEdges($log);

        $this->assertSame(['reading_section_id' => $reading->id, 'start_time' => 1313.83, 'end_time' => 1347.28], $this->resolver->compose($log)['introduction']);
        $this->assertSame(1313.83, $this->resolver->resolve($log->fresh())['segments'][0]['start_time']);
    }

    /**
     * Run 1154 (operator 11-06, "A is better"): the hymn's music runs through the stretch, so the
     * introduction is a sentence begun under the song. Taking it would cut hard from the singing into
     * its middle; the reading's start drops the partial sentence and avoids the cut. A song's last
     * note in the stretch's first timeline window is the song ending, not music under the speech.
     */
    #[Test]
    #[TestWith([[1470.0, 1475.0, 1480.0, 1485.0], false])]
    #[TestWith([[1470.0], true])]
    public function an_introduction_with_the_songs_music_running_through_it_is_not_cut_with_the_sermon(array $musicWindows, bool $taken): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1471.32, 'end' => 1490.14, 'text' => 'Praise Him to Jonah and chapter 3'],
        ]);
        $windows = array_map(static fn (int $index): array => [
            'start' => $index * 5.0, 'end' => $index * 5.0 + 5.0,
            'music' => in_array($index * 5.0, $musicWindows, true) ? 0.75 : 0.0, 'speech' => 0.9,
        ], range(0, 999));
        Storage::disk('local')->put('temp/timeline.json', json_encode(['model' => 'test', 'model_revision' => '1', 'window_seconds' => 5,
            'audio_seconds' => 5000, 'windows' => $windows], JSON_THROW_ON_ERROR));
        $log->update(['audio_timeline_path' => 'temp/timeline.json']);
        $this->section($log, ServiceSectionType::Song, 1, 1300.0, 1471.22);
        $reading = $this->reading($log, 2, 1490.14, 1623.4, reference: 'Jonah 3:1-10');
        $this->sermon($log, 3, 1623.4, 3000.0);

        $introduction = $this->resolver->compose($log->fresh())['introduction'];

        $this->assertSame($taken ? ['reading_section_id' => $reading->id, 'start_time' => 1471.22, 'end_time' => 1490.14] : null, $introduction);
    }

    /**
     * T4 / K18's exception, runs 18428 and 1235: a leader handing the reading to someone stays out,
     * even when the reader shares the reading's book's name ("John" before John 3).
     */
    #[Test]
    #[TestWith(['typed'])]
    #[TestWith(['mistitled'])]
    #[TestWith(['unsectioned'])]
    public function a_handover_naming_the_reader_is_not_cut_with_the_sermon(string $shape): void
    {
        $log = $this->logWithTranscript([
            ['start' => 1500.0, 'end' => 1506.0, 'text' => "I'm going to ask John, if you will, to come and do the Bible reading for us."],
            ['start' => 1506.0, 'end' => 1508.0, 'text' => 'Thank you, John.'],
        ]);
        $this->section($log, ServiceSectionType::Prayer, 1, 1300.0, 1495.0);
        if ($shape !== 'unsectioned') {
            $this->section($log, ServiceSectionType::Other, 2, 1495.0, 1510.0, $shape === 'mistitled' ? 'Sermon introduction' : 'Bible reading handover');
        }
        $reading = $this->reading($log, 3, 1510.0, 1700.0, reference: 'John 3:1-16');
        $sermon = $this->sermon($log, 4, 1700.0, 3000.0);

        $composition = $this->resolver->compose($log);

        $this->assertSame([$reading->id, $sermon->id], $composition['selected_section_ids']);
        $this->assertNull($composition['introduction']);
    }

    /** Runs 936 and 975: a song's introduction typed `other` before the reading names no passage, so stays out. */
    #[Test]
    public function a_song_introduction_before_the_reading_is_not_cut_with_the_sermon(): void
    {
        $log = $this->logWithTranscript([
            ['start' => 900.0, 'end' => 910.0, 'text' => "We're going to sing In Christ Alone. It's one of the hymns that has it all."],
        ]);
        $this->section($log, ServiceSectionType::Other, 1, 900.0, 935.9, 'In Christ Alone');
        $reading = $this->reading($log, 2, 935.9, 1100.0, reference: 'Acts 17:16-34');
        $sermon = $this->sermon($log, 3, 1100.0, 3000.0);

        $this->assertSame([$reading->id, $sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    /** Amended D1: a gap between parts holding no other section, up to 15 s, plays straight through (992's 5.2 s jump). */
    #[Test]
    #[DataProvider('silentGaps')]
    public function a_short_gap_holding_no_section_plays_straight_through(float $sermonStart, bool $between, array $expected): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $this->reading($log, 1, 300.0, 600.0, reference: 'John 3:1-16');
        if ($between) {
            $this->section($log, ServiceSectionType::Other, 2, 601.0, 603.0);
        }
        $this->sermon($log, 3, $sermonStart, 2100.0, 'John 3:1-16');

        $plan = $this->resolver->resolve($log);

        $this->assertSame($expected, $plan['segments']);
    }

    public static function silentGaps(): array
    {
        return [
            // The gap plays as the reading's; each part keeps its own sound treatment (Codex review, 2026-10-13).
            '5 s of nothing' => [605.0, false, [['start_time' => 300.0, 'end_time' => 605.0], ['start_time' => 605.0, 'end_time' => 2100.0]]],
            'exactly 15 s' => [615.0, false, [['start_time' => 300.0, 'end_time' => 615.0], ['start_time' => 615.0, 'end_time' => 2100.0]]],
            '16 s is a cut' => [616.0, false, [['start_time' => 300.0, 'end_time' => 600.0], ['start_time' => 616.0, 'end_time' => 2100.0]]],
            'a section in the gap is a cut' => [605.0, true, [['start_time' => 300.0, 'end_time' => 600.0], ['start_time' => 605.0, 'end_time' => 2100.0]]],
        ];
    }

    /** 1136 and 1219: a section ending a fraction of a second past the recording failed the whole cut. */
    #[Test]
    public function a_section_ending_just_past_the_recording_is_cut_to_its_end(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 2100.0]);
        $this->sermon($log, 1, 930.0, 2100.6);

        $plan = $this->resolver->resolve($log);

        $this->assertSame([['start_time' => 930.0, 'end_time' => 2100.0]], $plan['segments']);
    }

    #[Test]
    public function a_section_ending_well_past_the_recording_is_refused(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 2100.0]);
        $this->sermon($log, 1, 930.0, 2102.0);

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve($log);
    }

    #[Test]
    public function it_excludes_the_song_and_the_prayer_after_it(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $this->section($log, ServiceSectionType::Song, 3, 2110.0, 2300.0);
        $this->section($log, ServiceSectionType::Prayer, 4, 2310.0, 2400.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
        $this->assertCount(1, $plan['segments']);

    }

    /**
     * The §4.1b section coverage census: a closing prayer the detector left
     * unsectioned was never published, because the span walked sections only.
     * Seven sermons (1027, 981, 1193, 1299, 1172, 986, 990) lost theirs.
     */
    #[Test]
    public function it_never_extends_into_uncovered_time_before_the_song(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $this->section($log, ServiceSectionType::Song, 3, 2250.0, 2450.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
        $this->assertCount(1, $plan['segments']);

    }

    #[Test]
    public function an_identified_prayer_is_selected_without_a_proximity_rule(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 3, 2400.0, 2500.0);
        $this->section($log, ServiceSectionType::Song, 4, 2530.0, 2700.0);

        $plan = $this->resolver->resolve($log);

        $this->assertCount(2, $plan['segments']);
        $this->assertSame(['start_time' => 2400.0, 'end_time' => 2500.0], $plan['segments'][1]);

    }

    #[Test]
    public function it_refuses_an_unsectioned_extension_that_would_pass_the_sermon_ceiling(): void
    {
        config([
            'media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60,
            'media-processing.section_extraction.enhanced_sermon.max_sermon_duration_seconds' => 1500,
        ]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $this->section($log, ServiceSectionType::Song, 3, 2200.0, 2400.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
    }

    #[Test]
    public function it_excludes_an_unrelated_bridge_without_extending_to_the_song(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $bridge = $this->section($log, ServiceSectionType::Other, 3, 2110.0, 2150.0);
        $this->section($log, ServiceSectionType::Song, 4, 2160.0, 2300.0, title: 'Song introduction');

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
        $this->assertNotContains($bridge->id, $plan['metadata']['selected_section_ids']);

    }

    #[Test]
    public function it_selects_the_immediately_following_prayer_without_absorbing_other_items(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $this->section($log, ServiceSectionType::Prayer, 3, 2120.0, 2160.0);
        $this->section($log, ServiceSectionType::Other, 4, 2170.0, 2220.0);
        $this->section($log, ServiceSectionType::Song, 5, 2230.0, 2400.0);

        $plan = $this->resolver->resolve($log);

        $this->assertCount(2, $plan['segments']);
        $this->assertSame(2160.0, $plan['segments'][1]['end_time']);

    }

    /**
     * A section crossing the sermon end is recorded but raises no review hold.
     * The published span comes from the run-to-the-next-song rule and never
     * consults the overlap, so a reviewer would have no alternative span to
     * choose — and a needless hold pins the run's staged source.
     */
    #[Test]
    public function an_unselected_crossing_section_does_not_change_the_sermon_bounds(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        // Starts 16.9 s before the sermon ends and runs well past it — the #971 shape.
        $crossing = $this->section($log, ServiceSectionType::Song, 3, 2083.1, 2400.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
        $this->assertNotContains($crossing->id, $plan['metadata']['selected_section_ids']);

    }

    /**
     * Duration is never the sole authority for a review hold. A long tail that
     * only this recording attests reads as a long conclusion, so it stays in the
     * sermon automatically however long it runs.
     */
    #[Test]
    public function an_unidentified_tail_is_excluded_regardless_of_duration(): void
    {
        config([
            'media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60,
            'media-processing.section_extraction.enhanced_sermon.long_tail_review_seconds' => 120,
        ]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $tail = $this->section($log, ServiceSectionType::Other, 3, 2110.0, 2350.0, title: 'Long conclusion');
        $tail->churchServiceItem->update(['source' => ChurchServiceItemSource::Livestream->value]);

        // A closing song after the tail must not be mistaken for corroboration:
        // nearly every service has one, so treating it as evidence would make
        // this a duration trigger wearing a corroboration label.
        $this->section($log, ServiceSectionType::Song, 4, 2400.0, 2560.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
        $this->assertNotContains($tail->id, $plan['metadata']['selected_section_ids']);

    }

    /**
     * The same tail, once an order of service or service email attests it as an
     * item of its own, is the non-duration evidence that makes it reviewable.
     */
    #[Test]
    public function an_other_section_is_not_a_prayer_because_another_source_attests_it(): void
    {
        config([
            'media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60,
            'media-processing.section_extraction.enhanced_sermon.long_tail_review_seconds' => 120,
        ]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $tail = $this->section($log, ServiceSectionType::Other, 3, 2110.0, 2350.0, title: 'Closing prayer');
        $tail->churchServiceItem->update(['source' => ChurchServiceItemSource::OpenLp->value]);

        $plan = $this->resolver->resolve($log);

        // Still cut inclusively -- the risk routes a reviewer to it, it does not
        // move the boundary.
        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
        $this->assertNotContains($tail->id, $plan['metadata']['selected_section_ids']);

    }

    #[Test]
    public function it_does_not_extend_across_a_gap_wider_than_the_adjacency_window(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $this->section($log, ServiceSectionType::Prayer, 3, 2400.0, 2500.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
    }

    /**
     * The 2024-07-28 shape: the detector typed the sermon's conclusion `other`
     * after a mid-sermon reading, and the recording is a concatenation with its
     * songs excised, so there is no song to stop at.
     */
    #[Test]
    public function it_excludes_unrelated_readings_and_other_sections_after_the_sermon(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $log = $this->logWithSermon(1896.0, 2690.0);
        $this->section($log, ServiceSectionType::BibleReading, 3, 2690.0, 2895.0);
        $this->section($log, ServiceSectionType::Other, 4, 2912.0, 3055.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2690.0, $plan['segments'][0]['end_time']);
        $this->assertCount(1, $plan['segments']);

    }

    #[Test]
    public function it_refuses_an_extension_that_would_pass_the_sermon_ceiling(): void
    {
        config([
            'media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60,
            'media-processing.section_extraction.enhanced_sermon.max_sermon_duration_seconds' => 1500,
        ]);

        $log = $this->logWithSermon(630.0, 2100.0);
        $this->section($log, ServiceSectionType::Prayer, 3, 2120.0, 2600.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame(2100.0, $plan['segments'][0]['end_time']);
    }

    #[Test]
    public function it_uses_concat_mode_for_non_adjacent_bible_and_sermon_when_enabled(): void
    {
        config([
            'media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60,
            'media-processing.section_extraction.enhanced_sermon.allow_non_adjacent_concat' => true,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading->value,
            'section_order' => 1,
            'start_time' => 300.0,
            'end_time' => 600.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'reading_reference' => 'John 3:1-16'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 2,
            'start_time' => 1500.0,
            'end_time' => 2400.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'sermon_reference' => 'John 3:1-16'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertCount(2, $plan['segments']);
        $this->assertSame(300.0, $plan['segments'][0]['start_time']);
        $this->assertSame(600.0, $plan['segments'][0]['end_time']);
        $this->assertSame(1500.0, $plan['segments'][1]['start_time']);
        $this->assertSame(2400.0, $plan['segments'][1]['end_time']);
    }

    #[Test]
    public function legacy_section_preference_cannot_enable_a_detector_fallback(): void
    {
        config(['media-processing.section_classification.prefer_high_confidence_sermon_section' => false]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 250.0,
            'sermon_end_time' => 1900.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);

    }

    #[Test]
    public function a_reading_with_missing_references_raises_membership_review(): void
    {
        config([
            'media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60,
            'media-processing.section_extraction.enhanced_sermon.allow_non_adjacent_concat' => true,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 2,
            'start_time' => 1000.0,
            'end_time' => 2400.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertCount(1, $plan['segments']);

    }

    #[Test]
    public function item_linkage_does_not_resolve_missing_reading_references(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // Closer but not marked as the day's scripture in the order of service.
        $this->reading($log, order: 1, start: 1800.0, end: 1900.0);

        $linkedReading = $this->reading($log, order: 2, start: 1500.0, end: 1650.0, itemId: $this->biblesOosItem()->id);

        $this->sermon($log, order: 3, start: 2000.0, end: 3500.0);

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertNull($plan['metadata']['bible_section_id']);

    }

    #[Test]
    public function proximity_does_not_resolve_missing_reading_references(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // Earliest in service order, but a long way before the sermon.
        $this->reading($log, order: 1, start: 1500.0, end: 1650.0);

        $closerReading = $this->reading($log, order: 2, start: 1750.0, end: 1900.0);

        $this->sermon($log, order: 3, start: 2000.0, end: 3500.0);

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertNull($plan['metadata']['bible_section_id']);

    }

    #[Test]
    public function duration_does_not_resolve_missing_reading_references(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.min_reading_duration_seconds' => 90]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $substantiveReading = $this->reading($log, order: 1, start: 1400.0, end: 1700.0);

        // A 30-second "let us turn to..." preamble immediately before the sermon.
        $this->reading($log, order: 2, start: 1950.0, end: 1980.0);

        $this->sermon($log, order: 3, start: 2000.0, end: 3500.0);

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertNull($plan['metadata']['bible_section_id']);

    }

    #[Test]
    public function it_prefers_the_reading_matching_the_sermon_reference_over_a_longer_earlier_one(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.min_reading_duration_seconds' => 90]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // The 2023-05-07 corpus run: Psalm 72 (168 s) early in the service beat
        // the actual preached text — an adjacent 72-second Philippians reading
        // demoted by the substantive-duration tier — so the published audio
        // opened with the wrong passage.
        $this->reading($log, order: 1, start: 548.0, end: 716.0, reference: 'Psalm 72');

        $philippians = $this->reading($log, order: 2, start: 1106.0, end: 1178.0, reference: 'Philippians 2:5-11');

        $this->sermon($log, order: 3, start: 1372.0, end: 2914.0, reference: 'Philippians 2:5-11');

        $plan = $this->resolver->resolve($log);

        $this->assertSame($philippians->id, $plan['metadata']['bible_section_id']);
        $this->assertSame(1106.0, $plan['segments'][0]['start_time']);
    }

    /**
     * The §4.1b Scripture census: a same-type OoS inversion held the preached
     * reading, and the held-reading filter then dropped it from the sermon
     * media (1075, 1254, 1286, 1299). An ordering flag says nothing about the
     * reading's own boundaries.
     */
    #[Test]
    public function it_keeps_a_reading_held_only_for_an_ordering_flag_when_it_matches_the_sermon_reference(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $this->reading($log, order: 1, start: 548.0, end: 716.0, reference: 'Psalm 72');

        $preachedText = $this->reading($log, order: 2, start: 1106.0, end: 1278.0, reference: 'Philippians 2:5-11');
        $preachedText->update([
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'reading_reference' => 'Philippians 2:5-11',
                'review_flags' => ['structure_oos_same_type_inversion'],
            ],
        ]);

        $this->sermon($log, order: 3, start: 1300.0, end: 2914.0, reference: 'Philippians 2:5-11');

        $plan = $this->resolver->resolve($log);

        $this->assertSame($preachedText->id, $plan['metadata']['bible_section_id']);
        $this->assertSame(1106.0, $plan['segments'][0]['start_time']);
    }

    /**
     * Run 936 (operator ruling 2026-10-13): Acts 17, Romans 4 and 1 Peter 4 read back to back, a
     * notice and a prayer, then a sermon on 1 Peter. Every reading directly before the sermon is
     * cut with it; Psalm 100, read before the talk, is not.
     */
    #[Test]
    public function every_reading_directly_before_the_sermon_is_cut_with_it(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4000]);
        $this->reading($log, 1, 1040.0, 1114.0, reference: 'Psalm 100');
        $this->section($log, ServiceSectionType::ShortTalk, 2, 1495.0, 2109.0);
        $this->section($log, ServiceSectionType::Prayer, 3, 2109.0, 2261.0);
        $acts = $this->reading($log, 4, 2302.0, 2430.0, reference: 'Acts 17:22-31');
        $romans = $this->reading($log, 5, 2433.0, 2470.0, reference: 'Romans 4:4-5');
        $peter = $this->reading($log, 6, 2473.0, 2532.0, reference: '1 Peter 4:7-11');
        $this->section($log, ServiceSectionType::Other, 7, 2537.0, 2556.0);
        $prayer = $this->section($log, ServiceSectionType::Prayer, 8, 2571.0, 2594.0);
        $sermon = $this->sermon($log, 9, 2595.0, 3789.0, '1 Peter 4');

        $composition = $this->resolver->compose($log);

        $this->assertSame([$acts->id, $romans->id, $peter->id, $prayer->id, $sermon->id], $composition['selected_section_ids']);
        $this->assertFalse($composition['requires_review']);
    }

    /** Readings half a minute or more before anything else that leads to the sermon are not directly before it. */
    #[Test]
    public function a_reading_before_unaccounted_time_is_not_directly_before_the_sermon(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4000]);
        $this->reading($log, 1, 1000.0, 1100.0, reference: 'Acts 17:22-31');
        $sermon = $this->sermon($log, 2, 1200.0, 3000.0, '1 Peter 4');

        $this->assertSame([$sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    /**
     * A carol service's readings are its lessons, not the sermon's (operator ruling 2026-10-13: 930
     * read five, 1196 six). In December, four readings before the sermon keep the passage match.
     */
    #[Test]
    public function a_carol_services_lessons_are_not_the_sermons_readings(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 4000,
            'church_service_id' => ChurchService::factory()->create(['date' => '2024-12-22'])->id]);
        $this->reading($log, 1, 800.0, 900.0, reference: 'Isaiah 9:1-7');
        $this->reading($log, 2, 905.0, 1000.0, reference: 'Luke 1:39-56');
        $this->reading($log, 3, 1005.0, 1100.0, reference: 'Matthew 1:18-25');
        $this->reading($log, 4, 1105.0, 1200.0, reference: 'Luke 2:1-20');
        $sermon = $this->sermon($log, 5, 1210.0, 2000.0, 'John 1:14');

        $this->assertSame([$sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    /**
     * A reading directly before the sermon is the sermon's whichever passage it reads (operator
     * ruling 2026-10-13: 936's Acts 17 and Romans 4 before a sermon on 1 Peter), and an ordering
     * flag on it questions its OoS item, not its cut.
     */
    #[Test]
    public function a_held_reading_directly_before_the_sermon_is_cut_with_it_whatever_its_passage(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $heldReading = $this->reading($log, order: 1, start: 1106.0, end: 1278.0, reference: 'Psalm 72');
        $heldReading->update([
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'reading_reference' => 'Psalm 72',
                'review_flags' => ['structure_oos_same_type_inversion'],
            ],
        ]);

        $this->sermon($log, order: 2, start: 1300.0, end: 2914.0, reference: 'Philippians 2:5-11');

        $plan = $this->resolver->resolve($log);

        $this->assertSame($heldReading->id, $plan['metadata']['bible_section_id']);
        $this->assertSame(1106.0, $plan['segments'][0]['start_time']);
    }

    #[Test]
    public function it_matches_a_sermon_reference_that_is_a_subrange_of_the_reading(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.min_reading_duration_seconds' => 90]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // A sermon usually expounds part of the passage read; overlap, not
        // equality, is the match criterion.
        $this->reading($log, order: 1, start: 1400.0, end: 1700.0, reference: 'Psalm 113');

        $preachedText = $this->reading($log, order: 2, start: 1900.0, end: 1970.0, reference: '1 Timothy 3:14-4:16');

        $this->sermon($log, order: 3, start: 2000.0, end: 3500.0, reference: '1 Timothy 4:7-10');

        $plan = $this->resolver->resolve($log);

        $this->assertSame($preachedText->id, $plan['metadata']['bible_section_id']);
    }

    /** Runs 964, 1073 and 1211: the reading carries one more passage than the sermon expounds. */
    #[Test]
    #[TestWith(['Matthew 5:13-16; John 8:12-18', 'Matthew 5:13-16'])]
    #[TestWith(['Jonah 1:17, 2:1-10', 'Jonah 2:1-10'])]
    #[TestWith(['Genesis 8:13-22, 9:1-17', 'Genesis 8:22'])]
    public function a_reading_containing_the_whole_sermon_reference_is_cut_with_it(string $readingReference, string $sermonReference): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['sermon_start_time' => 100.0, 'sermon_end_time' => 200.0]);
        $this->reading($log, order: 1, start: 145.94, end: 195.08, reference: 'Psalm 105:1-6');
        $reading = $this->reading($log, order: 2, start: 1683.99, end: 1818.86, reference: $readingReference);
        $this->sermon($log, order: 3, start: 2069.1, end: 3724.18, reference: $sermonReference);

        $plan = $this->resolver->resolve($log);

        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertSame($reading->id, $plan['metadata']['bible_section_id']);
    }

    /** A sermon expounding part of the passage and reading past it: neither nests in the other. */
    #[Test]
    public function a_reading_that_only_overlaps_the_sermon_reference_requires_membership_review(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['sermon_start_time' => 100.0, 'sermon_end_time' => 200.0]);
        $this->reading($log, order: 1, start: 1949.48, end: 2198.48, reference: 'Genesis 8:1-19');
        $this->sermon($log, order: 2, start: 2601.0, end: 4200.0, reference: 'Genesis 8:15-9:17');

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame(['sermon_reading_membership_unresolved'], array_column($plan['metadata']['risks'], 'kind'));
    }

    /** Two readings, each one part of a multipart sermon reference, read all of it: both are cut. */
    #[Test]
    public function two_readings_each_carrying_part_of_a_multipart_sermon_reference_are_both_cut(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['sermon_start_time' => 100.0, 'sermon_end_time' => 200.0]);
        $first = $this->reading($log, order: 1, start: 900.0, end: 1100.0, reference: 'Genesis 8:20-22');
        $second = $this->reading($log, order: 2, start: 1200.0, end: 1400.0, reference: 'Genesis 9:8-17');
        $sermon = $this->sermon($log, order: 3, start: 1500.0, end: 3500.0, reference: 'Genesis 8:20-22; 9:8-17');

        $composition = $this->resolver->compose($log);

        $this->assertSame([], $composition['risks']);
        $this->assertSame([$first->id, $second->id, $sermon->id], $composition['selected_section_ids']);
    }

    /** One part of a multipart reference alone does not read the passage: still asked. */
    #[Test]
    public function one_reading_carrying_one_part_of_a_multipart_sermon_reference_requires_membership_review(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['sermon_start_time' => 100.0, 'sermon_end_time' => 200.0]);
        $this->reading($log, order: 1, start: 900.0, end: 1100.0, reference: 'Genesis 8:20-22');
        $this->sermon($log, order: 2, start: 1500.0, end: 3500.0, reference: 'Genesis 8:20-22; 9:8-17');

        $plan = $this->resolver->resolve($log);

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame(['sermon_reading_membership_unresolved'], array_column($plan['metadata']['risks'], 'kind'));
    }

    #[Test]
    public function a_far_reading_without_references_requires_membership_review(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.max_pairing_gap_seconds' => 900]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        // An opening-notices verse ~20 minutes before the sermon.
        $this->reading($log, order: 1, start: 500.0, end: 800.0);

        $this->sermon($log, order: 2, start: 2000.0, end: 3500.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertTrue($plan['metadata']['requires_review']);

    }

    #[Test]
    public function an_accepted_long_sermon_has_no_cut_time_duration_ceiling(): void
    {
        config(['media-processing.section_extraction.enhanced_sermon.max_sermon_duration_seconds' => 2700]);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 0.0,
            'sermon_end_time' => 3916.0,
        ]);

        // A 65-minute "sermon" section — RMS under-segmentation collapsing the whole service.
        $this->sermon($log, order: 1, start: 0.0, end: 3916.0);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertCount(1, $plan['segments']);

    }

    private function reading(
        MediaProcessingLog $log,
        int $order,
        float $start,
        float $end,
        ?int $itemId = null,
        ?string $reference = null,
    ): ServiceSection {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => $itemId,
            'section_type' => ServiceSectionType::BibleReading->value,
            'section_order' => $order,
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'needs_manual_review' => false,
        ] + ($reference === null ? [] : [
            'metadata' => ['confidence_level' => 'high', 'reading_reference' => $reference],
        ]));
    }

    private function sermon(
        MediaProcessingLog $log,
        int $order,
        float $start,
        float $end,
        ?string $reference = null,
    ): ServiceSection {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => $order,
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'needs_manual_review' => false,
        ] + ($reference === null ? [] : [
            'metadata' => ['confidence_level' => 'high', 'sermon_reference' => $reference],
        ]));
    }

    /**
     * Run 1288's shape: three readings, the middle one 28 s and held as a possible fragment, a song,
     * then the sermon.
     *
     * @return array{0: MediaProcessingLog, 1: list<int>, 2: ServiceSection}
     */
    private function runWithMicroReading(): array
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4400]);
        $luke = $this->reading($log, 1, 1510.37, 1604.52, reference: 'Luke 5:33-39');
        $short = $this->reading($log, 2, 1604.52, 1632.46, reference: 'Matthew 6:1');
        $short->update(['needs_manual_review' => true, 'metadata' => [...$short->metadata->toArray(), 'review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION]]]);
        $matthew = $this->reading($log, 3, 1633.84, 1663.8, reference: 'Matthew 6:16-18');
        $this->section($log, ServiceSectionType::Song, 4, 1678.72, 1888.97);
        $sermon = $this->sermon($log, 5, 1888.97, 3775.0, 'Matthew 6:16-18');

        return [$log, [$luke->id, $short->id, $matthew->id, $sermon->id], $short->fresh()];
    }

    private function biblesOosItem(): ChurchServiceItem
    {
        $service = ChurchService::factory()->create();

        return ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'type' => 'bibles',
            'title' => 'Colossians 1:15-23',
        ]);
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function logWithTranscript(array $cues): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'sermon_start_time' => 0, 'sermon_end_time' => 4000,
            'processing_metadata' => ['service_transcript_path' => 'temp/transcript.json']]);
        $transcript = ChurchServiceTranscript::fromCues($cues, 5000, ChurchServiceTranscript::SOURCE_MOCK);
        Storage::disk('local')->put('temp/transcript.json', json_encode($transcript->toArray(), JSON_THROW_ON_ERROR));

        return $log;
    }

    private function logWithSermon(float $start, float $end): MediaProcessingLog
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $this->section($log, ServiceSectionType::Sermon, 2, $start, $end);

        return $log;
    }

    private function section(
        MediaProcessingLog $log,
        ServiceSectionType $type,
        int $order,
        float $start,
        float $end,
        ?string $title = null,
    ): ServiceSection {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => $type->value,
            'section_order' => $order,
            'title' => $title,
            'start_time' => $start,
            'end_time' => $end,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);
    }

    #[Test]
    public function it_spans_a_sermon_delivered_in_two_parts_around_a_hymn(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        // The hymn the preacher paused for. It must never reach the published span.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'start_time' => 1200.0,
            'end_time' => 1450.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 3,
            'start_time' => 1450.0,
            'end_time' => 1900.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'sermon_continuation' => [
                    'of_section_id' => $sermon->id,
                    'evidence' => 'This is a continuation of the single sermon, separated by a congregational song.',
                    'source' => 'detector_notes',
                ],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertSame('service_sections', $plan['source']);
        $this->assertCount(2, $plan['segments']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);
        $this->assertSame(1200.0, $plan['segments'][0]['end_time']);
        $this->assertSame(1450.0, $plan['segments'][1]['start_time']);
        $this->assertSame(1900.0, $plan['segments'][1]['end_time']);
    }

    #[Test]
    public function a_sermon_part_named_only_by_the_detector_notes_is_cut_without_a_screening_pass(): void
    {
        $log = $this->logWithSermon(1653.99, 2654.66);
        $this->section($log, ServiceSectionType::Song, 3, 2660.0, 2890.0);
        $continuation = $this->section($log, ServiceSectionType::Other, 4, 2894.47, 3593.70);
        $continuation->update(['metadata' => [
            'confidence_level' => 'high',
            'ai_notes' => ['This is a continuation of the single sermon, separated by a congregational song.'],
        ]]);

        $plan = $this->resolver->resolve($log);

        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertContains($continuation->id, $plan['metadata']['selected_section_ids']);
        $this->assertSame([$continuation->id], $plan['metadata']['continuation_section_ids']);

        // A re-detected boundary keeps the part: nothing has to carry a marker across projection.
        $continuation->update(['start_time' => 2900.0, 'duration' => 693.70]);
        $changed = $this->resolver->resolve($log->fresh());

        $this->assertContains($continuation->id, $changed['metadata']['selected_section_ids']);
        $this->assertSame(2900.0, $changed['segments'][1]['start_time']);
    }

    #[Test]
    public function a_song_note_mentioning_a_sermon_continuation_does_not_join_the_sermon(): void
    {
        $log = $this->logWithSermon(500.0, 1200.0);
        $song = $this->section($log, ServiceSectionType::Song, 3, 1210.0, 1450.0);
        $song->update(['metadata' => [
            'confidence_level' => 'high',
            'ai_notes' => ['A continuation of the hymn sung after the sermon.'],
        ]]);

        $plan = $this->resolver->resolve($log);

        $this->assertNotContains($song->id, $plan['metadata']['selected_section_ids']);
    }

    #[Test]
    public function it_orders_three_sermon_parts_and_keeps_every_intervening_song_out(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1000.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        foreach ([[1000.0, 1200.0, 2], [1700.0, 1900.0, 4]] as [$start, $end, $order]) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'section_type' => ServiceSectionType::Song->value,
                'section_order' => $order,
                'start_time' => $start,
                'end_time' => $end,
                'needs_manual_review' => false,
                'metadata' => ['confidence_level' => 'high'],
            ]);
        }

        // Deliberately created out of order, so the plan cannot be right by insertion luck.
        foreach ([[1900.0, 2300.0, 5], [1200.0, 1700.0, 3]] as [$start, $end, $order]) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'section_type' => ServiceSectionType::Other->value,
                'section_order' => $order,
                'start_time' => $start,
                'end_time' => $end,
                'needs_manual_review' => false,
                'metadata' => [
                    'confidence_level' => 'high',
                    'sermon_continuation' => [
                        'of_section_id' => $sermon->id,
                        'evidence' => 'This is the concluding continuation of the single sermon.',
                        'source' => 'detector_notes',
                    ],
                ],
            ]);
        }

        $plan = $this->resolver->resolve($log);

        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertSame(
            [[500.0, 1000.0], [1200.0, 1700.0], [1900.0, 2300.0]],
            array_map(
                static fn (array $segment): array => [$segment['start_time'], $segment['end_time']],
                $plan['segments'],
            ),
        );
    }

    #[Test]
    public function it_ignores_an_other_section_that_is_not_marked_as_a_sermon_continuation(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'start_time' => 1200.0,
            'end_time' => 1450.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        // Run 1148's §2201 shape: a long `other` the detector explicitly declined to
        // call sermon. Length alone must never admit a section to the published span.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 3,
            'start_time' => 1450.0,
            'end_time' => 2500.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('single_span', $plan['mode']);
        $this->assertCount(1, $plan['segments']);
        $this->assertSame(1200.0, $plan['segments'][0]['end_time']);
    }

    #[Test]
    public function it_records_which_sections_the_continuation_spans_came_from(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'start_time' => 1200.0,
            'end_time' => 1450.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $continuation = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 3,
            'start_time' => 1450.0,
            'end_time' => 1900.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'sermon_continuation' => [
                    'of_section_id' => $sermon->id,
                    'evidence' => 'This is the concluding continuation of the single sermon.',
                    'source' => 'detector_notes',
                ],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame([$continuation->id], $plan['metadata']['continuation_section_ids']);
        $this->assertSame('identified_sections', $plan['metadata']['strategy']);
    }

    #[Test]
    public function it_places_a_sermon_part_that_precedes_the_sermon_section_in_delivery_order(): void
    {
        // Run 1073's shape: §1711 is "the first part of the main sermon, which resumes
        // after the intervening hymn" and starts twenty minutes before the section the
        // detector typed `sermon`. Appending it would publish the sermon back to front.
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 3,
            'start_time' => 2894.0,
            'end_time' => 3593.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 1,
            'start_time' => 1654.0,
            'end_time' => 2653.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'sermon_continuation' => [
                    'of_section_id' => $sermon->id,
                    'evidence' => 'This is the first part of the main sermon, which resumes after the intervening hymn.',
                    'source' => 'detector_notes',
                ],
            ],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'start_time' => 2653.0,
            'end_time' => 2894.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertSame(
            [[1654.0, 2653.0], [2894.0, 3593.0]],
            array_map(
                static fn (array $segment): array => [$segment['start_time'], $segment['end_time']],
                $plan['segments'],
            ),
        );
    }

    #[Test]
    public function a_separate_marked_continuation_has_its_own_exact_span(): void
    {
        // `resolveSermonEnd()` runs the published span forward through trailing `other`
        // material, so a part directly after the sermon is inside the span already.
        // Adding it again would play the passage twice and slice its text twice.
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 2,
            'start_time' => 1200.0,
            'end_time' => 1400.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'sermon_continuation' => [
                    'of_section_id' => $sermon->id,
                    'evidence' => 'This is the continuation and conclusion of the primary sermon.',
                    'source' => 'detector_notes',
                ],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        // Absorbed by the sermon-end rule, so one contiguous span, counted once.
        $this->assertSame('single_span', $plan['mode']);
        $this->assertCount(1, $plan['segments']);
        $this->assertSame(500.0, $plan['segments'][0]['start_time']);
        $this->assertSame(1400.0, $plan['segments'][0]['end_time']);

    }

    #[Test]
    public function accepted_continuations_have_no_cut_time_duration_ceiling(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 2600.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'start_time' => 2600.0,
            'end_time' => 2900.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        $rejected = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 3,
            'start_time' => 2900.0,
            'end_time' => 4000.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'sermon_continuation' => [
                    'of_section_id' => $sermon->id,
                    'evidence' => 'This is the concluding continuation of the single sermon.',
                    'source' => 'detector_notes',
                ],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        // Refused, but never silently: discarding what the detector named is the
        // defect this item exists to correct, so the refusal is on the record.
        $this->assertSame('concat_spans', $plan['mode']);
        $this->assertCount(2, $plan['segments']);
        $this->assertContains($rejected->id, $plan['metadata']['selected_section_ids']);

    }

    #[Test]
    public function it_ignores_a_continuation_marker_naming_a_different_sermon_section(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 200.0,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 500.0,
            'end_time' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'start_time' => 1200.0,
            'end_time' => 1450.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        // A marker carried over from another run names a section this run does not
        // hold. Presence of the marker must not be enough to admit the span.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 3,
            'start_time' => 1450.0,
            'end_time' => 1900.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'sermon_continuation' => [
                    'of_section_id' => 999999,
                    'evidence' => 'This is the concluding continuation of the single sermon.',
                    'source' => 'detector_notes',
                ],
            ],
        ]);

        $plan = $this->resolver->resolve($log);

        $this->assertSame('single_span', $plan['mode']);
        $this->assertCount(1, $plan['segments']);
    }

    /**
     * Run 1209 (§2572), 2026-09-17 canary. A content hold says the sermon cannot be
     * released as it stands. On its own it also has to keep automatic extraction off
     * the section: the same hold records disputed spans, and nothing in it says which
     * kind of defect it is.
     */
    #[Test]
    public function it_does_not_cut_a_content_held_sermon_without_authority(): void
    {
        [$log] = $this->runWithHeldSermon();

        $plan = $this->resolver->resolve($log);

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame('sermon_section_content_held', $plan['metadata']['reason']);
        $this->assertSame([$log->serviceSections()->sole()->id], $plan['metadata']['held_sermon_section_ids']);
    }

    /**
     * The repair for 1209 is a re-cut of the span the hold does not dispute (its MP3
     * lost the closing words). An operator names the section; the plan then comes from
     * it, and says so.
     */
    #[Test]
    public function it_cuts_a_content_held_sermon_an_operator_authorised(): void
    {
        [$log, $sermon] = $this->runWithHeldSermon();
        $log->authoriseHeldSermonSpan($sermon);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame([['start_time' => 2123.0, 'end_time' => 3740.0]], $plan['segments']);
        $this->assertSame($sermon->id, $plan['metadata']['sermon_section_id']);
        $this->assertSame($sermon->id, $plan['metadata']['held_span_authorised_section_id']);
    }

    /**
     * Q12 (1224, 1111): the operator's "end here" on a held sermon is cut by the repair that
     * re-cuts it, and the hold stays for the release page.
     */
    #[Test]
    public function an_authorised_held_sermon_is_cut_at_the_end_its_operator_set(): void
    {
        [$log, $sermon] = $this->runWithHeldSermon();
        $this->setOutputEdge($sermon, 'end', 3731.4);
        $log->authoriseHeldSermonSpan($sermon->fresh());

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame([['start_time' => 2123.0, 'end_time' => 3731.4]], $plan['segments']);
        $this->assertSame(EdgeReason::OperatorSetEdge->value, collect($plan['metadata']['cue_edge_widening'])->firstWhere('edge', 'end')['reason']);
        $this->assertTrue(HoldSectionForContentReview::isHeld($sermon->fresh()->metadata->reviewFlags), 'setting an edge releases no hold');
    }

    /** An answer the plan cannot apply holds the whole plan for review, with its own reason. */
    #[Test]
    public function a_refused_operator_edge_holds_the_sermon_plan(): void
    {
        [$log, $sermon] = $this->runWithHeldSermon();
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2, 'start_time' => 3742.0, 'end_time' => 3900.0, 'title' => 'Closing hymn']);
        $this->setOutputEdge($sermon, 'end', 3760.0);
        $log->authoriseHeldSermonSpan($sermon->fresh());

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertTrue($plan['metadata']['requires_review']);
        $this->assertSame('sermon_operator_edge_refused', $plan['metadata']['reason']);
        $this->assertStringContainsString('Closing hymn', CueSafeExtractionPlan::refusedOperatorEdges($plan['metadata']['cue_edge_widening'])[0]['refusal']);
    }

    private function setOutputEdge(ServiceSection $section, string $edge, float $time): void
    {
        $metadata = $section->fresh()->metadata?->toArray() ?? [];
        $metadata[OutputEdgeAnswers::METADATA_KEY][$edge] = ['time' => $time, 'set_by_user_id' => 1, 'set_at' => now()->toIso8601String(),
            'from_time' => (float) $section->{$edge.'_time'}, 'section_span' => ['start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time]];
        $section->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * A dry run has to show the plan an execution would follow, before anything is
     * recorded on the run.
     */
    #[Test]
    public function it_resolves_an_authority_offered_without_recording_it(): void
    {
        [$log, $sermon] = $this->runWithHeldSermon();

        $plan = $this->resolver->resolve($log, MediaProcessingLog::heldSermonSpanAuthorityFor($sermon));

        $this->assertSame('service_sections', $plan['source']);
        $this->assertNull($log->fresh()->authorisedHeldSermonSpan());
    }

    /**
     * The authority vouches for one span. A re-detection that moves the section has
     * produced a span nobody looked at, so the authority no longer applies.
     */
    #[Test]
    public function it_ignores_an_authority_once_the_held_sermon_has_moved(): void
    {
        [$log, $sermon] = $this->runWithHeldSermon();
        $log->authoriseHeldSermonSpan($sermon);
        $sermon->update(['end_time' => 3700.0, 'duration' => 1577.0]);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame('sermon_section_content_held', $plan['metadata']['reason']);
    }

    /**
     * Naming a section lifts the content hold only. A flag that says the span itself
     * is unsound still refuses it.
     */
    #[Test]
    public function it_still_refuses_an_authorised_sermon_whose_span_is_unsound(): void
    {
        [$log, $sermon] = $this->runWithHeldSermon([ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED]);
        $log->authoriseHeldSermonSpan($sermon);

        $plan = $this->resolver->resolve($log->fresh());

        $this->assertSame('service_sections', $plan['source']);
    }

    /**
     * @param  list<string>  $extraFlags
     * @return array{MediaProcessingLog, ServiceSection}
     */
    private function runWithHeldSermon(array $extraFlags = []): array
    {
        $log = MediaProcessingLog::factory()->livestream()->completed()->create([
            'sermon_start_time' => 1758.0,
            'sermon_end_time' => 3740.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 2123.0,
            'end_time' => 3740.0,
            'duration' => 1617.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => [HoldSectionForContentReview::FLAG, ...$extraFlags],
                HoldSectionForContentReview::METADATA_KEY => [[
                    'reason' => 'Sermon MP3 ends before its video and loses the closing words',
                    'evidence' => 'duration census',
                    'held_at' => '2026-09-13T20:23:31+00:00',
                ]],
            ],
        ]);

        return [$log, $sermon];
    }

    #[Test]
    public function a_reading_lost_to_a_feed_dropout_is_omitted_but_quiet_or_unmeasured_readings_stay(): void
    {
        Storage::fake('local');
        foreach (['-inf', '-56', null] as $floor) {
            $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 400, 'rms_log_path' => 'temp/'.$floor.'reading.rms']);
            $reading = $this->reading($log, 1, 0, 100, reference: 'Luke 5:1-5');
            $sermon = $this->sermon($log, 2, 100, 400, 'Luke 5:1-5');
            if ($floor !== null) {
                $this->lostFeed($log, $floor);
            }
            $ids = $this->resolver->compose($log)['selected_section_ids'];
            self::assertSame($floor === '-inf' ? [$sermon->id] : [$reading->id, $sermon->id], $ids);
        }
    }

    #[Test]
    public function a_prayer_separated_by_a_lost_reading_is_not_the_prayer_immediately_before_the_sermon(): void
    {
        Storage::fake('local');
        $log = $this->logWithTranscript([['start' => 11.0, 'end' => 15.0, 'text' => 'We are going to have our Bible reading now.']]);
        $log->update(['rms_log_path' => 'temp/gap.rms']);
        $this->section($log, ServiceSectionType::Prayer, 1, 0, 10);
        $sermon = $this->sermon($log, 2, 100, 400, 'Luke 5:1-5');
        $this->lostFeed($log, '-inf');
        self::assertSame([$sermon->id], $this->resolver->compose($log)['selected_section_ids']);
    }

    private function lostFeed(MediaProcessingLog $log, string $floor): void
    {
        $lines = [];
        for ($i = 0; $i <= 4000; $i++) {
            $level = $i >= 200 && $i < 990 ? $floor : '-25';
            $lines[] = "frame:$i pts:0 pts_time:".($i / 10)."\nlavfi.astats.Overall.RMS_level=$level";
        }
        Storage::disk('local')->put((string) $log->rms_log_path, implode("\n", $lines)."\n");
    }
}
