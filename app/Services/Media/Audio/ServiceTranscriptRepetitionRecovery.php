<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Data\ChurchServiceTranscript;
use App\Data\SuspectTranscriptBlock;
use Closure;

/**
 * Replace the looping stretches of a transcript with a fresh decode of the audio
 * underneath them, keeping everything the loop did not touch.
 *
 * Deliberately not {@see ServiceTranscriptRecovery}, though the two share a
 * shape. That one recovers a *pathology window*: a region where the decode
 * collapsed entirely, which it re-transcribes whole and adopts whole. This
 * recovers a {@see ServiceTranscriptRepetitionScreen} block — a short loop
 * sitting inside otherwise sound text, typically 24 seconds in a service of an
 * hour. The two rules differ in what they are allowed to overwrite, and merging
 * them would mean one of the two doing the wrong thing.
 *
 * **Bounded and overlapping.** The decode is asked for the block plus padding on
 * each side, because a decoder given 24 seconds of audio with no lead-in has no
 * context to work from and tends to produce exactly the kind of confident
 * invention this exists to remove. But only the part of the retry that falls
 * *inside the original block* is kept. The padding is context, not content: the
 * cues either side of the loop were never suspect, and replacing them would put
 * sound text at risk to fix a neighbour and make every repair harder to review.
 *
 * **A retry that loops again is not an answer.** The kept region is screened
 * once more, and anything still looping is dropped and banked unobservable
 * rather than written back. That is the same judgement
 * {@see ServiceTranscriptRecovery} learned from sermon 1148 — accept region by
 * region, never as one verdict — applied at the smaller scale.
 *
 * **A retry that could not be obtained changes nothing.** The looping cues stay
 * exactly where they are and the section keeps its hold. They are known bad, but
 * deleting them would trade text a later pass could still replace for a blind
 * window nothing can, and the hold already says not to trust them.
 */
class ServiceTranscriptRepetitionRecovery
{
    public function __construct(
        private readonly ServiceTranscriptRepetitionScreen $screen,
    ) {}

    /**
     * @param  Closure(float, float, SuspectTranscriptBlock): ?ChurchServiceTranscript  $decode
     *                                                                                           Given the padded window bounds and the block, returns a decode of
     *                                                                                           that window in window-relative time, or null when the attempt could
     *                                                                                           not be made at all.
     */
    public function recover(ChurchServiceTranscript $transcript, Closure $decode): TranscriptRepetitionRecoveryResult
    {
        $padding = (float) config('media-processing.service_structure.repetition_screen.recovery_padding_seconds', 30);

        $cues = $transcript->cues;
        $windows = $transcript->unobservableWindows;
        /** @var list<array{start: float, end: float, text: string}> $retried what the retries heard, kept apart from the transcript's own cues */
        $retried = [];
        /** @var list<array{start: float, end: float}> $emptiedBlocks */
        $emptiedBlocks = [];
        $blocks = $this->screen->screen($transcript);

        $recovered = 0;
        $unavailable = 0;
        $stillLooping = 0;
        $emptied = 0;
        $wordsBefore = 0;
        $wordsAfter = 0;
        $heard = [];

        foreach ($blocks as $block) {
            $wordsBefore += $block->words;

            $start = max(0.0, $block->start - $padding);
            $end = min($transcript->duration > 0.0 ? $transcript->duration : $block->end + $padding, $block->end + $padding);

            $retry = $decode($start, $end, $block);

            if (! $retry instanceof ChurchServiceTranscript) {
                $unavailable++;

                continue;
            }

            // We looked at the audio, so the looping cues are known bad either
            // way. Only the block's own span is cleared: the padding was context.
            // Only the transcript's own cues: what an overlapping retry already kept is
            // judged by this retry's own words below, never wiped by its silence.
            $cues = $this->withoutMidpointsIn($cues, $block->start, $block->end);

            $kept = [];
            $heard[] = ['block' => $block, 'cues' => array_map(
                static fn (array $cue): array => ['start' => $cue['start'] + $start, 'end' => $cue['end'] + $start, 'text' => $cue['text']],
                $retry->cues,
            )];

            foreach ($retry->cues as $cue) {
                $absoluteStart = $cue['start'] + $start;
                $absoluteEnd = $cue['end'] + $start;
                $midpoint = ($absoluteStart + $absoluteEnd) / 2;

                // By midpoint rather than by overlap, so a cue straddling the
                // block's edge lands on exactly one side and the join neither
                // duplicates nor drops it.
                if ($midpoint >= $block->start && $midpoint < $block->end) {
                    $kept[] = ['start' => $absoluteStart, 'end' => $absoluteEnd, 'text' => $cue['text']];
                }
            }

            $residue = $this->screen->screen(
                ChurchServiceTranscript::fromCues($kept, $transcript->duration, $transcript->source),
            );

            foreach ($residue as $looping) {
                $kept = $this->withoutMidpointsIn($kept, $looping->start, $looping->end);
                $windows[] = [
                    'start' => $looping->start,
                    'end' => $looping->end,
                    'reason' => 'repetition_retry_looped',
                ];
            }

            if ($residue !== []) {
                $stillLooping++;
            }

            if ($kept === []) {
                $emptiedBlocks[] = ['start' => $block->start, 'end' => $block->end];
                $emptied++;

                continue;
            }

            $recovered++;
            $wordsAfter += array_sum(array_map(
                static fn (array $cue): int => str_word_count($cue['text']),
                $kept,
            ));

            // The later of two overlapping blocks owns the shared span, as it always has, but only
            // when it heard something there.
            $retried = [...$this->withoutMidpointsIn($retried, $block->start, $block->end), ...$kept];
        }

        $cues = [...$cues, ...$retried];

        // An empty retry marks unobservable only the part of its block that no other retry heard words in
        // (a retry's looping words are not words heard: those stretches are already banked as looped).
        $heardWords = array_values(array_filter(
            array_merge(...array_column($heard, 'cues') ?: [[]]),
            static fn (array $cue): bool => ! array_any($windows, static fn (array $window): bool => $window['reason'] === 'repetition_retry_looped'
                && $window['start'] < $cue['end'] && $window['end'] > $cue['start']),
        ));

        foreach ($emptiedBlocks as $block) {
            foreach ($this->uncoveredSpans($block['start'], $block['end'], $heardWords) as $span) {
                $windows[] = ['start' => $span['start'], 'end' => $span['end'], 'reason' => 'repetition_retry_empty'];
            }
        }

        foreach ($this->unclaimedWordsInOverlaps($heard, $cues, $windows) as $cue) {
            $cues[] = $cue;
            $wordsAfter += str_word_count($cue['text']);
        }

        return new TranscriptRepetitionRecoveryResult(
            transcript: ChurchServiceTranscript::fromCues($cues, $transcript->duration, $transcript->source, $windows),
            blocks: count($blocks),
            recovered: $recovered,
            unavailable: $unavailable,
            stillLooping: $stillLooping,
            loopedWordsRemoved: $wordsBefore,
            wordsRecovered: $wordsAfter,
            emptied: $emptied,
        );
    }

