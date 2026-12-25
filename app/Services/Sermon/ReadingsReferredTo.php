<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Services\ChurchService\TranscriptCueEvidence;
use App\Services\Scripture\ScriptureReferenceResolver;

/**
 * Which of several readings before a sermon the sermon uses: the passage it preaches, and any other it refers to
 * (operator, 25 December: "If they are they can be included. If they are not they shouldn't be").
 */
class ReadingsReferredTo
{
    /**
     * Words the sermon says in the reading's own order that show it quoting the reading. Of 152 readings before
     * sermons on another passage, 136 shared five words in a row or fewer with the sermon ("on the first day of" is
     * chance); those a sermon went back to shared ten to ninety.
     */
    private const int QUOTED_WORDS = 6;

    public function __construct(private readonly ScriptureReferenceResolver $scriptureReferences) {}

    /**
     * The readings the sermon uses, by key. All of them where the preached passage is not known or none of them
     * reads it, since nothing then says which reading is the sermon's own.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{reference: string|null, start: float, end: float}>  $readings
     * @param  array{start: float, end: float}  $sermon
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<TKey>
     */
    public function among(array $readings, ?string $preached, array $sermon, array $cues): array
    {
        $related = array_filter($readings, fn (array $reading): bool => in_array($this->scriptureReferences->readingRelation($preached, $reading['reference']), ['match', 'partial'], true));

        if (count($readings) < 2 || $related === [] || $cues === []) {
            return array_keys($readings);
        }
        $said = $this->textOf($cues, $sermon);

        return array_keys(array_filter($readings, fn (array $reading, int|string $key): bool => isset($related[$key]) || $reading['reference'] === null
            || $this->scriptureReferences->namesPassage($said, $reading['reference'])
            || $this->quotes($said, $this->textOf($cues, $reading)), ARRAY_FILTER_USE_BOTH));
    }

    private function quotes(string $sermon, string $reading): bool
    {
        $said = $this->runs($sermon);

        return array_any(array_keys($this->runs($reading)), static fn (string $run): bool => isset($said[$run]));
    }

    /** @return array<string, true> Every {@see self::QUOTED_WORDS} words in a row */
    private function runs(string $text): array
    {
        $words = TranscriptCueEvidence::tokens($text);
        $runs = [];

        for ($first = 0; $first + self::QUOTED_WORDS <= count($words); $first++) {
            $runs[implode(' ', array_slice($words, $first, self::QUOTED_WORDS))] = true;
        }

        return $runs;
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, ...}  $span
     */
    private function textOf(array $cues, array $span): string
    {
        return implode(' ', array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $span['start'] - 0.5 && $cue['start'] < $span['end']), 'text'));
    }
}
