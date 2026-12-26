<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndSpokenWords;
use App\Services\ChurchService\SongEndVoiceRun;
use App\Services\ChurchService\SongTailLastLyric;

/**
 * Follow speech already audible at the planned removal, or still audible at the cut.
 * When evidence is inconclusive retain E38, including its breath and leakage corrections.
 */
class SpokenOutroRemoval extends VoiceLeftAtEnd
{
    public function __construct(
        private readonly SongEndOutro $outro,
        private readonly SongTailLastLyric $lyric,
        private readonly SongEndSpokenWords $words,
    ) {
        parent::__construct($outro, $lyric);
    }

    public function fromWhereItBegan(OutputEdgeEvidence $evidence, float $start, ?string $lyrics, array $decision, ?array $stems): array
    {
        $cut = (float) $decision['time'];
        $existing = isset($decision['voice_removal']['from']);
        if (! $existing && EdgeReason::of($decision) === EdgeReason::SongEndNoMusicLeft
            && ($decision['song_music_edge']['placed_reason'] ?? null) === EdgeReason::SongEndSilence->value) {
            return $this->overLastNote($evidence, $start, $lyrics, $decision);
        }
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
        if (! SongEndVoiceRun::active($voice, $index)) {
            return $hold('quiet_at_removal');
        }
        $run = SongEndVoiceRun::at($stems, $index);
        if ($run === null) {
            return $hold('unobserved_onset');
        }
        $onset = $run->start;
        if ($onset >= $from) {
            return $hold('already_at_onset');
        }
        if ($onset <= max($start, $decision['last_lyric']['end'] ?? 0.0)) {
            return $hold('protected_start');
        }
        if (trim($lyrics ?? '') === '') {
            return $hold('missing_lyrics');
        }
        if ($this->lyric->heardSinging($evidence, $onset, $cut, $lyrics)) {
            return $hold('aligned_lyric');
        }
        $until = min($cut, $run->end);
        $timeline = $evidence->timeline();
        $conflict = $run->speechConflict($timeline->windows ?? [], $until);
        if ($conflict !== null) {
            return $hold($conflict);
        }
        $ownership = $this->words->evidence($evidence, $lyrics, $evidence->cues(), $decision['speech_cue']['text'] ?? null, $timeline);
        $agreed = $this->words->inLastRun($ownership, [
            'speech' => $until, 'last_sung' => $from, 'frame_seconds' => $step,
            'sung_runs' => [['start' => $onset, 'end' => $until]],
        ]);
        if ($agreed === null || $agreed['sounds'] !== []) {
            return $hold('unconfirmed_speech');
        }
        $proposal = $decision;
        if (! $existing) {
            if (! isset($stems['instruments']['disk'], $stems['instruments']['path'])) {
                return $hold('missing_instruments');
            }
            $proposal['voice_removal'] = ['from' => $onset, 'instruments' => $stems['instruments'], 'instruments_start' => $stems['start']];
        }
        $mixed = $this->outro->takenOutFrom($stems, $proposal, $onset);
        if (! $existing && $mixed['time'] < $cut - 1e-6) {
            return $hold('mix_would_shorten_music');
        }
        if ($mixed['time'] <= max($start, $stems['start'], $decision['last_lyric']['end'] ?? 0.0)
            || ($mixed['time'] < $onset && $this->lyric->heardSinging($evidence, $mixed['time'], $onset, $lyrics))) {
            return $hold('protected_breath_interval');
        }
        $this->assessed($from, $onset, $existing ? 'speech' : 'new_suppression');

        return $mixed;
    }

    /**
     * A silence cut can move back onto a spoken seating direction when the last note is measured (§3222).
     * The service transcript and a separate decode identify the phrase even when the words are stretched.
     * Only the separated track times it. Keep the last note and refuse a mix that would shorten it.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function overLastNote(OutputEdgeEvidence $evidence, float $start, ?string $lyrics, array $decision): array
    {
        $cut = (float) $decision['time'];
        if ($lyrics === null || trim($lyrics) === '') {
            return $decision;
        }
        $direction = null;
        foreach ($evidence->cues() as $cue) {
            if ($cue['start'] < $start || $cue['start'] >= $cut) {
                continue;
            }
            $terms = $this->lyric->terms($cue['text']);
            if (preg_match('/^(?:do )?(?:please )?(?:sit down|be seated|remain standing|stay standing)(?: please)?$/D', implode(' ', $terms)) === 1) {
                $direction = $cue;
            } elseif ($terms !== [] && $terms !== ['thank', 'you']) {
                $direction = null;
            }
        }
        if ($direction === null) {
            return $decision;
        }
        $phrase = $this->lyric->terms($direction['text']);
        if (str_contains(implode(' ', $this->lyric->terms($lyrics)), implode(' ', array_diff($phrase, ['do', 'please'])))) {
            return $decision;
        }
        $prepared = PlannedSongEvidence::endCuts([$decision])[0];
        $stems = $evidence->stems($prepared['cut'], $prepared['tail_end'] ?? null);
        if ($stems === null || $direction['start'] <= $stems['start'] || $stems['frame_seconds'] <= 0.0
            || $cut > $stems['start'] + min(count($stems['voice_db']), count($stems['instruments_db'])) * $stems['frame_seconds']) {
            return $decision;
        }
        $index = (int) floor(($direction['start'] - $stems['start']) / $stems['frame_seconds']);
        while (isset($stems['voice_db'][$index]) && ! SongEndVoiceRun::active($stems['voice_db'], $index)) {
            $index++;
        }
        $run = SongEndVoiceRun::at($stems, $index);
        if ($run === null || $run->start < $direction['start'] || $run->start >= min($direction['end'], $cut)
            || $run->speechConflict($evidence->timeline()->windows ?? [], $cut) !== null
            || $run->start <= ($decision['last_lyric']['end'] ?? 0.0)
            || $this->lyric->heardSinging($evidence, $run->start, $cut, $lyrics)) {
            return $decision;
        }
        foreach ($evidence->decodedWindows() as $decode) {
            if ($decode['start'] > $run->start || $decode['end'] <= $run->start) {
                continue;
            }
            foreach ($decode['words'] as $index => $word) {
                if ($word['start'] > $run->start || ($decode['words'][$index + count($phrase) - 1]['end'] ?? -INF) <= $run->start
                    || $this->lyric->terms(implode(' ', array_column(array_slice($decode['words'], $index, count($phrase)), 'word'))) !== $phrase) {
                    continue;
                }
                $removal = ['from' => $run->start, 'instruments' => $stems['instruments'], 'instruments_start' => $stems['start']];
                $mixed = $this->outro->takenOutFrom($stems, [...$decision, 'voice_removal' => $removal], $run->start);
                if ($mixed['time'] < $cut - 1e-6 || ! isset($mixed['voice_removal'])) {
                    return $decision;
                }
                $this->assessed($cut, $run->start, 'seating_direction');

                return $mixed;
            }
        }

        return $decision;
    }

    /** Replay records each outcome without retaining transcripts or mutable state in the planner. */
    protected function assessed(float $from, ?float $onset, string $reason): void {}
}
