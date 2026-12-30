<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SentenceStart;
use App\Services\ChurchService\OutputEdges\SongEnds\SongCutBefore;
use App\Services\ChurchService\OutputEdges\WordEdges\ClosingAmen;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;
use App\Services\ChurchService\OutputEdgeWordTimings;

/** A spoken start moved to the first word of a sentence (J2) or to its first heard word (J3). */
class SentenceStarts
{
    /** The decoder times a window's first word within this of the window's start, wherever in the window it was said. */
    private const WINDOW_FIRST_WORD = 0.2;

    /** The share of the stretch a start moves back over that may be music: none is wanted (J2). */
    private const SENTENCE_START_MUSIC = 0.2;

    public function __construct(
        private readonly ClosingAmen $closingAmen,
        private readonly SmearedStart $smearedStart,
        private readonly SongCutBefore $songCutBefore,
    ) {}

    /**
     * J2 (audio-only plan §14.5b, causes C2 and C3): a spoken start begins at the first word of a
     * sentence, found from the words. The start the word-pause rule placed can sit mid-sentence
     * (a cue that opens mid-sentence, a late section boundary), or in a transcript gap that nothing
     * placed. Each is judged against the lead-in decode
     * ({@see OutputEdgeWordTimings::leadInWindow()}) and moved back into the removed section's tail to
     * the sentence it opens in, never before the previous part's end and never over music. With no
     * sentence to move to, it asks. A lead-in nobody decoded changes nothing: the edge step decodes
     * it before the plan is read.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        $timeline = null;
        $timelineRead = false;

        foreach (array_keys($spans) as $index) {
            $original = (float) $sectionSpans[$index]['start_time'];
            $neighbour = $sectionSpans[$index - 1]['end_time'] ?? null;
            if ($neighbour !== null && abs($neighbour - $original) < 0.001) {
                continue;
            }
            $window = $evidence->leadInWindow($cues, $original);
            $time = (float) $spans[$index]['start_time'];
            try {
                $payload = $evidence->decode($window);
            } catch (OutputEdgeTimingsMissing) {
                continue;
            }
            if ($payload['unusable'] ?? false) {
                EdgeDecision::recordRejectedWindows($audit, $index, 'start', $original, $time, [$window]);

                continue;
            }
            $words = DecodedWords::withoutSmear($payload['words'], $payload['tokens'] ?? $payload['words']);
            $offWindowStart = $this->offWindowStart($evidence, $audit, $index, $words, $time, $original);
            if ($offWindowStart !== null && $offWindowStart['time'] < $spans[$index]['end_time']) {
                $audit[] = $offWindowStart;
                $time = $offWindowStart['time'];
                $spans[$index]['start_time'] = $time;
            }
            $floor = max($window['start'], (float) ($spans[$index - 1]['end_time'] ?? 0.0));
            // A start is not carried back into the sound of the song before it.
            $floor = max($floor, $this->songCutBefore->at($evidence, $cues, $original)['time'] ?? 0.0);
            $result = SentenceStart::sentenceStartFor($words, $time, $floor, SentenceStart::transcriptSentenceEndsAt($cues, $time), $cues, $evidence->levels());
            // Detection put the start between two sentences, and the pause rule pulled it back inside the first (1137's
            // "…as soon as | possible. Well, do have your Bibles open"): it goes back where detection put it. A sentence the
            // transcript gives a line of its own before then is the item's own (1259's "It's great going on holiday, isn't it?").
            if ($result['kind'] !== 'kept' && $time < $original - EdgeTimings::SENTENCE_START_SLACK && SentenceStart::transcriptSentenceGapAt($cues, $original)
                && ! ($result['kind'] === 'moved' && SentenceStart::opensItsOwnLineBefore($cues, $result['time'], $original))) {
                $between = SentenceStart::sentenceStartFor($words, $original, $floor, SentenceStart::transcriptSentenceEndsAt($cues, $original), $cues, $evidence->levels());
                $result = $between['kind'] === 'kept' ? SentenceStart::sentenceStartResult('moved', $original, $between['word_before'], $between['word_after'], 'detected_gap') : $result;
            }
            // A decode that heard no speech never carries a start back or asks about it (1164, 12-10).
            if ($result['kind'] !== 'kept' && ! DecodedWords::leadInHeardSpeech($payload['words'])) {
                continue;
            }
            // A decode without punctuation shows no sentence start; the transcript's punctuation then says whether the
            // start already sits between sentences (1268, 1229, 1060; 12-01).
            if ($result['kind'] !== 'kept' && ! array_any($words, static fn (array $word): bool => SentenceStart::closesSentence($word['word']))
                && SentenceStart::transcriptSentenceGapAt($cues, $time)) {
                // Kept where it is, but still waiting out the quiet after a closing Amen (F4, 18424 §335949).
                $before = array_find(array_reverse($words), static fn (array $word): bool => $word['end'] <= $time + EdgeTimings::SENTENCE_START_SLACK);
                $after = array_find($words, static fn (array $word): bool => $word['start'] >= $time - EdgeTimings::SENTENCE_START_SLACK);
                // The quiet is measured from the Amen, not from a start already inside it.
                $waited = $this->closingAmen->quietAfter($evidence, SentenceStart::sentenceStartResult('moved', min($time, $before['start'] ?? $time), $before, $after, 'transcript_gap'), $original);
                if ($waited['time'] <= $time + 0.001) {
                    continue;
                }
                $result = $waited;
            }
            // A start already past a prayer's bare "amen" still waits out the quiet after it, as one moved there does.
            if ($result['kind'] === 'kept' && $result['word_before'] !== null && ! SentenceStart::closesSentence($result['word_before']['word']) && SentenceStart::closesSentenceOrPrayer($result['word_before']['word'])) {
                $waited = $this->closingAmen->quietAfter($evidence, [...$result, 'time' => min($time, $result['word_before']['start'])], $original);
                $result = $waited['time'] > $time + 0.001 ? [...$waited, 'kind' => 'moved'] : $result;
            }
            if ($result['kind'] === 'kept') {
                $result = $this->smearedStart->whereTheSpeechBegins($evidence, $payload['words'], $result, $time, $floor);
            }
            if ($result['kind'] === 'kept') {
                // A drawn-out word before a stack is put on the stack itself, so it is counted with the rest.
                $first = $result['word_after'];
                $stacked = $first !== null && DecodedWords::stackedAfter($words, $first['start'] - (($first['smeared'] ?? false) ? EdgeTimings::SENTENCE_START_SLACK : 0.0));
                $result = $this->onFirstHeardWord($evidence, $result, $time, $stacked);
                if ($result['kind'] === 'kept') {
                    continue;
                }
            }
            if ($result['kind'] === 'moved') {
                if (! $timelineRead) {
                    [$timeline, $timelineRead] = [$evidence->timeline(), true];
                }
                if ($timeline !== null && $timeline->musicShare($result['time'], $time) >= self::SENTENCE_START_MUSIC) {
                    $result = ['kind' => 'unresolved', 'time' => $time, 'word_before' => $result['word_before'], 'word_after' => $result['word_after'], 'into_music' => true];
                }
            }
            if ($result['kind'] === 'moved') {
                $result = $this->closingAmen->quietAfter($evidence, $this->offTheWordBefore($evidence, $result), $original);
            }
            $moved = in_array($result['kind'], ['moved', 'first_word'], true);
            $placed = $moved ? $result['time'] : $time;
            if ($placed >= $spans[$index]['end_time']) {
                continue;
            }
            $reason = match ($result['kind']) {
                'first_word' => EdgeReason::SpokenStartFirstWord,
                'moved' => EdgeReason::SpokenStartSentence,
                default => EdgeReason::SpokenStartUnresolved,
            };
            $audit[] = EdgeDecision::placed($index, 'start', $original, $placed, $reason, [
                'placed_before' => $time, 'window' => $window, 'cue' => null, 'cues' => [],
                'chosen_pause' => $result['word_before'] === null ? null : ['start' => $result['word_before']['end'], 'end' => $result['word_after']['start'] ?? $placed],
                'word_before' => $result['word_before'], 'word_after' => $result['word_after'],
                'sentence_start' => $result['rule'] ?? null, 'into_music' => $result['into_music'] ?? false])->toArray();
            if ($moved) {
                $spans[$index]['start_time'] = $placed;
            }
        }

        return $spans;
    }

    /**
     * A start placed on the first word its window's decode heard, a second before the detected start. The decoder times
     * that word at the window's start wherever it was said, so the start opened on the end of a song (951, 1322), or on
     * "-men" (1346). Where sound is up there and the lead-in, which hears past it, has no word before the detected start,
     * the start goes to the quiet nearest the detected start. Over a quiet second nothing is heard and it stays.
     *
     * @param  list<array<string, mixed>>  $audit
     * @param  list<array{start: float, end: float, word: string}>  $words  The lead-in's words
     * @return array<string, mixed>|null
     */
    private function offWindowStart(OutputEdgeEvidence $evidence, array $audit, int $index, array $words, float $time, float $original): ?array
    {
        $entry = array_find(array_reverse($audit), static fn (array $entry): bool => $entry['edge'] === 'start' && $entry['span_index'] === $index);
        if ($entry === null || EdgeReason::of($entry) !== EdgeReason::WordPause || $entry['word_before'] !== null || $entry['word_after'] === null
            || abs((float) $entry['word_after']['start'] - $time) > 0.001 || $time >= $original - EdgeTimings::FIRST_WORD_QUIET_REACH
            || (float) $entry['word_after']['start'] - (float) $entry['window']['start'] > self::WINDOW_FIRST_WORD
            || array_any($words, static fn (array $word): bool => $word['start'] >= $time - EdgeTimings::SENTENCE_START_SLACK && $word['start'] < $original - EdgeTimings::FIRST_WORD_QUIET_REACH)) {
            return null;
        }
        $levels = $evidence->levels();
        if ($levels === null || $levels->quietThroughout($time, $original - EdgeTimings::FIRST_WORD_QUIET_REACH)) {
            return null;
        }
        $first = array_find($words, static fn (array $word): bool => $word['start'] >= $original - EdgeTimings::FIRST_WORD_QUIET_REACH);
        $until = min($original + EdgeTimings::FIRST_WORD_QUIET_REACH, max($original, $first['start'] ?? $original));
        $placed = $levels->quietestBetween($original - EdgeTimings::FIRST_WORD_QUIET_REACH, $until) ?? $original;

        return [...$entry, 'time' => $placed, 'seconds_added' => abs($placed - $original), 'seconds_moved' => $placed - $original,
            'reason' => EdgeReason::SpokenStartOffWindowStart->value, 'placed_before' => $time];
    }

