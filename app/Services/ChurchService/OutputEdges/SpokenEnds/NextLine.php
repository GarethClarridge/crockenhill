<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\WordEdges\HeardOpening;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A sermon's end beside a song, kept before the line that introduces the song. */
class NextLine
{
    /**
     * How far after the next cue's start a K16 kept line's last word may be decoded and still be that line's:
     * whole-second cues ran 0.01–0.30 s ahead of the words at 1193, 1031 and 1375 (defect-fix plan F6, 10-30).
     */
    private const KEPT_WORD_CUE_DRIFT = 0.5;

    /**
     * A cut this near a kept word's decoded end is not clipping it: decodes end words early. The operator heard
     * cuts 0.02 s (1135, 3722.2 against 3722.22), 0.12 s (1154, 1623.4 against 1623.52) and 0.15 s (1135, 1586.22
     * against 1586.37) inside a decoded end as right; the heard defects are 0.3 s (249ce9a3) and 0.96 s (3c21ce64) in.
     */
    private const CLIPPED_WORD_MARGIN = 0.2;

    /** Run 128 needs a rise beyond the overlapping decode. A later pause can be inside the announcement. */
    private const NEXT_WORD_REACH = 3.0;

    public function __construct(
        private readonly HeardOpening $heardOpening,
        private readonly SpokenEndTail $spokenEndTail,
    ) {}

    /**
     * A K16 end keeps none of the following line. Its decoded opening bounds the cut; a cue-only
     * start cannot shorten the kept word's tail (932's Amen and 1371's "fear" run past that start).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words
     * @return array<string, mixed>
     */
    public function before(array $decision, array $cues, array $introduction, array $words = [], ?SoundLevels $levels = null): array
    {
        foreach ($cues as $index => $cue) {
            if (abs($cue['end'] - $introduction['end']) > 0.001 || trim($cue['text']) !== $introduction['line']) {
                continue;
            }
            foreach (array_slice($cues, $index + 1) as $next) {
                if (! TranscriptCueEvidence::hasWords($next)) {
                    continue;
                }

                $bound = $next['start'];
                $heardNext = null;
                if ($words !== []) {
                    $lastWord = $decision['word_before'] ?? null;
                    $heard = DecodedWords::merged($words);
                    $keptWords = array_values(array_filter($heard, static fn (array $word): bool => $lastWord !== null
                        && $word['start'] <= $lastWord['start'] + 0.001 && TranscriptCueEvidence::tokens($word['word']) !== []));
                    $keptWord = $keptWords[array_key_last($keptWords)] ?? null;
                    $keptTokens = $keptWord === null ? [] : TranscriptCueEvidence::tokens($keptWord['word']);
                    $closingTokens = TranscriptCueEvidence::tokens($cue['text']);
                    // A pause already beyond the closing line must not protect an announcement or answering Amen. A
                    // kept word the next line does not say, decoded just after the next cue's start, is the closing
                    // line's: 1193's whole-second cues start the next line at 889.00, its "do that" decoded to 889.35.
                    // Later than that it is a word said again: 1273's answering "Amen." 1.34 s on.
                    $drifted = $keptWord !== null && $keptWord['start'] < $next['start'] + self::KEPT_WORD_CUE_DRIFT
                        && ! in_array(end($keptTokens), TranscriptCueEvidence::tokens($next['text']), true);
                    if ($keptWord !== null && ($keptWord['start'] < $next['start'] || $drifted) && end($keptTokens) === end($closingTokens)) {
                        $opening = $this->heardOpening->openingHeard($next, $heard, min($next['start'], $cue['end']));
                        $firstToken = TranscriptCueEvidence::tokens($next['text'])[0];
                        if ($opening !== null && (TranscriptCueEvidence::tokens($opening['word']['word'])[0] ?? null) === $firstToken
                            && $opening['word']['end'] - $opening['word']['start'] <= EdgeTimings::ANCHOR_REACH) {
                            $bound = $opening['word']['start'];
                            $heardNext = $opening['word']['start'];
                        } else {
                            $tail = $this->spokenEndTail->after([...$decision, 'time' => $lastWord['end'] ?? 0.0]);
                            $bound = max($bound, $tail['time']);
                        }
                    }
                }

                $bounded = $decision['time'] >= $bound
                    ? [...$decision, 'time' => $bound, 'next_line_starts_at' => $next['start'], 'next_line_bound' => $bound]
                    : $decision;

                return $words === [] ? $bounded : $this->placedBySound($bounded, $decision, $cue, $next, DecodedWords::merged($words), $heardNext, $levels);
            }

            break;
        }

        return $decision;
    }

