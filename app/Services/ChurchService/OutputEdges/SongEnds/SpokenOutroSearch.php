<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndSpokenWords;
use App\Services\ChurchService\SongEndVoiceRun;
use App\Services\ChurchService\SongTailLastLyric;

/**
 * Anchor the agreed phrase to the voice it falls in, or the first
 * voice after a quiet estimate. Never search through an intervening voice.
 * The existing mix, last-sung and E38 rules stay fixed for this comparison.
 */
class SpokenOutroSearch extends SongEndOutro
{
    public function ending(array $stems, float $onset, float $cut, ?array $ownership = null): ?array
    {
        $baseline = parent::ending($stems, $onset, $cut, $ownership);
        $observed = null;
        $hold = function (string $reason) use ($onset, &$observed, $baseline): ?array {
            $this->assessed($onset, $observed, $reason);

            return $baseline;
        };
        if ($baseline === null || $ownership === null || trim($ownership['lyrics']) === '') {
            return $hold('missing_ending_or_ownership');
        }
        $voice = $stems['voice_db'];
        $step = $stems['frame_seconds'];
        $index = (int) floor(($onset - $stems['start']) / $step + 1e-6);
        if (! isset($voice[$index]) || count($voice) !== count($stems['instruments_db'])) {
            return $hold('incomplete_stems');
        }
        while (isset($voice[$index]) && ! SongEndVoiceRun::active($voice, $index)) {
            $index++;
        }
        if (! isset($voice[$index])) {
            return $hold('no_return');
        }
        $run = SongEndVoiceRun::at($stems, $index);
        if ($run === null) {
            return $hold('unobserved_onset');
        }
        $observed = $run->start;
        if (abs($baseline['speech'] - $observed) < 1e-6) {
            return $hold('same_onset');
        }
        $until = $run->end;
        $conflict = $run->speechConflict($ownership['timeline'], $until);
        if ($conflict !== null) {
            return $hold($conflict);
        }
        $agreed = app(SongEndSpokenWords::class)->inLastRun($ownership, [
            'speech' => $until, 'last_sung' => $observed, 'frame_seconds' => $step,
            'sung_runs' => [['start' => $observed, 'end' => $until]],
        ]);
        if ($agreed === null || $agreed['sounds'] !== []) {
            return $hold('unconfirmed_speech');
        }
        $reading = parent::voice($stems, $observed);
        if ($reading['speech'] !== $observed || empty($reading['sung_runs'])) {
            return $hold('unresolved_singing');
        }
        $candidate = parent::ending($stems, $observed, $cut, $ownership);
        if ($candidate === null || $candidate['time'] < $candidate['last_sung']) {
            return $hold('incomplete_outro');
        }
        $affected = min($candidate['voice_removal']['from'] ?? INF, $candidate['time'] - $candidate['fade_out']);
        $through = max($baseline['time'], $candidate['time']);
        if (app(SongTailLastLyric::class)->crossesOwnership($ownership, $affected, $through, $stems['start'])) {
            return $hold('aligned_lyric');
        }
        $this->assessed($onset, $observed, 'agreed_return');

        return $candidate;
    }

    /** Replay records each outcome without retaining transcripts or mutable state in the planner. */
    protected function assessed(float $estimate, ?float $onset, string $reason): void {}
}
