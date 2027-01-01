<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/**
 * A run's decoded words with those whose times cannot be trusted ({@see self::unusableStretches()}) said as early, or as
 * late, as they could have been. An edge that comes out the same both ways does not rest on them (#1561).
 *
 * A word is said where there is sound, so it goes no earlier than the first sound of its stretch and no later than the
 * last. Where the levels show no sound at all, nothing says it was elsewhere and it stays where it is.
 */
final class UntrustedWordsMoved extends OutputEdgeWordTimings
{
    private ?float $transcriptPace = null;

    /** @var array<string, array{0: float, 1: float}|null> */
    private array $sounds = [];

    public function __construct(
        OutputEdgeDecodeWindow $decodeWindows,
        private readonly OutputEdgeWordTimings $recorded,
        private readonly ?SoundLevels $levels,
        private readonly bool $late,
    ) {
        parent::__construct($decodeWindows);
    }

    public function read(MediaProcessingLog $log, array $window): array
    {
        $payload = $this->recorded->read($log, $window);
        $stretches = $payload['unusable_stretches'] ?? null;

        if ($stretches === null) {
            return $payload;
        }

        $trustedPace = DecodedWords::secondsPerLetter(self::outside($payload['words'], $stretches), 0.0);

        foreach ($stretches as [$from, $to]) {
            $key = $from.' '.$to;
            if (! array_key_exists($key, $this->sounds)) {
                $this->sounds[$key] = $this->soundIn($from, $to);
            }
            $sound = $this->sounds[$key];
            if ($sound === null) {
                continue;
            }
            $pace = $trustedPace ?: $this->transcriptPace($log);
            foreach (['words', 'tokens', 'spoken_words'] as $list) {
                $payload[$list] = $this->moved($payload[$list], [$from, $to], $sound, $pace);
            }
        }

        return $payload;
    }

    /**
     * @param  list<array{start: float, end: float, word: string, aligned_end?: float}>  $words
     * @param  array{0: float, 1: float}  $stretch
     * @param  array{0: float, 1: float}  $sound
     * @return list<array{start: float, end: float, word: string, aligned_end?: float}>
     */
    private function moved(array $words, array $stretch, array $sound, float $pace): array
    {
        $said = array_filter(self::withoutSoundDescriptions($words), static fn (array $word): bool => self::within($word, $stretch));
        $letters = array_sum(array_map(static fn (array $word): int => DecodedWords::letters($word['word']), $said));
        if ($letters === 0) {
            return $words;
        }

        $pace = min($pace, ($sound[1] - $sound[0]) / $letters);
        $time = $this->late ? $sound[1] - $letters * $pace : $sound[0];
        foreach ($words as $index => $word) {
            if (! in_array($word, $said, true)) {
                continue;
            }
            $end = $time + DecodedWords::letters($word['word']) * $pace;
            $words[$index] = [...$word, 'start' => $time, 'end' => $end, ...(isset($word['aligned_end']) ? ['aligned_end' => $end] : [])];
            $time = $end;
        }
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $words;
    }

    /**
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<array{0: float, 1: float}>  $stretches
     * @return list<array{start: float, end: float, word: string}>
     */
    private static function outside(array $words, array $stretches): array
    {
        return array_values(array_filter($words, static fn (array $word): bool => ! array_any($stretches, static fn (array $stretch): bool => self::within($word, $stretch))));
    }

    /** @return array{0: float, 1: float}|null */
    private function soundIn(float $from, float $to): ?array
    {
        // Levels that do not cover the stretch cannot say it is silent.
        $samples = $this->levels?->between($from, $to) ?? [];
        if ($samples === []) {
            return [$from, $to];
        }

        $loud = array_column(array_filter($samples, fn (array $sample): bool => $sample['rms'] >= $this->levels->threshold), 'time');

        return $loud === [] ? null : [(float) min($loud), (float) max($loud)];
    }

    /** How long the transcript's lines take over each letter, where a decode has no word timed properly to say. */
    private function transcriptPace(MediaProcessingLog $log): float
    {
        return $this->transcriptPace ??= (function () use ($log): float {
            $cues = $this->cues($log);
            $letters = array_sum(array_map(static fn (array $cue): int => DecodedWords::letters($cue['text']), $cues));

            return $letters === 0 ? 0.0 : array_sum(array_map(static fn (array $cue): float => $cue['end'] - $cue['start'], $cues)) / $letters;
        })();
    }

    /**
     * @param  array{start: float, end: float, ...}  $word
     * @param  array{0: float, 1: float}  $stretch
     */
    private static function within(array $word, array $stretch): bool
    {
        return $word['start'] >= $stretch[0] - 0.001 && $word['end'] <= $stretch[1] + 0.001;
    }
}
