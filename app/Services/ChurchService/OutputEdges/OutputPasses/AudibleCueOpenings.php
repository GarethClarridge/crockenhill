<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\SongCutBefore;
use App\Services\ChurchService\OutputEdges\WordEdges\OpeningSentenceTail;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;

/** A spoken start moved back over an opening the word times had dropped but the sound still holds. */
class AudibleCueOpenings
{
    public function __construct(
        private readonly OpeningSentenceTail $openingSentenceTail,
        private readonly OutOfDeadFeed $outOfDeadFeed,
        private readonly SmearedStart $smearedStart,
        private readonly SongCutBefore $songCutBefore,
    ) {}

    /**
     * Recover a whole cue next to the detected start, a reference spoken after dead feed, or the
     * opening clause of an invitation whose comma the lead-in decode turned into a sentence stop.
     * These need the cue, the timing decode and sound to agree on what was dropped.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $spans, array &$audit): array
    {
        $lastStart = [];
        foreach ($audit as $entry) {
            if ($entry['edge'] === 'start') {
                $lastStart[$entry['span_index']] = $entry;
            }
        }
        foreach ($audit as $key => $entry) {
            if ($entry['edge'] !== 'start' || EdgeReason::of($entry) !== EdgeReason::WordPause || ! in_array(count($entry['cues']), [1, 2], true)) {
                continue;
            }
            $index = (int) $entry['span_index'];
            $span = $spans[$index];
            $cue = $entry['cues'][0];
            $original = (float) $entry['original_time'];
            // A start that waited for a dropped word to stop sounding skipped no more of the cue by waiting (1005's "Please be seated.").
            $cut = min((float) $span['start_time'], (float) ($entry['waited_from'] ?? INF));
            if ($cue['start'] > $original || $cue['end'] < $original || $cut <= $cue['start'] + EdgeTimings::FIRST_WORD_LEAD) {
                continue;
            }
            if ($original > 0.0 && $cut < $cue['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE
                && ($lastStart[$index]['sentence_start'] ?? null) !== 'sentence_stop') {
                continue;
            }
            $split = count($entry['cues']) === 2;
            if ($split && ($cut <= $original || $lastStart[$index] !== $entry)) {
                continue;
            }
            $window = $evidence->timingWindow($cues, $original);
            if ($window === null) {
                continue;
            }
            $floor = max((float) $cue['start'], (float) ($spans[$index - 1]['end_time'] ?? 0.0), $this->songCutBefore->at($evidence, $cues, $original)['time'] ?? 0.0);
            $words = $evidence->decode($window)['spoken_words'];
            $reading = $original - $cue['start'] > EdgeTimings::FIRST_WORD_LEAD
                && $cut >= $cue['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE
                && preg_match('/\b(?:reading|read|scripture|passage)\b/i', $cue['text']) === 1
                && ! preg_match('/[.!?]\s+\S/', $cue['text'])
                && $evidence->sections()->contains(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading
                    && (float) $section->start_time === $original);
            $start = $split
                ? $this->splitOpening($evidence, $cue, $entry['cues'][1], $words, $original, $floor, $cut)
                : $this->audibleCueOpening($evidence, $cue, $words, $original, $cut, $floor, $lastStart[$index], $reading);
            $held = $start === null || $start >= $cut - EdgeTimings::CUE_BOUNDARY_TOLERANCE;
            if ($reading && ! $split) {
                $audit[$key]['reading_opening'] = $held ? 'unconfirmed_words_or_sound' : 'restored';
            }
            if ($held) {
                continue;
            }
            $spans[$index] = [...$span, 'start_time' => $start];
            $audit[] = [...$entry, 'placed_before' => $cut, 'time' => $start, 'seconds_added' => abs($start - $original),
                'seconds_moved' => $start - $original, 'reason' => EdgeReason::SpokenStartAudibleCue->value];
        }

        return $spans;
    }

    /**
     * A full sentence can span both sides of the section boundary (1314). Only recover it
     * when the decode agrees across the join and a gap in its stretched opening lies in quiet.
     *
     * @param  array{start: float, end: float, text: string}  $first
     * @param  array{start: float, end: float, text: string}  $second
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    private function splitOpening(OutputEdgeEvidence $evidence, array $first, array $second, array $words, float $original, float $floor, float $cut): ?float
    {
        if ($cut <= $original || $second['start'] !== $original || $first['end'] !== $original
            || DecodedWords::endsSentence($first['text'])
            || DecodedWords::normalize(implode(' ', array_column($words, 'word'))) !== DecodedWords::normalize($first['text'].' '.$second['text'])) {
            return null;
        }

        foreach ($words as $i => $word) {
            if ($word['end'] - $word['start'] <= EdgeTimings::LONGEST_SPOKEN_WORD || $word['end'] > $original) {
                break;
            }
            $previous = $words[$i - 1] ?? null;
            if ($previous === null || $previous['end'] < $floor || $word['start'] - $previous['end'] < EdgeTimings::OBSERVED_PAUSE) {
                continue;
            }
            $levels = $evidence->levels();
            if ($levels !== null
                && $levels->quietThroughout($previous['end'], $word['start'])
                && $levels->heardRuns($levels->between($word['start'], $word['end'])) !== []) {
                return $word['start'];
            }
        }

        return null;
    }

    /**
     * @param  array{start: float, end: float, text: string}  $cue
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array<string, mixed>  $lastStart
     */
    private function audibleCueOpening(OutputEdgeEvidence $evidence, array $cue, array $words, float $original, float $cut, float $floor, array $lastStart, bool $reading): ?float
    {
        $text = DecodedWords::normalize($cue['text']);
        $tokens = explode(' ', $text);
        if ($floor === 0.0 && $original === 0.0 && preg_match(EdgeTimings::BARE_REFERENCE, $text) === 1
            && $this->openingSentenceTail->sayingOf($words, array_slice($tokens, 0, 2), 1, last: false) !== null) {
            $levels = $evidence->levels();

            return $levels === null ? null : $this->outOfDeadFeed->firstSoundAfterDeadFeed($levels, $floor, $cut);
        }
        if ($this->opensTheRecordingMidSpeech($evidence, $cue, $original)) {
            return null;
        }
        $wholeCue = count($tokens) >= EdgeTimings::ANCHOR_RUN && $cut >= $cue['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE
            && ($reading || $original - $cue['start'] <= EdgeTimings::FIRST_WORD_LEAD);
        $before = trim((string) ($lastStart['word_before']['word'] ?? ''));
        $after = DecodedWords::normalize((string) ($lastStart['word_after']['word'] ?? ''));
        $falseStop = ($lastStart['sentence_start'] ?? null) === 'sentence_stop' && DecodedWords::endsSentence($before)
            && $after !== '' && preg_match(EdgeTimings::OPENING_INVITATION, $cue['text']) === 1
            && preg_match('/\b'.preg_quote(DecodedWords::normalize($before), '/').',\s+'.preg_quote($after, '/').'\b/iu', $cue['text']) === 1;
        if (! $wholeCue && ! $falseStop) {
            return null;
        }
        $opening = $this->openingSentenceTail->sayingOf($words, $wholeCue ? $tokens : array_slice($tokens, 0, EdgeTimings::ANCHOR_RUN), 1, last: false);
        if ($opening === null || abs($opening['start'] - $cue['start']) > EdgeTimings::ANCHOR_REACH || $floor >= $cut) {
            return null;
        }
        $ceiling = min($cut, $cue['end']);
        $levels = $evidence->levels();
        if ($floor >= $ceiling || $levels === null || $levels->between($floor, $ceiling) === []) {
            return null;
        }

        $start = $this->smearedStart->boundBySound($evidence, $levels, $floor, $ceiling);

        return $start < $ceiling ? $start : null;
    }

    /**
     * A recording that opens on sound opens part-way through whatever was being said, so its first
     * cue is a fragment ("to Hosea and chapter 3.", "on page 567."), not an opening a cut skipped:
     * six readings were heard better at their first whole sentence (operator, 2026-12-04). Silence
     * shorter than dead feed before it does not change that (1094 opens on 0.96 s of it). One that
     * opens on dead feed is left to the reference rule above (1206, ruled at 3.22 s).
     *
     * @param  array{start: float, end: float, text: string}  $cue
     */
    private function opensTheRecordingMidSpeech(OutputEdgeEvidence $evidence, array $cue, float $original): bool
    {
        if ($original > 0.0 || $cue['start'] > 0.0) {
            return false;
        }
        $levels = $evidence->levels();
        if ($levels === null) {
            return false;
        }
        $heard = $levels->heardRuns($levels->between(0.0, (float) $cue['end']));

        return $heard !== [] && $heard[0]['start'] < EdgeTimings::DEAD_FEED_SECONDS;
    }
}
