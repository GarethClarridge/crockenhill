<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndVoiceRun;
use App\Services\ChurchService\SongTailLastLyric;
use App\Services\ChurchService\SongTailSpeechOnset;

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
        if ($this->isBreath($evidence, $stems, $run)) {
            while ($index >= 0 && $voice[$index] <= SongEndOutro::BREATH_DB) {
                $index--;
            }
            $run = $index < 0 ? null : SongEndVoiceRun::at($stems, $index);
            if ($run === null || ! array_any($evidence->cues(), static fn (array $cue): bool => $cue['start'] < $run->end && $cue['end'] > $run->start && preg_match('/\p{L}/u', $cue['text']) === 1)) {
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
            $spoken = $this->afterTheSinging($evidence, $stems, $run, $cut, $lyrics);
            if ($spoken === null || $spoken->start <= $protected || $this->isBreath($evidence, $stems, $spoken)) {
                return $hold($reason);
            }
            $onset = $spoken->start;
        } else {
            $onset = $this->firstTalking($evidence, $stems, $run, $cut, $protected, $lyrics);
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
            || ($mixed['time'] < $onset && ($this->lyric->lastHeardSinging($evidence, $mixed['time'], $onset, $lyrics) ?? -INF) >= $mixed['time'])) {
            return $hold('protected_breath_interval');
        }
        $this->assessed($from, $onset, $existing ? 'speech' : 'new_suppression');
        // Without the talking, nothing holds the song open once its music has gone (336041).
        $gone = isset($mixed['voice_removal'], $stems['instruments_db']) ? $this->outro->whereTheSoundDiesAway($stems, $mixed['time'], $onset) : null;

        return $gone === null || $gone['time'] <= $onset ? $mixed : [...$mixed, 'time' => $gone['time'], 'fade_out' => round($gone['time'] - $onset, 3)];
    }

    /**
     * Whether a voice is a breath: never loud, and no word two decodes agree on starts in it. Someone who has only begun
     * to speak at the cut is as loud as they go on to be (3962), and a quiet speaker is still speaking (3050, 336041).
     * A word written down in the silence before a voice is that voice's.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    private function isBreath(OutputEdgeEvidence $evidence, array $stems, SongEndVoiceRun $run): bool
    {
        return $run->loudest($stems, $run->end) <= SongEndOutro::BREATH_DB
            && $this->lyric->agreedWords($evidence, $run->before($stems)->end ?? $run->start, $run->end) === [];
    }

    /**
     * Where the talking first began: a speaker pauses, so every voice before it that is also talking counts, however
     * long the rest between them (336041). A breath counts only where it runs into the words (3222).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    private function firstTalking(OutputEdgeEvidence $evidence, array $stems, SongEndVoiceRun $run, float $cut, float $protected, ?string $lyrics): float
    {
        $onset = $run->start;
        while (($before = $run->before($stems)) !== null
            && ! $before->soundsWithoutSpeech($evidence->timeline()->windows ?? [])
            && $this->notTalking($evidence, $stems, $run = $before->through($run), $cut, $protected, $lyrics) === null) {
            if (! $this->isBreath($evidence, $stems, $before) || $onset - $before->end < SongEndOutro::PAUSE_SECONDS - 1e-6) {
                $onset = $before->start;
            }
        }

        return $onset;
    }

    /**
     * The talking at the end of a voice that sang and then spoke without a rest (1340, 939, 335851). It begins at the
     * quietest moment before the first words agreed on where the classifier hears speech over an outro: a held "Holy
     * Ghost" scores a little (3282). A window that runs on past the cut may be hearing what follows it, over a last line still held (4750, 73036), so it does not count.
     * Without the lyrics nothing says where the singing stopped, and a voice no louder before
     * the split than at it has no dip there: a held "rejoice" had flickered on the separated track (2819).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    private function afterTheSinging(OutputEdgeEvidence $evidence, array $stems, SongEndVoiceRun $run, float $cut, ?string $lyrics): ?SongEndVoiceRun
    {
        if (trim($lyrics ?? '') === '') {
            return null;
        }
        $windows = $evidence->timeline()->windows ?? [];
        $sung = $this->lyric->lastHeardSinging($evidence, $run->start, $cut, $lyrics) ?? $run->start;
        $words = $this->lyric->agreedWords($evidence, max($sung, $run->start), min($cut, $run->end));
        $first = array_find_key($words, static fn (float $word): bool => $run->from($word, $cut)->isTalkingThroughout($windows)
            && array_any($windows, static fn (array $window): bool => $window['start'] <= $word && $word < $window['end'] && $window['end'] <= $cut && $window['speech'] >= SongTailSpeechOnset::OUTRO_SPEECH));
        $spoken = $first === null ? null : $run->quietestStart($stems, $words[$first - 1] ?? $sung, $words[$first]);

        return $spoken !== null && $run->loudest($stems, $spoken->start) > $spoken->loudest($stems, $spoken->start) ? $spoken : null;
    }

    /**
     * Whether two decodes heard the song's own words in a voice. A held word flickers on the separated track, so one
     * begun just before it counts where there was no pause between (2819); one stretched to it over a rest does not (2277).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    private function sings(OutputEdgeEvidence $evidence, array $stems, SongEndVoiceRun $run, float $cut, ?string $lyrics): bool
    {
        $word = $this->lyric->lastHeardSinging($evidence, $run->start, $cut, $lyrics);
        while ($word !== null && $word < $run->start) {
            $before = $run->before($stems);
            if ($before === null || $run->start - $before->end >= SongEndOutro::PAUSE_SECONDS - 1e-6) {
                return false;
            }
            $run = $before;
        }

        return $word !== null;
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
            $this->isBreath($evidence, $stems, $run) => 'no_louder_than_a_breath',
            $run->start <= $protected => 'protected_start',
            trim($lyrics ?? '') === '' => 'missing_lyrics',
            $this->sings($evidence, $stems, $run, $cut, $lyrics) => 'aligned_lyric',
            $run->talksOutOfTheSingingsWindow($stems, $evidence->timeline()->windows ?? [], $cut) => null,
            default => $run->speechConflict($evidence->timeline()->windows ?? [], $until),
        };
    }

    /** Replay records each outcome without retaining transcripts or mutable state in the planner. */
    protected function assessed(float $from, ?float $onset, string $reason): void {}
}
