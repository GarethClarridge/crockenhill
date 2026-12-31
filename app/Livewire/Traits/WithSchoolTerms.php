<?php

declare(strict_types=1);

namespace App\Livewire\Traits;

use App\Data\RotaDateRange;
use App\Data\SchoolTerm;
use App\Services\Rota\KentSchoolTerms;
use InvalidArgumentException;

/**
 * Lets the rota show a school term (#1599): this one, the next one, or one by name.
 */
trait WithSchoolTerms
{
    /** What is in the “Choose dates” form, as a {@see SchoolTerm} key. */
    public string $chosenTerm = '';

    abstract private function show(RotaDateRange $range): void;

    public function updatedChosenTerm(): void
    {
        $this->showTerm($this->chosenTerm);
    }

    public function thisTerm(): void
    {
        $this->showTerm($this->thisAndNextTerm()[0]->key ?? null);
    }

    public function nextTerm(): void
    {
        $this->showTerm($this->thisAndNextTerm()[1]->key ?? null);
    }

    /** A term that can't be shown leaves the dates as they are and says why. */
    private function showTerm(?string $key): void
    {
        try {
            $this->show($key === '' ? RotaDateRange::upcoming() : RotaDateRange::term($key ?? ''));
        } catch (InvalidArgumentException $exception) {
            $this->addError('chosenTerm', $exception->getMessage());
        }
    }

    /** @return array{SchoolTerm|null, SchoolTerm|null} Null when its dates are not known yet */
    private function thisAndNextTerm(): array
    {
        $terms = app(KentSchoolTerms::class);
        $current = $terms->current();
        $next = $current === null ? null : $terms->beside($current, 1);

        return [$current?->to === null ? null : $current, $next?->to === null ? null : $next];
    }

    /** @return array<string, mixed> For the partial with the controls */
    private function termControls(): array
    {
        [$current, $next] = $this->thisAndNextTerm();
        $missing = match (true) {
            $current === null => 'This term and next term',
            $next === null => 'Next term',
            default => null,
        };
        $coverage = app(KentSchoolTerms::class)->coverage();

        return [
            'hasThisTerm' => $current !== null,
            'hasNextTerm' => $next !== null,
            'missingTerm' => $missing === null ? null : "{$missing} can’t be shown until more of Kent’s school dates are added. ".($coverage === null
                ? 'There are none yet.'
                : "They run out in {$coverage[1]->format('F Y')}."),
            'termOptions' => array_map(static fn (SchoolTerm $term): array => [
                'id' => $term->key,
                'name' => $term->name.($term->to === null
                    ? ' (needs the next school year’s dates)'
                    : ': '.RotaDateRange::term($term->key)->inWords()),
                'disabled' => $term->to === null,
            ], app(KentSchoolTerms::class)->all()),
        ];
    }
}
