<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SentenceStart;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SpokenStartCandidate;
use Tests\TestCase;

final class SpokenStartCandidateTest extends TestCase
{
    #[Test]
    #[TestWith([1.0])]
    #[TestWith([1.01])]
    #[TestWith([3.01])]
    public function the_same_opening_keeps_its_first_word_despite_drift(float $early): void
    {
        $result = $this->place($early);
        self::assertSame(4.5, $result['time']);
    }

    #[Test]
    public function a_rhetorical_pause_after_the_first_word_keeps_that_word(): void
    {
        self::assertSame(4.5, $this->place(1.01, pause: true)['time']);
    }

    #[Test]
    #[TestWith(['other_word'])]
    #[TestWith(['repeated_amen'])]
    #[TestWith(['no_window'])]
    #[TestWith(['same_decode'])]
    #[TestWith(['dropout'])]
    #[TestWith(['no_quiet'])]
    #[TestWith(['competing_sound'])]
    #[TestWith(['no_levels'])]
    public function uncertain_ownership_records_review_without_changing_the_baseline(string $case): void
    {
        $this->place(1.0, $case);
    }

    #[Test]
    public function an_uncertain_join_keeps_the_first_word_pass_available_as_in_sermon_1313(): void
    {
        $result = $this->place(3.01, 'no_window');
        self::assertSame(SentenceStart::sentenceStartResult('kept', 7.0, null, null), $result);
    }

    #[Test]
    public function the_editorial_lead_cannot_cross_the_previous_part(): void
    {
        self::assertSame(4.8, $this->place(1.01, floor: 4.8)['time']);
    }

    #[Test]
    public function conflicting_words_in_overlapping_windows_are_reported_without_moving_a_kept_start(): void
    {
        $evidence = new OutputEdgeEvidence(new MediaProcessingLog);
        $window = ['start' => 0.0, 'end' => 8.0, 'words' => [
            ['start' => 4.0, 'end' => 5.0, 'word' => 'this'],
            ['start' => 5.0, 'end' => 6.0, 'word' => 'morning'],
        ]];
        $other = $window;
        $other['words'][0]['word'] = 'Amen.';
        $evidence->once('windows', static fn (): array => [$window, $window, $other]);
        $candidate = new SpokenStartCandidate;
        $kept = SentenceStart::sentenceStartResult('kept', 5.0, null, null);
        self::assertSame($kept, $candidate->whereTheSpeechBegins($evidence, $window['words'], $kept, 5.0, 0.0));
        self::assertSame('conflicting_pairs', $candidate->assessments[0]['decision']);
    }

    /** @return array<string, mixed> */
    private function place(float $early, string $case = '', bool $pause = false, float $floor = 0.0): array
    {
        $evidence = new OutputEdgeEvidence(new MediaProcessingLog);
        $samples = [];
        for ($frame = 0; $frame <= 120; $frame++) {
            $samples[] = ['time' => $frame / 10.0, 'rms' => ($case === 'no_quiet' || ($case === 'competing_sound' && $frame === 30) || ($frame >= 50 && (! $pause || $frame <= 54 || $frame >= 75))) ? -20.0 : -60.0];
            if ($case === 'dropout' && $frame === 49) {
                $samples[array_key_last($samples)]['rms'] = -999.0;
            }
        }
        $evidence->once('levels', static fn () => $case === 'no_levels' ? null : new SoundLevels($samples, -40.0));
        $words = [
            ['start' => 0.0, 'end' => 1.0, 'word' => 'Amen.'],
            ['start' => 5.0 - $early, 'end' => 7.5, 'word' => 'This'],
            ['start' => 7.5, 'end' => 8.2, 'word' => 'morning'],
        ];
        $other = $words;
        $other[1] = ['start' => 5.0, 'end' => 5.4, 'word' => ' This'];
        if ($case === 'other_word') {
            $other[1]['word'] = 'That';
        }
        if ($case === 'repeated_amen') {
            $other[1]['word'] = 'Amen.';
        }
        if ($case === 'same_decode') {
            $other = $words;
        }
        $evidence->once('windows', static fn (): array => $case === 'no_window' ? [] : [['start' => 0.0, 'end' => 12.0, 'words' => $other]]);

        $candidate = new SpokenStartCandidate;
        $result = $candidate->whereTheSpeechBegins($evidence, $words, SentenceStart::sentenceStartResult('kept', 7.0, null, null), 7.0, $floor);
        if ($case !== '') {
            self::assertSame((new SmearedStart)->whereTheSpeechBegins($evidence, $words, SentenceStart::sentenceStartResult('kept', 7.0, null, null), 7.0, $floor), $result);
        }
        self::assertSame([['time' => 7.0, 'onset' => $case === '' ? 5.0 : null, 'placed' => $result['time'], 'decision' => $case === '' ? 'aligned_opening' : 'uncertain_opening']], $candidate->assessments);

        return $result;
    }
}
