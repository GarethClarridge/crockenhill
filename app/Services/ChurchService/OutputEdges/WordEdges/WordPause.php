<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;

/** The pause between decoded words that an edge is cut in. */
class WordPause
{
    /**
     * Where the edge's words are placed: the cue's own anchor, else the pause nearest an edge
     * between two lines, else the largest pause. One placement for the plan and for the cut the
     * sentence check is asked about (Codex review, 2026-10-08: the two differed between lines).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function place(array $words, array $window, float $original, string $edge, ?string $closingLine = null, bool $untied = false): array
    {
        $decision = $this->cueBoundaryPause($words, $window, $original, $edge)
            ?? (isset($window['between']) ? $this->nearestPause($words, $window, $original, $edge) : $this->pause($words, $window, $original, $edge));

        if ($closingLine !== null && $edge === 'end') {
            $closing = $this->cueBoundaryPause($words, $window, $original, $edge, $closingLine);
            if ($closing !== null && $closing['time'] > $decision['time']) {
                $decision = $closing;
            }
        }

        if ($edge !== 'end' || isset($decision['candidate_anchors'])) {
            return $decision;
        }
        $decision = $this->atSentenceEnd($words, $window, $original, $decision);

        return $closingLine === null || ! $untied ? $decision : $this->beforeUnfinishedClosingSentence($words, $window, $original, $decision, $closingLine);
    }

    /**
     * An edge on a cue boundary already decided the cue is in the output, so the cut goes in the
     * pause just outside that cue's own words: before its first word at a start, after its last
     * word at an end. The largest-pause rule cannot see this side: the window margin beyond the
     * cue can be the largest gap, and cutting there drops the whole cue (949's last verse), while
     * a word timed before its cue starts (964's "During") is lost to a smaller gap inside the
     * sentence. The cue's edge is found by its opening or closing run of words near the boundary,
     * so a repeated "the" nearer the boundary cannot stand in for it; when no run matches, null
     * hands the edge back to the largest pause.
     *
     * A run heard more than once within reach is ambiguous (F03). Choosing an occurrence, or the
     * largest pause, can cut after the cue's own words; so the cut goes outside the outermost
     * occurrence, keeping every one, and `candidate_anchors` marks the edge unresolved for review.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}|null
     */
    private function cueBoundaryPause(array $words, array $window, float $original, string $edge, ?string $closingLine = null): ?array
    {
        $isStart = $edge === 'start';
        // A cue touching the edge from the other side shares the boundary: its words may belong
        // to this output too (949's "thank you Mark"), so only the largest pause can place it.
        // An end on a line that closes a sentence keeps that sentence and none of the next line:
        // the largest pause there sat mid-sentence (1286's "and | preach", canary 13 listening).
        // Before a bare hymn number, K16 can name an unpunctuated final phrase to keep whole.
        $closing = array_values(array_filter($window['cues'], fn (array $cue): bool => ! $isStart
            && abs($cue['end'] - $original) <= EdgeTimings::CUE_BOUNDARY_TOLERANCE
            && (DecodedWords::endsSentence($cue['text']) || ($closingLine !== null
                && DecodedWords::normalize($cue['text']) === DecodedWords::normalize($closingLine)
                && count(array_filter($window['cues'], static fn (array $next): bool => abs($next['start'] - $original) <= EdgeTimings::CUE_BOUNDARY_TOLERANCE
                    && preg_match('/^\d+$/', trim($next['text'])) === 1)) === 1))));
        if (count($window['cues']) !== 1 && count($closing) !== 1) {
            return null;
        }
        $shared = count($window['cues']) !== 1;
        $cue = $closing[0] ?? $window['cues'][0];
        if (abs(($isStart ? $cue['start'] : $cue['end']) - $original) > EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
            return null;
        }
        $cueTokens = explode(' ', DecodedWords::normalize($cue['text']));
        if ($cueTokens === ['']) {
            return null;
        }
        $run = $isStart ? array_slice($cueTokens, 0, EdgeTimings::ANCHOR_RUN) : array_slice($cueTokens, -EdgeTimings::ANCHOR_RUN);
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $tokens = [];
        foreach ($words as $index => $word) {
            foreach (explode(' ', DecodedWords::normalize($word['word'])) as $token) {
                if ($token !== '') {
                    $tokens[] = ['token' => $token, 'word' => $index];
                }
            }
        }
        $anchors = [];
        for ($at = 0; $at + count($run) <= count($tokens); $at++) {
            if (array_column(array_slice($tokens, $at, count($run)), 'token') !== $run) {
                continue;
            }
            $index = $tokens[$isStart ? $at : $at + count($run) - 1]['word'];
            if (abs(($isStart ? $words[$index]['start'] : $words[$index]['end']) - $original) <= EdgeTimings::ANCHOR_REACH) {
                $anchors[$index] = true;
            }
        }
        if ($anchors === []) {
            return null;
        }
        ksort($anchors);
        $candidates = [];
        foreach (array_keys($anchors) as $index) {
            $candidates[] = $words[$index];
        }
        // Words are in start order, so the first anchor opens earliest; the closing anchor is the
        // one that ends latest.
        $anchor = $candidates[0];
        foreach ($candidates as $candidate) {
            if (! $isStart && $candidate['end'] > $anchor['end']) {
                $anchor = $candidate;
            }
        }
        // The nearest gap no word is still sounding in: a word overlapping the anchor stays whole.
        $pauses = array_filter(DecodedWords::pauses($words, $window), static fn (array $pause): bool => $isStart
            ? $pause['end'] <= $anchor['start'] + 0.001 : $pause['start'] >= $anchor['end'] - 0.001);
        // A closing sentence heard twice is no better placed than before; the largest pause keeps
        // it (1105's "Amen. Amen.", ruled right).
        if (($pauses === [] && count($candidates) === 1) || ($shared && count($candidates) > 1)) {
            return null;
        }
        if ($pauses === []) {
            $decision = $this->pause($words, $window, $original, $edge);
        } else {
            $pause = $isStart ? $pauses[array_key_last($pauses)] : $pauses[array_key_first($pauses)];
            $decision = ['time' => max($pause['start'], min($original, $pause['end'])),
                'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
                'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
        }
        // The cut after the latest occurrence at an end, or before the earliest at a start, keeps
        // every one; a sentence heard twice on its own line is then placed, as 1105's is (941's
        // "Amen. Amen." beside its song, K16; 1300's opening "Politicians."). A phrase that is not
        // a whole sentence may be a neighbour's words, so it stays unresolved (F03).
        if (count($candidates) > 1 && ! DecodedWords::endsSentence($cue['text'])) {
            $decision['candidate_anchors'] = $candidates;
        }

        return $decision;
    }

    /**
     * For an edge between two lines, the pause it sits in, or the one nearest it: the window's
     * margins are not where either line stops.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function nearestPause(array $words, array $window, float $original, string $edge): array
    {
        $inside = array_values(array_filter(DecodedWords::pauses($words, $window), static fn (array $pause): bool => $pause['word_before'] !== null && $pause['word_after'] !== null));

        if ($inside === []) {
            return $this->pause($words, $window, $original, $edge);
        }

        usort($inside, static fn (array $a, array $b): int => abs(max($a['start'], min($original, $a['end'])) - $original) <=> abs(max($b['start'], min($original, $b['end'])) - $original));
        $pause = $inside[0];

        return ['time' => max($pause['start'], min($original, $pause['end'])),
            'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /** @param list<array{start: float, end: float, word: string}> $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function pause(array $words, array $window, float $original, string $edge): array
    {
        $pauses = DecodedWords::pauses($words, $window);
        if ($pauses === []) {
            throw new \RuntimeException('edge_word_timings_invalid: no pause adjacent to edge cues');
        }
        // A word smeared beyond the anchor's reach was not said where the decode puts it, so a
        // cut against it is not where the output starts or ends: the window margin before a 5.7 s
        // "Let's" moved 1273's song start 17 s into the song before (canary 13 listening).
        // Nor does a cut move inward past one, dropping what may be the output's own words: its
        // timing is unknown, not silence (1311 §4876's start jumped 29 s past a smeared "The" and
        // "End"; canary 14). With no pause left, the edge stays where detection put it.
        $smeared = array_values(array_filter($words, static fn (array $word): bool => $word['end'] - $word['start'] > EdgeTimings::ANCHOR_REACH));
        $placed = array_values(array_filter($pauses, static function (array $pause) use ($edge, $original, $smeared): bool {
            $time = max($pause['start'], min($original, $pause['end']));
            [$word, $against] = $edge === 'start' ? [$pause['word_after'], $pause['end']] : [$pause['word_before'], $pause['start']];

            if ($word !== null && abs($time - $against) <= 0.001 && $word['end'] - $word['start'] > EdgeTimings::ANCHOR_REACH) {
                return false;
            }

            $inward = $edge === 'start' ? $time > $original + 0.001 : $time < $original - 0.001;
            [$from, $to] = [min($time, $original), max($time, $original)];

            return ! $inward || ! array_any($smeared, static fn (array $word): bool => $word['start'] >= $from - 0.001 && $word['end'] <= $to + 0.001);
        }));

        if ($placed === []) {
            return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
        }

        // The margin before a window's first word is no place to end a line that closes a sentence: the whole line would go,
        // and 1195's reading lost "they returned to their country by another route." to it. Only where the decode heard the
        // line: 1311's and 1363's smeared one word over it and piled the rest up after its end, and place nothing.
        $closesHere = $edge === 'end' && array_any($window['cues'], fn (array $cue): bool => abs($cue['end'] - $original) <= EdgeTimings::CUE_BOUNDARY_TOLERANCE && DecodedWords::endsSentence($cue['text']))
            && array_any($words, static fn (array $word): bool => $word['start'] < $original - EdgeTimings::CUE_BOUNDARY_TOLERANCE && $word['end'] - $word['start'] <= EdgeTimings::ANCHOR_REACH);
        $afterAWord = $closesHere ? array_values(array_filter($placed, static fn (array $pause): bool => $pause['word_before'] !== null)) : [];
        $pauses = $afterAWord === [] ? $placed : $afterAWord;
        $distance = static fn (array $pause): float => abs(max($pause['start'], min($original, $pause['end'])) - $original);
        usort($pauses, static fn (array $a, array $b): int => ($b['length'] <=> $a['length']) ?: $distance($a) <=> $distance($b));
        // With no gap long enough to be observed, the largest is noise: the edge stays nearest
        // where it was (1273's contiguous words after its smeared opening).
        if ($pauses[0]['length'] < EdgeTimings::OBSERVED_GAP - 0.001) {
            usort($pauses, static fn (array $a, array $b): int => $distance($a) <=> $distance($b));
        }
        $pause = $pauses[0];

        return ['time' => max($pause['start'], min($original, $pause['end'])),
            'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * An untied K16 end whose line runs on past the sermon's sentence into the start of the next stops at
     * the sentence the line closed: "…faithful to the Lord Jesus. Well, we'll pray and then we'll"
     * (1191) and "…in his name amen now it may be that" (952), whose answers re-asked on 12-01 named
     * that line where the earlier answers ended at the sentence. A line that finishes a sentence is
     * left alone, as is the unpunctuated phrase K16 keeps before a bare hymn number (1216), and an
     * end with no sentence end heard before it in the decode. A tied answer's line runs on into the
     * introduction K16 keeps (1111, 1198), so its end is not stepped back.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function beforeUnfinishedClosingSentence(array $words, array $window, float $original, array $decision, string $closingLine): array
    {
        $before = $decision['word_before'];
        if ($before === null || DecodedWords::endsSentence($before['word']) || DecodedWords::endsSentence($closingLine)) {
            return $decision;
        }
        foreach ($window['cues'] as $next) {
            if (abs($next['start'] - $original) <= EdgeTimings::CUE_BOUNDARY_TOLERANCE && preg_match('/^\d+$/', trim($next['text'])) === 1) {
                return $decision;
            }
        }
        $sentenceEnds = array_values(array_filter(DecodedWords::pauses($words, $window), fn (array $pause): bool => $pause['word_before'] !== null
            && DecodedWords::endsSentence($pause['word_before']['word']) && $pause['start'] < $decision['time'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE));
        $pause = $sentenceEnds === [] ? null : $sentenceEnds[array_key_last($sentenceEnds)];

        return $pause === null ? $decision : ['time' => $pause['start'], 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * An end the pause rule moved into the middle of a sentence stops instead at the sentence end
     * it passed, the one nearest where detection put it. The largest pause moved full-pass endings
     * inward past a closing "did?" ("Adoniram Judson | did?") or "shall we?" ("as | God's people"),
     * ruled "sentence cut off" (operator listening, 2026-10-12). A cut before every word of the
     * window drops them on purpose ("Thank you."), and an end is never carried past where either
     * detection or the pause put it: a later sentence end may be the next speaker's.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function atSentenceEnd(array $words, array $window, float $original, array $decision): array
    {
        $before = $decision['word_before'];

        if ($before === null || DecodedWords::endsSentence($before['word'])) {
            return $decision;
        }

        [$from, $to] = [min($original, $decision['time']) - EdgeTimings::CUE_BOUNDARY_TOLERANCE, max($original, $decision['time']) + EdgeTimings::CUE_BOUNDARY_TOLERANCE];
        // The word detection's end falls inside is the output's to finish (1335's "did?" decoded past it).
        foreach ($words as $word) {
            if ($word['start'] < $original && $word['end'] > $original) {
                $to = max($to, $word['end'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE);
            }
        }
        $distance = static fn (array $pause): float => abs(max($pause['start'], min($original, $pause['end'])) - $original);
        $sentenceEnds = array_values(array_filter(DecodedWords::pauses($words, $window), fn (array $pause): bool => $pause['word_before'] !== null
            && DecodedWords::endsSentence($pause['word_before']['word']) && $pause['start'] >= $from && $pause['start'] <= $to));
        usort($sentenceEnds, static fn (array $a, array $b): int => $distance($a) <=> $distance($b));
        $pause = $sentenceEnds[0] ?? null;

        if ($pause === null) {
            return $decision;
        }

        // At the sentence's last word; the spoken-end tail then gives it room.
        return ['time' => $pause['start'], 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }
}
