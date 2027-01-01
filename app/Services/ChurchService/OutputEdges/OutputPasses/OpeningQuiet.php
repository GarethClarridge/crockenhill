<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Actions\TrimSermonLeadingQuiet;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputToPlan;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\LeadingQuietAssessment;

/**
 * The quiet a spoken part opens on, taken out by the later of two starts:
 *
 *  - ahead of the first words of a second decode, where the first gave the opening an impossible time;
 *  - for a talk, a second ahead of the voice its levels show, by the rule a sermon's cut follows
 *    ({@see TrimSermonLeadingQuiet}). It is part of a talk's plan, not a step after it, because every check on a talk's
 *    media compares it with this plan.
 *
 * It runs last, on the start every other rule has settled, so neither has to foresee what a later rule will do. A start
 * the operator placed stays, and speech nobody could transcribe is never taken for quiet.
 */
class OpeningQuiet
{
    public function __construct(private readonly LeadingQuietAssessment $leadingQuiet, private readonly UnresolvedIntervals $unresolvedIntervals) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputToPlan $output, array $spans, array &$audit): array
    {
        $untranscribed = array_column($this->unresolvedIntervals->required($output->evidence, $output->spans, $audit), 'interval');

        foreach ($spans as $index => $span) {
            if (EdgeDecision::isTheOperators($audit, $index, 'start')) {
                continue;
            }

            $start = $span['start_time'];
            $quiet = $this->talksQuiet($output, $spans, $index, $start, $untranscribed);
            $retried = $this->retriedStart($output, $span, $index, $untranscribed);

            if ($retried !== null && $retried > ($quiet['new_start'] ?? -INF)) {
                $audit[] = EdgeDecision::placed($index, 'start', $start, $retried, EdgeReason::NoWordsWholeCue, EdgeDecision::NO_WORDS)->toArray();
                $start = $retried;
                $quiet = $this->talksQuiet($output, $spans, $index, $start, $untranscribed);
            }

            if ($quiet !== null) {
                $audit[] = EdgeDecision::placed($index, 'start', $start, $quiet['new_start'], EdgeReason::TalkLeadingQuiet,
                    [...EdgeDecision::NO_WORDS, 'leading_quiet' => $quiet])->toArray();
                $start = $quiet['new_start'];
            }

            $spans[$index]['start_time'] = $start;
        }

        return $spans;
    }

    /**
     * The start a second decode gives an opening the first timed impossibly, when it is later: ahead of its first word, or
     * of the first sound the classifier does not clear of speech.
     *
     * @param  array{start_time: float, end_time: float}  $span
     * @param  list<array{0: float, 1: float}>  $untranscribed
     */
    private function retriedStart(OutputToPlan $output, array $span, int $index, array $untranscribed): ?float
    {
        if (! isset($output->spans[$index]) || $output->meetsItsNeighbour($index, 'start')) {
            return null;
        }

        $evidence = $output->evidence;
        $detected = $output->spans[$index]['start_time'];
        $start = $span['start_time'];
        $window = $evidence->timingWindow($output->cues, $detected, spokenStart: true);

        if (($window['window_rule'] ?? null) !== OutputEdgeWordTimings::SPOKEN_RETRY || $start < $window['start'] || $start >= $window['end']) {
            return null;
        }

        $speech = $evidence->firstPossibleSpeech($start, min($span['end_time'], $window['end']));

        if ($speech === null) {
            return null;
        }

        $time = min($speech, $evidence->decode($window)['spoken_words'][0]['start'] ?? $speech) - EdgeTimings::FIRST_WORD_LEAD;

        foreach ($untranscribed as [$from, $to]) {
            $time = $to > $start ? min($time, max($start, $from)) : $time;
        }

        return $time > max($start, $detected) ? $time : null;
    }

    /**
     * The long quiet a talk opens on, or null where there is none to take out.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array{0: float, 1: float}>  $untranscribed
     * @return array{decision: string, original_start: float, new_start: float, lead_seconds: float|null, first_sound_seconds: float|null, speech_level_db: float|null, floor_db: float|null, noises?: non-empty-list<array{0: float, 1: float}>}|null
     */
    private function talksQuiet(OutputToPlan $output, array $spans, int $index, float $start, array $untranscribed): ?array
    {
        $levels = $index === 0 && $output->talkEnd ? $output->evidence->levels() : null;

        if ($levels === null) {
            return null;
        }

        // Parts widened into each other are cut as one, so its voice is judged over them all.
        $end = $spans[0]['end_time'];
        foreach (array_slice($spans, 1) as $span) {
            if ($span['start_time'] >= $end - 0.001) {
                break;
            }
            $end = max($end, $span['end_time']);
        }

        $quiet = $this->leadingQuiet->assess($levels->samples, $start, $end, $output->evidence->recordedCues(), $untranscribed, $output->evidence->timeline());

        return $quiet['new_start'] === null ? null : $quiet;
    }
}
