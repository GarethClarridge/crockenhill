<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\DependentSongOpening;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputToPlan;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedWords;

/** A song's start moved past an opening line that depends on what was said before it. */
class DependentOpening
{
    public function __construct(
        private readonly DependentSongOpening $dependentSongOpening,
        private readonly DroppedWords $droppedWords,
    ) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputToPlan $output, array $spans, array &$audit): array
    {
        foreach ($spans as $index => &$span) {
            $cut = (float) $span['start_time'];
            $dependent = $this->dependentSongOpening->review($output->evidence, $output->cues, $cut, (float) $span['end_time'], (float) $output->spans[$index]['start_time']);
            if ($dependent['window'] === null) {
                continue;
            }
            $entry = EdgeDecision::placed($index, 'start', $cut, $cut, EdgeReason::SongStartDependent, ['dependent_opening' => $dependent])->toArray();
            if ($dependent['time'] > $cut) {
                $decision = $this->droppedWords->afterDroppedWordSounds(['time' => $dependent['time'],
                    'chosen_pause' => ['start' => $dependent['time'], 'end' => min((float) $span['end_time'], $dependent['word_after']['start'] ?? $dependent['window']['end'])],
                    'word_before' => $dependent['word_before'], 'word_after' => $dependent['word_after']], $output->levels);
                if ($decision['time'] < $span['end_time']) {
                    $span['start_time'] = $decision['time'];
                    $entry = [...$entry, ...$decision, 'seconds_added' => $decision['time'] - $cut, 'seconds_moved' => $decision['time'] - $cut];
                }
            }
            $audit[] = $entry;
        }

        return $spans;
    }

    /**
     * The earliest a song may start by any later rule: where its opening was moved past speech that belongs to the item
     * before it, or null where none was. Its entry follows the one an earlier rule left, so
     * {@see EdgeDecision::indexIn()} does not find it.
     *
     * @param  list<array<string, mixed>>  $audit
     */
    public static function earliestStart(array $audit, int $spanIndex): ?float
    {
        return array_find($audit, static fn (array $entry): bool => ($entry['span_index'] ?? null) === $spanIndex
            && EdgeReason::of($entry) === EdgeReason::SongStartDependent && $entry['seconds_moved'] > 0.0)['time'] ?? null;
    }
}