    /**
     * Where decoded blocks overlap, a word one retry heard that no kept cue covers.
     *
     * Each retry keeps only the cues whose midpoint is in its own block, and the later of two
     * overlapping blocks owns the shared span. That alone lost the opening of John 3:16 on run 1323
     * (2026-11-23): its midpoint was in the first block, whose 140 s retry opened in singing and heard
     * nothing after the Amen, while the second retry heard it clearly. Merging the blocks into one
     * decode lost more (one window, no words for 30 s). So within a group of overlapping blocks,
     * every retry offers its words, and one is kept where no cue already holds that time and no
     * looping retry was banked there.
     *
     * @param  list<array{block: SuspectTranscriptBlock, cues: list<array{start: float, end: float, text: string}>}>  $heard
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, reason: string}>  $windows
     * @return list<array{start: float, end: float, text: string}>
     */
    private function unclaimedWordsInOverlaps(array $heard, array $cues, array $windows): array
    {
        usort($heard, static fn (array $left, array $right): int => $left['block']->start <=> $right['block']->start);
        $groups = [];

        foreach ($heard as $entry) {
            $last = array_key_last($groups);

            if ($last !== null && $entry['block']->start <= $groups[$last]['end']) {
                $groups[$last]['end'] = max($groups[$last]['end'], $entry['block']->end);
                $groups[$last]['retries'][] = $entry['cues'];

                continue;
            }

            $groups[] = ['start' => $entry['block']->start, 'end' => $entry['block']->end, 'retries' => [$entry['cues']]];
        }

        $added = [];

        foreach ($groups as $group) {
            if (count($group['retries']) < 2) {
                continue;
            }

            foreach (array_merge(...$group['retries']) as $cue) {
                $midpoint = ($cue['start'] + $cue['end']) / 2;
                $overlaps = static fn (array $other): bool => $other['start'] < $cue['end'] && $other['end'] > $cue['start'];

                if ($midpoint < $group['start'] || $midpoint >= $group['end']
                    || array_any($cues, $overlaps) || array_any($added, $overlaps) || array_any($windows, $overlaps)) {
                    continue;
                }

                $added[] = $cue;
            }
        }

        return $added;
    }

    /**
     * Cues whose midpoint lies outside the span: the same rule that decides which retry cues are
     * kept, so a cue straddling the edge stays on exactly one side. Removing every overlapping cue
     * dropped a sound cue that merely crossed the edge, and its words with it. Where two blocks
     * overlap, the later one owns the shared span ({@see self::unclaimedWordsInOverlaps()}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{start: float, end: float, text: string}>
     */
    private function withoutMidpointsIn(array $cues, float $start, float $end): array
    {
        return array_values(array_filter(
            $cues,
            static function (array $cue) use ($start, $end): bool {
                $midpoint = ($cue['start'] + $cue['end']) / 2;

                return $midpoint < $start || $midpoint >= $end;
            },
        ));
    }

    /**
     * The parts of [start, end) that none of the cues overlap.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{start: float, end: float}>
     */
    private function uncoveredSpans(float $start, float $end, array $cues): array
    {
        $overlapping = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] < $end && $cue['end'] > $start));
        usort($overlapping, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);

        $spans = [];
        $cursor = $start;

        foreach ($overlapping as $cue) {
            if ($cue['start'] > $cursor) {
                $spans[] = ['start' => $cursor, 'end' => $cue['start']];
            }

            $cursor = max($cursor, $cue['end']);
        }

        if ($cursor < $end) {
            $spans[] = ['start' => $cursor, 'end' => $end];
        }

        return $spans;
    }
}