    /**
     * A start moved to a sentence is never left inside the word before it while that word sounds: a word drawn out past
     * {@see EdgeTimings::LONGEST_SPOKEN_WORD} is judged by its start, and 1379's talk opened on the end of "Jesus." and 1336's
     * reading inside "Amen.". It waits for the word's first quiet, or else for the quietest
     * point between the two words.
     *
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    private function offTheWordBefore(OutputEdgeEvidence $evidence, array $result): array
    {
        [$before, $after] = [$result['word_before'], $result['word_after']];
        if ($before === null || $after === null || $result['time'] <= $before['start'] || $result['time'] >= $before['end']) {
            return $result;
        }
        $levels = $evidence->levels();
        // The start can fall between two of the word's syllables (1379's "Jesus.", 1336's "Amen."), so sound anywhere before its end counts.
        $sounding = $levels === null ? null : array_find($levels->between($result['time'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE, $before['end']),
            static fn (array $sample): bool => $sample['rms'] >= $levels->threshold);
        if ($levels === null || $sounding === null) {
            return $result;
        }
        // A drawn-out next word was said at its end, so the pause runs on into it as far as the sound it was said in.
        $until = $after['end'] - $after['start'] > EdgeTimings::LONGEST_SPOKEN_WORD ? ($levels->soundBegan($after['start'], $after['end']) ?? $after['end']) : $after['start'];
        $quiet = $levels->firstQuiet($sounding['time'], min($until, $before['end'] + EdgeTimings::DROPPED_WORD_REACH), EdgeTimings::DROPPED_WORD_QUIET);
        if ($quiet !== null) {
            return [...$result, 'time' => max($result['time'], $quiet['start'])];
        }
        // Between the words, short of the next one's onset; with none between them, anywhere in the word still sounding.
        $latest = $until - EdgeTimings::CUE_BOUNDARY_TOLERANCE;
        $between = $levels->quietestBetween($before['end'] < $latest ? $before['end'] : $result['time'], $latest);

        return [...$result, 'time' => $between ?? min($before['end'], $after['start'])];
    }

    /**
     * J3 moves a spoken start towards the first word when the levels show a quiet lead-in.
     * A smeared decode can time several opening words over silence (960), so a strong frame in
     * a speech window limits how far the start moves. The classifier distinguishes speech
     * from a song's outro or background noise (948 and 1091). A decode that stacked its words has no
     * times to go by, only the sound: four sermons opened on up to 19 s of an empty room (18431).
     *
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved'|'first_word', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    private function onFirstHeardWord(OutputEdgeEvidence $evidence, array $result, float $time, bool $stacked): array
    {
        $after = $result['word_after'];
        if ($after === null || $after['start'] - $time <= EdgeTimings::FIRST_WORD_LEAD) {
            return $result;
        }
        $levels = $evidence->levels();
        if ($levels === null) {
            return $result;
        }
        $placed = $after['start'] - EdgeTimings::FIRST_WORD_LEAD;
        $rule = 'quiet_lead_in';
        if (($after['smeared'] ?? false) === true) {
            $bounded = $this->smearedStart->boundBySound($evidence, $levels, $time, $after['end']);
            if ($stacked && $bounded >= $after['end']) {
                return $result;
            }
            [$placed, $rule] = $bounded < $after['end'] ? [$bounded, 'smeared_word_sound']
                : [$this->smearedStart->beforeTheWord($evidence, $levels, $time, $after['end']) ?? $placed, 'smeared_word'];
        } elseif ($stacked || ! $levels->quietThroughout($time, $placed)) {
            return $result;
        }

        return $placed <= $time ? $result : [...$result, 'kind' => 'first_word', 'time' => $placed, 'rule' => $rule];
    }
}