    /**
     * J1 (audio-only plan §14.5b, C1): a spoken end beside a song is placed by sound, not by the next
     * cue's start. Cue starts are coarse (whole seconds in some transcripts), so bounding the end at one
     * cut into the kept word itself (3c21ce64 at 2279.00 before "word." 2279.64–2279.96; 249ce9a3 at
     * 2170.76 inside "Dave." to 2171.06). So the end is never before the kept word's decoded end, and
     * it keeps the tail short of the next line it was bounded for. A cut with the sound still up at it
     * goes on into the first quiet before the next word (128's Amen, cut at its loudest point because
     * the decode timed "Well," inside it, 1509.94, so the decoded start is no ceiling while sound runs
     * on into it). The tail branch no longer runs on past a cue the kept word ended before
     * (b801cb72, 0.26 s into "Let's"). Where a raised cut has sound up at it and nothing quiet before
     * the next word, nothing places it and the edge is the operator's (`continuous_sound`). Ruled
     * endings hold: a cut already in a quiet, or one the next cue's start placed outside the kept word,
     * is left as it was.
     *
     * @param  array<string, mixed>  $bounded  The decision as the next cue's start bounded it
     * @param  array<string, mixed>  $placed  The decision as its pause placed it, before any bound
     * @param  array{start: float, end: float, text: string}  $closing  The kept line's last cue
     * @param  array{start: float, end: float, text: string}  $next  The cue after it
     * @param  list<array{start: float, end: float, word: string}>  $heard
     * @return array<string, mixed>
     */
    private function placedBySound(array $bounded, array $placed, array $closing, array $next, array $heard, ?float $heardNext, ?SoundLevels $levels): array
    {
        /** @var array{start: float, end: float, word: string}|null $word */
        $word = $placed['word_before'] ?? null;
        if (! is_array($word)) {
            return $bounded;
        }

        // The decode can hear the next line's own first word as the last word before the cut (a second Amen,
        // "Let's" timed over the kept word): the next cue's start stands, as it always has.
        $nextFirst = TranscriptCueEvidence::tokens($next['text'])[0] ?? null;
        if ($nextFirst !== null && (float) $word['start'] >= $next['start'] - 0.05 && (TranscriptCueEvidence::tokens($word['word'])[0] ?? null) === $nextFirst) {
            return $bounded;
        }

        // A word decoded well after the next cue's start can be said again (1273's Amen 1.3 s on): the kept
        // word is then the copy of the closing line's last word nearest its cue.
        if ((float) $word['start'] > $next['start'] + self::KEPT_WORD_CUE_DRIFT) {
            $word = $this->keptWordOfLine($closing, $heard, $word) ?? $word;
        }

        $floor = (float) $word['end'];
        $time = (float) $bounded['time'];
        $audit = ['floor' => $floor, 'placed_time' => (float) $placed['time'], 'raised_to_floor' => false, 'moved_into_quiet' => null, 'continuous_sound' => false];

        // Never inside the kept word: the next cue's start is coarse, the decode's end for the word is not.
        // A cut within a hair of the word's end stays where it was heard.
        $raised = $time < $floor - self::CLIPPED_WORD_MARGIN;
        if ($raised) {
            $audit['raised_to_floor'] = true;
            $time = max($floor, min((float) $placed['time'], $this->firstLaterThan($floor, [$heardNext, $this->decodedStartAfter($word, $heard, $levels, $floor)])));
        }

        // A tail that carries the cut on past the next cue's start into sound that is up has run into the next
        // line's first word (b801cb72: "you." ends 1763.36, "Let's" is up from 1763.4, the tail ended 1763.66).
        // Its cue's start, after the kept word, is the nearer bound.
        if ($levels !== null && ! $raised && $time > $next['start'] + 0.001 && $next['start'] >= $floor - 0.001 && $levels->soundIsUp($time)) {
            $time = (float) $next['start'];
        }

        if ($levels !== null) {
            $onsetInSound = array_any($heard, fn (array $candidate): bool => $candidate['start'] > (float) $word['start'] + 0.001 && $candidate['start'] >= $floor - 0.001 - self::CLIPPED_WORD_MARGIN
                && $candidate['start'] <= $time + 0.01 && TranscriptCueEvidence::tokens($candidate['word']) !== [] && $levels->soundRunsOnInto($floor, (float) $candidate['start']));
            if ($raised || $onsetInSound) {
                // Look only inside the following cue. When it overlaps the kept word,
                // an audible rise can still identify the next onset.
                $onset = $levels->nextWordSoundStart($floor, min($floor + self::NEXT_WORD_REACH, (float) $next['end']));
                $ceiling = $this->firstLaterThan($floor, [
                    $heardNext, $this->decodedStartAfter($word, $heard, $levels, $floor), $onset ?? (float) $next['start'],
                ]);
                [$time, $moved, $continuous] = $this->intoTheQuiet($levels, $floor, $time, $ceiling);
                $audit['moved_into_quiet'] = $moved ? $time : null;
                $audit['continuous_sound'] = $continuous && $raised;
            }
        }

        if (abs($time - (float) $bounded['time']) < 0.001 && ! $audit['continuous_sound']) {
            return $bounded;
        }

        return [...$bounded, 'time' => $time, 'next_line_starts_at' => (float) $next['start'], 'next_line_bound' => $time, 'end_by_sound' => $audit];
    }

