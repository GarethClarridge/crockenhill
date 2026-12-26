<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\WordEdges\SongOpeningSentence;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A spoken end carried on to the stop of the sentence it falls inside. */
class SentenceStop
{
    /** How near the cut a wide-decode word must end to say the sentence already stops there. */
    private const SENTENCE_STOP_AT_CUT = 0.6;

    /**
     * A spoken end that stops inside a sentence goes on to that sentence's stop. Whisper splits its
     * cues by time, not grammar, and a word pause at a cue boundary can fall mid-sentence: 1218's
     * reading ended "…may be in you and ‖ that your joy may be complete.", and 1111 §1928's talk
     * on "which is good ‖ not good.", 1005 §1237's on "Well, let's ‖ sing again." (Codex transcript
     * audit; each heard better finished, operator 12-04). The sentence check is asked only
     * between two spoken items, and {@see SongOpeningSentence::atWideStop()} only takes an end moved
     * inward, so an end left where detection put it, or moved out, had no guard.
     *
     * The end must sit between a word that closes no sentence and a lower-case word, and the wide
     * decode must hear no stop at the cut ("his word. ‖ let's" is two sentences with the decode's
     * case lost). The stop is the wide decode's, confirmed by the cues, or failing that the end of the
     * sentence's closing cue. With no stop, it stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function onTo(OutputEdgeEvidence $evidence, array $cues, array $words, float $original, array $decision): array
    {
        // A sentence still running where the sermon starts is the sermon's, which opens there: 1204's
        // reading ran 12 s on, through "So we turn to this second letter…" (operator, 12-05).
        if ($this->sermonStartsAt($evidence, $original)) {
            return $decision;
        }
        $continued = $this->sentenceStopAfter($evidence, $cues, $words, $original, $decision);
        if ($continued === $decision) {
            return $decision;
        }
        // Words heard over music past the cut are lyrics, not the speaker's sentence (982 §1060).
        $timeline = $evidence->timeline();

        if ($continued['time'] !== $decision['time'] && $timeline !== null && $timeline->musicShare((float) $decision['time'], (float) $continued['time']) >= 0.5) {
            return ($continued['continued_sentence']['source'] ?? null) === 'comma_continuation' ? $decision + ['comma_continuation' => 'music'] : $decision;
        }

        return $continued;
    }

    private function sermonStartsAt(OutputEdgeEvidence $evidence, float $time): bool
    {
        return $evidence->sections()->contains(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Sermon
            && (float) $section->start_time >= $time - 0.001 && (float) $section->start_time <= $time + 0.001);
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function sentenceStopAfter(OutputEdgeEvidence $evidence, array $cues, array $words, float $original, array $decision): array
    {
        $before = $decision['word_before'] ?? null;
        $after = $decision['word_after'] ?? null;
        $cut = (float) $decision['time'];

        if (isset($decision['candidate_anchors']) || $cut < $original - EdgeTimings::CUE_BOUNDARY_TOLERANCE
            || ! is_array($before) || DecodedWords::endsSentence((string) $before['word'])
            || ! is_array($after) || preg_match('/^\p{Ll}/u', trim((string) $after['word'])) !== 1) {
            return $decision;
        }
        // The cut must be inside a cue that also holds the word before it. A cut the cues put between
        // two lines is between sentences, whatever words the decoder smeared across it: 1247's "Amen. ‖
        // Well, let's turn to God's word", 1256's "…sing again. ‖ And we're going to" (operator, 12-04),
        // and 1283's "…over all the earth. ‖ Thank you.", whose smeared "Thank" began 0.85 s before
        // its cue (heard right where it stood, 12-04).
        $spoken = array_values(array_filter($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue)));
        $holding = null;
        foreach ($spoken as $index => $cue) {
            if ($cue['start'] < (float) $before['start'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $cut + EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
                $holding = $index;
                break;
            }
        }
        if ($holding === null) {
            if (config('media-processing.evidence_spoken_edges') && str_ends_with(trim((string) $before['word']), ',')) {
                return $this->acrossComma($evidence, $spoken, $decision);
            }

            return $decision;
        }
        // The sentence is the one the cues put the cut in: its stop is in the holding cue or, where that
        // cue ends without one, in the next ("…to Ecclesi ‖ astes chapter 3.", 1147). The cues bound the
        // search; there is no time limit (E28).
        $hasStop = static fn (array $cue): bool => preg_match('/[.!?]/u', $cue['text']) === 1;
        $closing = $hasStop($spoken[$holding]) ? $spoken[$holding] : (isset($spoken[$holding + 1]) && $hasStop($spoken[$holding + 1]) ? $spoken[$holding + 1] : null);
        if ($closing === null) {
            return $decision;
        }
        $bound = (float) $closing['end'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE;

        $window = $evidence->wideWindow($cues, $original);
        $wide = [];
        if ($window !== null && isset($window['window_rule'])) {
            try {
                $wide = $evidence->decode($window)['words'];
            } catch (OutputEdgeTimingsMissing) {
                $wide = [];
            }
        }

        $atCut = null;
        foreach ($wide as $word) {
            if ($word['end'] >= $cut - self::SENTENCE_STOP_AT_CUT && $word['end'] <= $cut + self::SENTENCE_STOP_AT_CUT
                && ($atCut === null || abs($word['end'] - $cut) < abs($atCut['end'] - $cut))) {
                $atCut = $word;
            }
        }
        if ($atCut !== null && DecodedWords::endsSentence($atCut['word'])) {
            return $decision;
        }

        // A wide-decode stop inside a cue that has no stop of its own before its end is the decoder's
        // punctuation, not the speaker's: 1147's "Ecclesiastes?" fell inside "astes chapter 3." (12-04).
        $confirmed = function (float $time) use ($spoken): bool {
            foreach ($spoken as $cue) {
                if ($cue['start'] < $time - EdgeTimings::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $time + EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
                    return preg_match('/[.!?]/u', (string) mb_substr(trim($cue['text']), 0, -1)) === 1;
                }
            }

            return true;
        };
        $ahead = array_filter($wide, static fn (array $word): bool => $word['end'] > $cut + EdgeTimings::CUE_BOUNDARY_TOLERANCE && $word['end'] <= $bound);
        foreach ($ahead as $index => $word) {
            if (DecodedWords::endsSentence($word['word']) && $confirmed((float) $word['end'])) {
                $next = $wide[$index + 1] ?? null;

                return ['time' => $word['end'], 'chosen_pause' => ['start' => $word['end'], 'end' => max($word['end'], $next['start'] ?? $bound)],
                    'word_before' => $word, 'word_after' => $next, 'continued_sentence' => ['from' => $cut, 'source' => 'wide']];
            }
        }
        if (array_any($ahead, fn (array $word): bool => preg_match('/[,;:]/u', $word['word']) === 1
            || (DecodedWords::endsSentence($word['word']) && $confirmed((float) $word['end'])))) {
            // The wide decode punctuates here and heard no stop: no cue overrules it.
            return $decision;
        }

        if (! DecodedWords::endsSentence($closing['text'])) {
            return $decision;
        }
        $inSentence = array_values(array_filter($words, static fn (array $word): bool => $word['start'] >= $cut && $word['start'] < $closing['end']));
        if ($inSentence === []) {
            return $decision;
        }
        $last = $inSentence[array_key_last($inSentence)];
        // The end must close the sentence. Where the timing decode's last word in it is not the stop, the
        // decode dropped the sentence's tail and the closing cue's end is the stop: 1147's decode ended on
        // "Ecclesiastes?", a stop the cues do not confirm, and never heard "chapter 3.", which the operator
        // ruled the reading keeps (12-05).
        if (! DecodedWords::endsSentence((string) $last['word']) || ! $confirmed((float) $last['end'])) {
            $tokens = preg_split('/\s+/u', trim($closing['text'])) ?: [];
            // A cue can close before its last decoded word does (1111's "good" ran 0.48 s past it).
            $last = ['start' => (float) $closing['start'], 'end' => max((float) $closing['end'], (float) $last['end']), 'word' => ' '.end($tokens)];
        }
        $next = array_values(array_filter($words, static fn (array $word): bool => $word['start'] >= $last['end']))[0] ?? null;

        return ['time' => $last['end'], 'chosen_pause' => ['start' => $last['end'], 'end' => max($last['end'], $next['start'] ?? $bound)],
            'word_before' => $last, 'word_after' => $next, 'continued_sentence' => ['from' => $cut, 'source' => 'cue']];
    }

    /**
     * A cue break after a comma is not a sentence boundary when another decode
     * hears the whole continuation and the sound falls away at its stop.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function acrossComma(OutputEdgeEvidence $evidence, array $cues, array $decision): array
    {
        $cut = (float) $decision['time'];
        $hold = static fn (string $reason): array => $decision + ['comma_continuation' => $reason];
        $index = array_find_key($cues, static fn (array $cue): bool => $cue['start'] > $cut);
        if ($index === null || $index === 0 || $cues[$index - 1]['end'] > $cut
            || ! str_ends_with(trim($cues[$index - 1]['text']), ',')) {
            return $hold('no_matching_comma');
        }

        $text = '';
        for ($i = $index; isset($cues[$i]); $i++) {
            $line = trim($cues[$i]['text']);
            if (! preg_match('/^\p{Ll}/u', $line) || preg_match('/[.!?]\s+\S/u', $line)) {
                return $hold('uncertain_sentence');
            }
            $text .= ' '.$line;
            if (DecodedWords::endsSentence($line)) {
                break;
            }
        }
        if (! isset($cues[$i + 1]) || ! str_starts_with(DecodedWords::normalize($text).' ', DecodedWords::normalize($decision['word_after']['word']).' ')) {
            return $hold('missing_or_conflicting_stop');
        }
        $stop = $cues[$i]['end'];
        $next = $cues[$i + 1]['start'];
        if ($evidence->sections()->contains(static fn (ServiceSection $section): bool => (float) $section->start_time >= $cut && (float) $section->start_time < $stop)) {
            return $hold('another_item');
        }
        $levels = $evidence->levels();
        if ($levels === null || ! $levels->quietBetween($stop, $next) || $levels->quietThroughout($cut, $stop)) {
            return $hold('unconfirmed_sound');
        }
        $last = null;
        foreach ($evidence->decodedWindows() as $window) {
            if ($window['start'] > $cut || $window['end'] < $stop) {
                continue;
            }
            $words = array_filter($window['words'], static fn (array $word): bool => $word['start'] >= $cut && $word['start'] < $stop);
            $heard = implode(' ', array_column($words, 'word'));
            if ($words === [] || DecodedWords::normalize($heard) !== DecodedWords::normalize($text)
                || preg_match('/[.!?]\s+\S/u', $heard)) {
                return $hold('conflicting_decode');
            }
            if (DecodedWords::endsSentence($heard)) {
                $candidate = $words[array_key_last($words)];
                if ($last === null || $candidate['end'] > $last['end']) {
                    $last = $candidate;
                }
            }
        }
        if ($last === null) {
            return $hold('no_confirming_decode');
        }
        $end = max($stop, $last['end']);
        if ($end >= $next || ! $levels->quietBetween($end, $next)) {
            return $hold('no_closing_pause');
        }

        return ['time' => $end, 'chosen_pause' => ['start' => $end, 'end' => $next],
            'word_before' => $last, 'word_after' => null, 'continued_sentence' => ['from' => $cut, 'source' => 'comma_continuation']];
    }

    /**
     * A spoken end still moved inward between two words of one sentence, after
     * {@see SongOpeningSentence::atWideStop()} found no stop to go on to, is left to the operator: 1626's
     * reading lost "the Lord" and 2796's kept "Well, it's good that" (7 of 885 spoken ends,
     * 11-27). A cut before every word of the window drops a whole line on purpose (1960's
     * "let's pray, shall we?", ruled right), so it needs a word before it.
     *
     * @param  array<string, mixed>  $decision  The end as placed, after its sound guards
     */
    public function stopsInsideASentence(array $decision, float $original): bool
    {
        $before = $decision['word_before']['word'] ?? null;
        $after = $decision['word_after']['word'] ?? null;

        return is_string($before) && is_string($after)
            && $decision['time'] < $original - EdgeTimings::CUE_BOUNDARY_TOLERANCE
            && ! DecodedWords::endsSentence($before) && preg_match('/^\p{Ll}/u', trim($after)) === 1;
    }
}
