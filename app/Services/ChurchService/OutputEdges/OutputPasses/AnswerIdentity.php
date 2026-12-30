<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\Media\Audio\AudioTimeline;

/** What an operator's answer to a refused edge is bound to. */
class AnswerIdentity
{
    /**
     * Each refused edge's output and evidence identity ({@see CueSafeExtractionPlan::edgeAnswerKey()}). The output
     * is the spans it is planned from and how: a song's clip, a sermon's composed parts. The
     * evidence is everything an edge rule reads near the edge: the transcript's lines, the words
     * decoded at the edge and at the speech after a song, the classifier's windows and the sound
     * levels, within a song end's reach either side.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array<string, mixed>>  $audit
     * @return list<array<string, mixed>>
     */
    public function apply(OutputEdgeEvidence $evidence, array $sectionSpans, bool $songEnds, bool $sermonEnd, array $cues, ?SoundLevels $levels, ?AudioTimeline $timeline, array $audit): array
    {
        $refused = static fn (array $entry): bool => EdgeReason::of($entry)?->isUnresolved() === true;

        if (! array_any($audit, $refused)) {
            return $audit;
        }

        $output = self::fingerprint(['spans' => array_map(static fn (array $span): array => [round($span['start_time'], 3), round($span['end_time'], 3)], $sectionSpans),
            'song_ends' => $songEnds, 'sermon_end' => $sermonEnd]);
        $levels ??= $evidence->levels();
        $timeline ??= $evidence->timeline();

        foreach ($audit as &$entry) {
            if (! $refused($entry)) {
                continue;
            }

            $times = [(float) $entry['original_time'], (float) $entry['time'], ...array_map(floatval(...), array_filter([$entry['moved_beside_song_from'] ?? null, $entry['onset_bound'] ?? null], is_numeric(...)))];
            [$from, $to] = [min($times) - EdgeTimings::SONG_END_REACH, max($times) + EdgeTimings::SONG_END_REACH];
            $words = [];

            foreach (array_filter([$entry['window'] ?? null, isset($entry['speech_cue']['start']) ? $evidence->timingWindow($cues, (float) $entry['speech_cue']['start']) : null]) as $window) {
                try {
                    $words[] = array_map(static fn (array $word): array => [round($word['start'], 3), round($word['end'], 3), $word['word']], $evidence->decode($window)['words']);
                } catch (OutputEdgeTimingsMissing) {
                    $words[] = null;
                }
            }

            $entry['output'] = $output;
            $entry['evidence'] = self::fingerprint([
                'cues' => array_values(array_map(static fn (array $cue): array => [round($cue['start'], 3), round($cue['end'], 3), $cue['text']],
                    array_filter($cues, static fn (array $cue): bool => $cue['end'] > $from && $cue['start'] < $to))),
                'words' => $words,
                ...(isset($entry['rejected_windows']) ? ['rejected_windows' => $entry['rejected_windows']] : []),
                ...(isset($entry['could_be_between']) ? ['could_be_between' => $entry['could_be_between']] : []),
                'timeline' => $timeline === null ? null : array_values(array_map(static fn (array $window): array => [round($window['start'], 3), round($window['music'], 3), round($window['speech'], 3)],
                    array_filter($timeline->windows, static fn (array $window): bool => $window['end'] > $from && $window['start'] < $to))),
                'levels' => $levels === null ? null : [round($levels->threshold, 2), ...array_values(array_map(static fn (array $sample): array => [round($sample['time'], 2), round($sample['rms'], 2)],
                    array_filter($levels->samples, static fn (array $sample): bool => $sample['time'] >= $from && $sample['time'] <= $to)))],
            ]);
        }
        unset($entry);

        return $audit;
    }

    /** @param array<string, mixed> $value */
    private static function fingerprint(array $value): string
    {
        return substr(hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)), 0, 16);
    }
}
