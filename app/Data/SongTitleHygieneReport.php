<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\SongTitleDefect;
use App\Enums\SongTitleHygieneVerdict;

final readonly class SongTitleHygieneReport
{
    /**
     * @param  list<SongTitleDefect>  $defects  Every family that fired, in enum declaration order.
     * @param  string  $normalised  The title with recoverable decoration removed. Equal to
     *                              `$original` when nothing was strippable. Re-probing the resolver
     *                              with this is what turns the `Decorated` population from a
     *                              taxonomy into a sized recovery figure.
     */
    public function __construct(
        public SongTitleHygieneVerdict $verdict,
        public array $defects,
        public string $original,
        public string $normalised,
    ) {}

    public function has(SongTitleDefect $defect): bool
    {
        return in_array($defect, $this->defects, true);
    }

    /**
     * Whether normalisation changed anything, and so whether a recovery re-probe is worth running.
     *
     * Deliberately not gated on the verdict: a mis-decoded title is `Defective` because its owner
     * is the email decoder rather than the resolver, but the repair is still reversible and its
     * recovery still counts.
     */
    public function isNormalised(): bool
    {
        return $this->normalised !== $this->original;
    }

    /**
     * @return list<string>
     */
    public function defectValues(): array
    {
        return array_map(static fn (SongTitleDefect $defect): string => $defect->value, $this->defects);
    }
}
