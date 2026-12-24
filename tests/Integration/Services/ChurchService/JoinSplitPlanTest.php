<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Data\ChurchServiceTranscript;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\AudioSpanPair;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\JoinSpeechEvidence;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * J4 (audio-only plan §14.5b): the plan stops skipping a touching join only for an audio run whose banked
 * join check shows more than 6 s with no voice. A split join has both edges placed by word timings, so with a
 * cue over the cut and no decode banked the plan asks for the decode; a join left whole asks for nothing (1050).
 */
class JoinSplitPlanTest extends TestCase
{
    use RefreshDatabase;

    private const SPANS = [['start_time' => 50.0, 'end_time' => 100.0], ['start_time' => 100.0, 'end_time' => 150.0]];

    #[Test]
    public function an_audio_join_with_dead_air_has_both_edges_placed_by_words(): void
    {
        $log = $this->logWith(video: false, deadBoth: 28.14);

        $this->expectException(OutputEdgeTimingsMissing::class);

        app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());
    }

    #[Test]
    public function an_audio_join_with_dead_air_is_cut_out_and_both_edges_say_so(): void
    {
        $log = $this->logWith(video: false, deadBoth: 28.14);
        $this->bankWords([['start' => 97.5, 'end' => 97.9, 'word' => 'end'], ['start' => 120.0, 'end' => 120.4, 'word' => 'Now']]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertSame([['start_time' => 50.0, 'end_time' => 98.2], ['start_time' => 119.5, 'end_time' => 150.0]], $plan['segments']);
        $this->assertSame([EdgeReason::SplitJoinEdge->value, EdgeReason::SplitJoinEdge->value], array_column($plan['cue_edge_widening'], 'reason'));
    }

    #[Test]
    public function a_video_join_stays_whole_however_long_the_dead_air(): void
    {
        $log = $this->logWith(video: true, deadBoth: 28.14);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertSame(self::SPANS, $plan['segments']);
        $this->assertNull($plan['audio_segments'], 'with no decode banked the MP3 is cut with the video, as before');
    }

    #[Test]
    public function a_video_runs_mp3_is_split_where_the_video_keeps_the_join_whole(): void
    {
        $log = $this->logWith(video: true, deadBoth: 28.14);
        $this->bankWords([['start' => 97.5, 'end' => 97.9, 'word' => 'end'], ['start' => 120.0, 'end' => 120.4, 'word' => 'Now']]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertSame(self::SPANS, $plan['segments'], 'the video keeps its touching parts whole');
        $this->assertSame([['start_time' => 50.0, 'end_time' => 98.2], ['start_time' => 119.5, 'end_time' => 150.0]], $plan['audio_segments']);
        $this->assertSame($plan['audio_segments'], AudioSpanPair::guarded($plan['segments'], $plan['audio_segments']));
    }

    #[Test]
    public function a_video_runs_mp3_is_one_encode_where_no_join_splits(): void
    {
        $log = $this->logWith(video: true, deadBoth: 6.0);
        $this->bankWords([['start' => 97.5, 'end' => 97.9, 'word' => 'end'], ['start' => 120.0, 'end' => 120.4, 'word' => 'Now']]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertNull($plan['audio_segments']);
    }

    #[Test]
    public function an_audio_only_run_has_no_second_list(): void
    {
        $log = $this->logWith(video: false, deadBoth: 6.0);

        $this->assertNull(app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript())['audio_segments']);
    }

    #[Test]
    public function an_audio_join_with_six_seconds_or_less_stays_whole(): void
    {
        $log = $this->logWith(video: false, deadBoth: 6.0);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertSame(self::SPANS, $plan['segments']);
    }

    #[Test]
    public function an_audio_join_with_no_join_check_stays_whole(): void
    {
        $log = $this->logWith(video: false, deadBoth: null);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertSame(self::SPANS, $plan['segments']);
    }

    /** @param  list<array{start: float, end: float, word: string}>  $words */
    private function bankWords(array $words): void
    {
        $this->instance(JoinSpeechEvidence::class, \Mockery::mock(app(JoinSpeechEvidence::class))
            ->shouldReceive('wordsAround')->andReturn($words)->getMock());
    }

    private function transcript(): ChurchServiceTranscript
    {
        return new ChurchServiceTranscript([
            ['start' => 96.0, 'end' => 104.0, 'text' => 'and so we come to the end'],
        ], 200.0, ChurchServiceTranscript::SOURCE_MOCK);
    }

    /**
     * Review finding 4 (2026-11-23): a check whose evidence is no longer the run's current evidence (a refresh that
     * died after banking, a new media-processing version) splits nothing, however much dead air it recorded.
     */
    #[Test]
    public function an_audio_join_whose_check_was_measured_on_other_evidence_stays_whole(): void
    {
        $log = $this->logWith(video: false, deadBoth: 28.14, evidenceIdentity: 'measured-on-older-evidence');

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, self::SPANS, transcript: $this->transcript());

        $this->assertSame(self::SPANS, $plan['segments']);
    }

    private function logWith(bool $video, ?float $deadBoth, ?string $evidenceIdentity = null): MediaProcessingLog
    {
        $log = $video ? MediaProcessingLog::factory()->video()->create(['duration' => 200.0]) : MediaProcessingLog::factory()->audio()->create(['duration' => 200.0]);
        if ($deadBoth !== null) {
            $identity = $evidenceIdentity ?? app(JoinSpeechEvidence::class)->evidenceIdentity($log, 100.0, 100.0);
            $log->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, JoinSpeechEvidence::METADATA_KEY => ['rule' => JoinSpeechEvidence::RULE, 'joins' => [[
                'end' => 100.0, 'start' => 100.0, 'touching' => true, 'evidence' => 'complete', 'evidence_identity' => $identity, 'dead_words' => 0.0, 'dead_speech' => $deadBoth,
                'dead_both' => $deadBoth, 'dead_end' => $deadBoth / 2, 'dead_start' => $deadBoth / 2, 'end_cuts_in' => false, 'start_cuts_in' => false, 'word_over_end' => false,
            ]]]]);
        }

        return $log->fresh();
    }
}
