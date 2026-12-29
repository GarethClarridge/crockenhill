<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndVoiceRun;
use App\Services\ChurchService\SongTailLastLyric;

/**
 * Take out the last talking before a song's cut, from where the separated voice came back. Nobody has to be speaking at
 * the cut itself, and the words need not agree: over music they are stretched across seconds (heard 28 December 2026).
 * The song's own words, singing, and a voice no louder than a breath are left in. When evidence is inconclusive retain
 * E38, including its breath and leakage corrections.
 */
class SpokenOutroRemoval extends VoiceLeftAtEnd
{
    public function __construct(
        private readonly SongEndOutro $outro,
        private readonly SongTailLastLyric $lyric,
    ) {
        parent::__construct($outro, $lyric);
    }

    public function fromWhereItBegan(OutputEdgeEvidence $evidence, float $start, ?string $lyrics, array $decision, ?array $stems): array
    {
        $cut = (float) $decision['time'];
        $existing = isset($decision['voice_removal']['from']);
        $from = $existing ? (float) $decision['voice_removal']['from'] : $cut;
        $onset = null;
        $hold = function (string $reason) use ($from, &$onset, $evidence, $start, $lyrics, $decision, $stems): array {
            $this->assessed($from, $onset, $reason);

            return parent::fromWhereItBegan($evidence, $start, $lyrics, $decision, $stems);
        };
        if ($stems === null) {
            return $hold('missing_stems');
        }
        if ($stems['frame_seconds'] <= 0) {
            $this->assessed($from, null, 'invalid_frame');

            return $decision;
        }
        if ($from > $cut + 1e-6) {
            return $hold('removal_after_cut');
        }
        $step = $stems['frame_seconds'];
        $voice = $stems['voice_db'];
        if ($stems['start'] > $from || $cut - 1e-6 > $stems['start'] + count($voice) * $step
            || count($stems['instruments_db'] ?? []) !== count($voice)) {
            return $hold('incomplete_stems');
        }
        // At a cut the first excluded frame might be the next speaker. Only trace audible frames.
        $index = min((int) floor(($from - $stems['start']) / $step + 1e-6),
            (int) ceil(($cut - $stems['start']) / $step - 1e-6) - 1);
        while ($index >= 0 && ! SongEndVoiceRun::active($voice, $index)) {
            $index--;
        }
        if ($index < 0) {
            return $hold('no_voice_before');
        }
        $run = SongEndVoiceRun::at($stems, $index);
        if ($run === null) {
            return $hold('unobserved_onset');
        }
        // A faint return after the last words must not hide them. A louder run
        // still has to pass the lyric, classifier and mix checks below.
        if ($run->loudest($stems, min($cut, $run->end)) <= SongEndOutro::BREATH_DB) {
            while ($index >= 0 && $voice[$index] <= SongEndOutro::BREATH_DB) {
                $index--;
            }
            $run = $index < 0 ? null : SongEndVoiceRun::at($stems, $index);
            if ($run === null || ! array_any($evidence->cues(), static fn (array $cue): bool => $cue['end'] <= $cut
                && $cue['start'] < $run->end && $cue['end'] > $run->start && preg_match('/\p{L}/u', $cue['text']) === 1)) {
                return $hold('no_louder_than_a_breath');
            }
        }
        $onset = $run->start;
        if ($onset >= $from) {
            return $hold('already_at_onset');
        }
        $protected = max($start, $decision['last_lyric']['end'] ?? 0.0);
        $reason = $this->notTalking($evidence, $stems, $run, $cut, $protected, $lyrics);
        if ($reason !== null) {
            return $hold($reason);
        }
        while (($run = $run->joinedToTheVoiceBefore($stems)) !== null && $this->notTalking($evidence, $stems, $run, $cut, $protected, $lyrics) === null) {
            $onset = $run->start;
        }
        $proposal = $decision;
        if (! $existing) {
            if (! isset($stems['instruments']['disk'], $stems['instruments']['path'])) {
                return $hold('missing_instruments');
            }
            $proposal['voice_removal'] = ['from' => $onset, 'instruments' => $stems['instruments'], 'instruments_start' => $stems['start']];
        }
        $mixed = $this->outro->takenOutFrom($stems, $proposal, $onset);
        if ($mixed['time'] <= max($start, $stems['start'], $decision['last_lyric']['end'] ?? 0.0)
            || ($mixed['time'] < $onset && $this->lyric->heardSinging($evidence, $mixed['time'], $onset, $lyrics))) {
            return $hold('protected_breath_interval');
        }
        $this->assessed($from, $onset, $existing ? 'speech' : 'new_suppression');

        return $mixed;
    }

    /**
     * Why a return of voice before the cut may be something other than talking, or null when it is talking.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    private function notTalking(OutputEdgeEvidence $evidence, array $stems, SongEndVoiceRun $run, float $cut, float $protected, ?string $lyrics): ?string
    {
        $until = min($cut, $run->end);

        return match (true) {
            $run->loudest($stems, $until) <= SongEndOutro::BREATH_DB => 'no_louder_than_a_breath',
            $run->start <= $protected => 'protected_start',
            trim($lyrics ?? '') === '' => 'missing_lyrics',
            $this->lyric->heardSinging($evidence, $run->start, $cut, $lyrics) => 'aligned_lyric',
            default => $run->speechConflict($evidence->timeline()->windows ?? [], $until),
        };
    }

    /** Replay records each outcome without retaining transcripts or mutable state in the planner. */
    protected function assessed(float $from, ?float $onset, string $reason): void {}
}