    /**
     * The earliest of the given times that is not before $floor, or INF when none is.
     *
     * @param  list<float|null>  $times
     */
    private function firstLaterThan(float $floor, array $times): float
    {
        $later = array_filter($times, static fn (?float $time): bool => $time !== null && $time >= $floor - 0.001);

        return $later === [] ? INF : min($later);
    }

    /**
     * The decoded start of the first word after the kept word, unless sound runs on into it from the kept
     * word with no quiet between: a decode that times the next word inside the kept word's own sound
     * (128's "Well," at 1509.94 inside the Amen to 1510.4) found no pause.
     *
     * @param  array{start: float, end: float, word: string}  $word
     * @param  list<array{start: float, end: float, word: string}>  $heard
     */
    private function decodedStartAfter(array $word, array $heard, ?SoundLevels $levels, float $floor): ?float
    {
        foreach ($heard as $candidate) {
            if ($candidate['start'] > (float) $word['start'] + 0.001 && $candidate['start'] >= $floor - 0.001 && TranscriptCueEvidence::tokens($candidate['word']) !== []) {
                if ($levels !== null && $levels->soundRunsOnInto($floor, (float) $candidate['start'])) {
                    continue;
                }

                return (float) $candidate['start'];
            }
        }

        return null;
    }

    /**
     * A cut with the sound still up at it moves on into the first quiet before the next word: a level
     * at least {@see SoundLevels::ONSET_DIP_DECIBELS} under the loudest just before the cut. None found is
     * continuous sound, which the caller reports.
     *
     * @return array{0: float, 1: bool, 2: bool} The cut, whether it moved, and whether the sound is continuous
     */
    private function intoTheQuiet(SoundLevels $levels, float $floor, float $time, float $ceiling): array
    {
        $rms = static fn (array $sample): float => is_finite($sample['rms']) ? $sample['rms'] : -999.0;
        $nearest = array_reduce($levels->between($time - 0.1, $time + 0.1), static fn (?array $carry, array $sample): array => $carry === null || abs($sample['time'] - $time) < abs($carry['time'] - $time) ? $sample : $carry);
        if ($nearest === null || $rms($nearest) < $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE) {
            return [$time, false, false];
        }

        $recent = array_map($rms, $levels->between(max($floor, $time - SoundLevels::ONSET_DIP_REACH), $time));
        $loudest = $recent === [] ? $rms($nearest) : max($recent);
        $quiet = array_values(array_filter($levels->between($time, is_finite($ceiling) ? $ceiling : $time), static fn (array $sample): bool => $rms($sample) <= $loudest - SoundLevels::ONSET_DIP_DECIBELS));

        return $quiet === [] ? [$time, false, true] : [(float) $quiet[0]['time'], true, false];
    }

    /**
     * The kept line's last word as the decode heard it: the copy of the closing cue's last word that ends
     * nearest the cue's end, within {@see EdgeTimings::ANCHOR_REACH}, so an Amen said again by the
     * congregation is not the preacher's (1273); else the word the pause was placed after.
     *
     * @param  array{start: float, end: float, text: string}  $closing
     * @param  list<array{start: float, end: float, word: string}>  $heard
     * @param  array{start: float, end: float, word: string}|null  $fallback
     * @return array{start: float, end: float, word: string}|null
     */
    private function keptWordOfLine(array $closing, array $heard, ?array $fallback): ?array
    {
        $closingTokens = TranscriptCueEvidence::tokens($closing['text']);
        $last = $closingTokens === [] ? null : end($closingTokens);
        $nearest = null;
        foreach ($heard as $word) {
            $tokens = TranscriptCueEvidence::tokens($word['word']);
            if ($last === null || $tokens === [] || end($tokens) !== $last || abs($word['end'] - $closing['end']) > EdgeTimings::ANCHOR_REACH) {
                continue;
            }
            if ($nearest === null || abs($word['end'] - $closing['end']) < abs($nearest['end'] - $closing['end'])) {
                $nearest = $word;
            }
        }

        return $nearest ?? $fallback;
    }
}
