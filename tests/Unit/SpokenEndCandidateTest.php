<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\Media\Audio\AudioTimeline;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SpokenEndCandidate;
use Tests\TestCase;

final class SpokenEndCandidateTest extends TestCase
{
    #[Test]
    #[TestWith([0.2])]
    #[TestWith([1.01])]
    #[TestWith([6.0])]
    public function a_pause_before_a_proper_name_does_not_drop_the_sentence_ending(float $pause): void
    {
        $result = $this->place($pause);
        self::assertEqualsWithDelta(3.6 + $pause, $result['time'], 0.00001);
        self::assertSame('God.', $result['word_before']['word']);
        self::assertSame("Let's", $result['word_after']['word']);
    }

    #[Test]
    #[TestWith(['amen', 'possible_handover'])]
    #[TestWith(['invitation', 'possible_handover'])]
    #[TestWith(['other_decode', 'conflicting_decode'])]
    #[TestWith(['other_cue', 'cue_disagrees'])]
    #[TestWith(['no_window', 'no_aligned_decode'])]
    #[TestWith(['dropout', 'missing_level'])]
    #[TestWith(['no_quiet', 'no_separation'])]
    #[TestWith(['no_levels', 'unconfirmed_speech'])]
    #[TestWith(['competing_sound', 'competing_sound'])]
    #[TestWith(['overlap', 'unconfirmed_speech'])]
    #[TestWith(['another_item', 'adjacent_item'])]
    #[TestWith(['music', 'unconfirmed_speech'])]
    public function conflicts_leave_the_original_decision_intact(string $case, string $reason): void
    {
        $result = $this->place(1.0, $case, $reason);
        self::assertSame(3.0, $result['time']);
        self::assertArrayNotHasKey('continued_sentence', $result);
    }

    /** @return array<string, mixed> */
    private function place(float $pause, string $case = '', string $reason = 'aligned_ending'): array
    {
        $evidence = new OutputEdgeEvidence(new MediaProcessingLog, sections: $case === 'another_item' ? [(new ServiceSection)->forceFill(['start_time' => 3.4])] : []);
        $words = [
            ['start' => 2.5, 'end' => 3.0, 'word' => 'praise'],
            ['start' => 3.0 + $pause, 'end' => 3.4 + $pause, 'word' => 'God.'],
            ['start' => 4.0 + $pause, 'end' => 4.3 + $pause, 'word' => "Let's"],
        ];
        if ($case === 'amen') {
            $words[0]['word'] = 'Amen.';
            $words[1]['word'] = 'Amen.';
        }
        if ($case === 'invitation') {
            $words[1]['word'] = "Let's";
        }
        $other = $words;
        if ($case === 'other_decode') {
            $other[1]['word'] = 'David.';
        }
        $other[1]['end'] += $case === 'overlap' ? 0.8 : 0.1;
        $evidence->once('windows', static fn (): array => $case === 'no_window' ? [] : [['start' => 0.0, 'end' => 12.0, 'words' => $other]]);
        $samples = [];
        for ($i = 0; $i <= 13; $i++) {
            $samples[] = ['time' => 3.0 + $pause + $i / 10.0, 'rms' => ($case === 'competing_sound' && $i === 8) || $case === 'no_quiet' || $i < 6 || $i >= 10 ? -20.0 : -65.0];
            if ($case === 'dropout' && $i === 6) {
                $samples[array_key_last($samples)]['rms'] = -999.0;
            }
        }
        $evidence->once('levels', static fn () => $case === 'no_levels' ? null : new SoundLevels($samples, -40.0));
        $evidence->once('timeline', static fn () => AudioTimeline::fromArray([
            'model' => 'test', 'model_revision' => '1', 'audio_seconds' => 12.0, 'window_seconds' => 12.0,
            'windows' => [['start' => 0.0, 'end' => 12.0, 'speech' => 1.0, 'music' => $case === 'music' ? 1.0 : 0.0, 'singing' => 0.0]],
        ]));
        $cues = [['start' => 1.0, 'end' => 3.7 + $pause, 'text' => $case === 'other_cue' ? 'We praise. God.' : 'We praise God.']];
        $decision = ['time' => 3.0, 'word_before' => $words[0], 'word_after' => $words[1]];

        $candidate = new SpokenEndCandidate;
        $result = $candidate->onTo($evidence, $cues, $words, 3.0, $decision);
        self::assertSame($reason, $candidate->assessments[0]['decision']);

        return $result;
    }
}
