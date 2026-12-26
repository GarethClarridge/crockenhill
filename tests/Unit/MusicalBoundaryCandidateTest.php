<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\MusicalBoundaryCandidate;

final class MusicalBoundaryCandidateTest extends TestCase
{
    #[Test]
    #[TestWith([9])]
    #[TestWith([10])]
    #[TestWith([11])]
    #[TestWith([40])]
    #[TestWith([80])]
    public function a_rest_inside_the_same_song_does_not_end_it(int $rest): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 20, 26.0), ...array_fill(0, $rest, 0.0),
            ...array_fill(0, 20, 26.0), ...array_fill(0, 10, 0.0)];
        $trace = $this->trace($notes);
        self::assertSame('observed', $trace['status']);
        self::assertEqualsWithDelta(1.0, $trace['first'], 0.001);
        self::assertEqualsWithDelta((49 + $rest) / 10, $trace['last'], 0.001);
    }

    #[Test]
    public function an_independent_song_change_excludes_the_following_notes(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 20, 26.0), ...array_fill(0, 40, 0.0),
            ...array_fill(0, 20, 26.0), ...array_fill(0, 10, 0.0)];
        $trace = $this->trace($notes, until: 5.0);
        self::assertEqualsWithDelta(2.9, $trace['last'], 0.001);
        self::assertLessThanOrEqual(5.0, $trace['safe_until']);
    }

    #[Test]
    public function soft_notes_before_and_after_a_long_instrumental_passage_are_retained(): void
    {
        $music = array_merge(...array_fill(0, 100, [14.0, 45.0, 18.0, 30.0]));
        $notes = [...array_fill(0, 6, 0.0), ...$music, ...array_fill(0, 6, 0.0)];
        $trace = $this->trace($notes, overrides: [6 => -52.0, 405 => -55.0, 406 => -58.0, 407 => -61.0]);
        self::assertSame('observed', $trace['status']);
        self::assertEqualsWithDelta(0.6, $trace['first'], 0.001);
        self::assertEqualsWithDelta(40.5, $trace['last'], 0.001);
        self::assertGreaterThan(40.7, $trace['safe_until']);
        $edit = MusicalBoundaryCandidate::edit($trace, 5.0, 4.0, 3.0);
        self::assertNotNull($edit);
        self::assertEqualsWithDelta(0.0, $edit['start'], 0.001);
        self::assertEqualsWithDelta(41.2, $edit['end'], 0.001);
        self::assertEqualsWithDelta(40.8, $edit['end'] - $edit['fade'], 0.001);
        self::assertEqualsWithDelta(40.8, MusicalBoundaryCandidate::edit($trace, 0.0, 0.0, 0.0)['end'], 0.001);
    }

    #[Test]
    public function missing_audio_speech_and_an_exhausted_window_cannot_prove_a_gap(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 30, 24.0), ...array_fill(0, 10, 0.0)];
        self::assertSame('unconfirmed_gap', $this->trace($notes, until: 3.8)['status']);
        self::assertNull($this->trace($notes, until: 3.8)['safe_until']);
        self::assertNull(MusicalBoundaryCandidate::edit($this->trace($notes, until: 3.8), 1, 1, 1));
        self::assertSame('possible_speech', $this->trace($notes, speech: 0.9)['status']);
        self::assertSame('conflicting_music', $this->trace($notes, music: 0.1)['status']);
        self::assertSame('dropout', $this->trace($notes, overrides: [35 => -INF])['status']);
        self::assertSame('incomplete_coverage', $this->trace($notes, overrides: [41 => null])['status']);
        self::assertSame('missing_evidence', MusicalBoundaryCandidate::trace(null, null, null, 0, 1)['status']);
    }

    #[Test]
    public function steady_hum_or_a_click_without_sustained_pitch_gives_no_boundary(): void
    {
        self::assertSame('no_notes', $this->trace(array_fill(0, 100, 13.0))['status']);
        $click = array_fill(0, 100, 0.0);
        $click[12] = 55.0;
        self::assertSame('no_notes', $this->trace($click)['status']);
    }

    #[Test]
    public function an_internal_dead_feed_holds_the_edit_without_erasing_measured_edges(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 30, 24.0), ...array_fill(0, 10, 0.0)];
        $trace = $this->trace($notes, overrides: [20 => -999.0, 21 => -999.0]);
        self::assertSame('dropout', $trace['status']);
        self::assertSame('observed', $trace['start_status']);
        self::assertSame('observed', $trace['end_status']);
        self::assertNull(MusicalBoundaryCandidate::edit($trace, 1.0, 1.0, 0.0));
    }

    #[Test]
    public function a_measured_attack_survives_an_unfinished_ending_and_a_noisy_rest(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 20, 24.0), ...array_fill(0, 10, 0.0), ...array_fill(0, 10, 24.0)];
        $trace = $this->trace($notes, overrides: [31 => -81.0, 9 => -38.0, 8 => -35.0, 7 => -53.0, 6 => -50.0]);
        self::assertSame('observed', $trace['start_status']);
        self::assertSame('unconfirmed_gap', $trace['end_status']);
        self::assertEqualsWithDelta(0.8, $trace['attack'], 0.001);
        self::assertNull($trace['decay']);
    }

    #[Test]
    public function speech_between_two_musical_passages_is_not_an_instrumental_rest(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 30, 24.0), ...array_fill(0, 70, 0.0),
            ...array_fill(0, 30, 24.0), ...array_fill(0, 10, 0.0)];
        $trace = $this->trace($notes, speechWindow: 5);
        self::assertSame('ambiguous_songs', $trace['status']);
        self::assertNull(MusicalBoundaryCandidate::edit($trace, 0.0, 0.0, 0.0));
        self::assertSame('observed', $this->trace($notes)['status']);
    }

    #[Test]
    public function an_isolated_low_reading_during_a_rest_does_not_veto_two_observed_edges(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 10, 24.0), ...array_fill(0, 10, 0.0),
            ...array_fill(0, 10, 24.0), ...array_fill(0, 10, 0.0)];
        self::assertSame('observed', $this->trace($notes, overrides: [25 => -81.0])['status']);
        self::assertSame('dropout', $this->trace($notes, overrides: [25 => -81.0, 26 => -85.0])['status']);
        self::assertSame('dropout', $this->trace($notes, overrides: [15 => -81.0])['status']);
    }

    #[Test]
    public function weak_classifier_scores_cannot_discard_pitch_on_either_side_of_a_recognised_phrase(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_fill(0, 30, 24.0), ...array_fill(0, 20, 0.0),
            ...array_fill(0, 30, 24.0), ...array_fill(0, 10, 0.0)];
        foreach ([0, 5] as $weak) {
            $trace = $this->trace($notes, weakWindow: $weak);
            self::assertSame('conflicting_music', $trace['status']);
            self::assertNull(MusicalBoundaryCandidate::edit($trace, 0, 0, 0));
        }
    }

    #[Test]
    public function a_mixed_spoken_onset_needs_a_live_dip_and_a_fresh_rise_even_when_pitch_persists(): void
    {
        $notes = [...array_fill(0, 10, 0.0), ...array_merge(...array_fill(0, 30, [15.0, 40.0]))];
        $dip = array_fill(49, 4, -48.0);
        $trace = $this->trace($notes, 5.0, overrides: $dip, mixedSpeech: true);
        self::assertSame('observed', $trace['end_status']);
        self::assertEqualsWithDelta(5.2, $trace['safe_until'], 0.001);
        self::assertSame('unconfirmed_gap', $this->trace($notes, 5.0, overrides: $dip)['end_status']);
        foreach ([[], array_fill(49, 4, -100.0), array_fill(49, 21, -48.0)] as $levels) {
            self::assertNotSame('observed', $this->trace($notes, 5.0, overrides: $levels, mixedSpeech: true)['end_status']);
        }
    }

    /**
     * @param  list<float>  $notes
     * @param  array<int, float|null>  $overrides
     * @return array<string, mixed>
     */
    private function trace(array $notes, ?float $until = null, float $speech = 0.0, float $music = 0.9, array $overrides = [], ?int $speechWindow = null, ?int $weakWindow = null, bool $mixedSpeech = false): array
    {
        $duration = count($notes) / 10;
        $samples = [];
        foreach ($notes as $frame => $note) {
            $rms = array_key_exists($frame, $overrides) ? $overrides[$frame] : ($note > 0 ? -30.0 : -65.0);
            if ($rms !== null) {
                $samples[] = ['time' => $frame / 10, 'rms' => $rms];
            }
        }
        $windows = [];
        for ($start = 0; $start < $duration; $start += 5) {
            $windows[] = ['start' => $start, 'end' => min($start + 5, $duration), 'music' => $speechWindow === $start || $weakWindow === $start ? 0.1 : $music, 'speech' => $speechWindow === $start ? 0.9 : $speech];
        }
        $timeline = AudioTimeline::fromArray(['model' => 'fixture', 'model_revision' => '1', 'window_seconds' => 5.0,
            'audio_seconds' => $duration, 'windows' => $windows]);

        return MusicalBoundaryCandidate::trace(new SustainedNotesTrack(0.1, $duration, $notes),
            $timeline, new SoundLevels($samples, -45.0), 0.0, $until ?? $duration, $mixedSpeech);
    }
}
