<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongEndStems;
use App\Services\Media\Audio\AudioTimeline;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EdgeEvidenceProbe;
use Tests\TestCase;

final class EdgeEvidenceProbeTest extends TestCase
{
    #[Test]
    public function a_later_cut_does_not_hide_missing_words_at_the_original_cut(): void
    {
        $window = ['start' => 1.0, 'end' => 13.0, 'window_rule' => SongEndSpeechOnset::RULE];
        $speech = $this->mock(SongEndSpeechOnset::class);
        $speech->shouldReceive('onset')->once()->andReturn(null);
        $speech->shouldReceive('musicPlaysAfter')->once()->andReturn(false);
        $speech->shouldReceive('windows')->once()->with(10.0, null)->andReturn([$window]);
        $words = $this->mock(OutputEdgeWordTimings::class);
        $words->shouldReceive('read')->once()->andThrow(new OutputEdgeTimingsMissing);
        $words->shouldReceive('identity')->andReturn([]);
        $words->shouldReceive('kind')->andReturn('words');
        $stems = $this->mock(SongEndStems::class);
        $stems->shouldReceive('read')->once()->andReturn(null);
        $stems->shouldReceive('identity')->andReturn([]);
        $stems->shouldReceive('kind')->andReturn('stems');
        $timeline = AudioTimeline::fromArray(['model' => 'fixture', 'model_revision' => '1', 'window_seconds' => 5.0, 'audio_seconds' => 5.0,
            'windows' => [['start' => 0.0, 'end' => 5.0, 'music' => 0.0, 'speech' => 0.0]]]);
        $log = new MediaProcessingLog;
        $probe = app(EdgeEvidenceProbe::class);
        $decision = ['reason' => 'song_end_fade', 'time' => 10.0, 'last_sound' => 8.0];
        self::assertSame($decision, $probe->before(new OutputEdgeEvidence($log), $decision, $timeline, null, []));
        self::assertSame([['issue' => 1524, 'input' => 10.0, 'windows' => 1, 'missing' => [$window], 'stems_available' => false]],
            $probe->coverage($log, ['segments' => [['end_time' => 9.0]]]));
    }

    #[Test]
    public function it_distinguishes_an_unplaceable_dead_feed_window_from_available_words(): void
    {
        $words = $this->mock(OutputEdgeWordTimings::class);
        $words->shouldReceive('cues')->once()->andReturn([]);
        $words->shouldReceive('timingWindow', 'window')->andReturn(null);
        $probe = app(EdgeEvidenceProbe::class);
        $plan = ['cue_edge_widening' => [
            ['edge' => 'end', 'dead_feed' => ['time' => 3]],
            ['edge' => 'start', 'dead_feed' => ['time' => 4]],
        ]];
        self::assertSame([['issue' => 1523, 'input' => 4.0, 'windows' => 0, 'missing' => []]], $probe->coverage(new MediaProcessingLog, $plan));
    }

    #[Test]
    public function it_ignores_cuts_that_do_not_use_agreed_speech(): void
    {
        $probe = app(EdgeEvidenceProbe::class);
        $decision = ['reason' => 'song_end_silence', 'time' => 5.0, 'last_sound' => 4.0];
        $evidence = new OutputEdgeEvidence(new MediaProcessingLog);
        self::assertSame($decision, $probe->before($evidence, $decision, null, null, []));
        self::assertSame([], $probe->cuts);
    }
}
