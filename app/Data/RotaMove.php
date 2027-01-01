<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMoveChoice;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Models\RotaServicePlan;
use Illuminate\Support\Str;

/** Everything one confirmed save would do: the edit to a service, if there is one, and each series that moves with it. */
final readonly class RotaMove
{
    public string $signature;

    /**
     * @param  list<RotaSeriesMove>  $series  One each for the talk and the sermon at most. None when no series is affected
     * @param  array<string, mixed>  $edit  What was typed for the edited service, as the plan stores it
     */
    public function __construct(public RotaMoveServices $services, public array $series, private array $edit = [])
    {
        $edited = $services->edited;
        $this->signature = hash('sha256', json_encode([
            $edited?->id, $edited?->version, $edit, array_map(static fn (RotaSeriesMove $move): array => $move->shown(), $series),
        ], JSON_THROW_ON_ERROR));
    }

    public function editedPlan(): ?RotaServicePlan
    {
        return $this->services->edited;
    }

    /** Every series was left as it is, so there is only the edit to save. */
    public function movesNothing(): bool
    {
        return array_all($this->series, static fn (RotaSeriesMove $move): bool => $move->choice === RotaMoveChoice::Leave);
    }

    /** Whether there is anything to save, and nothing in its way. */
    public function canBeSaved(): bool
    {
        return array_all($this->series, static fn (RotaSeriesMove $move): bool => $move->problems === [])
            && ($this->services->edited !== null || array_any($this->series, static fn (RotaSeriesMove $move): bool => $move->items !== []));
    }

    public function description(): string
    {
        return Str::limit(implode('. ', array_filter(array_map(static fn (RotaSeriesMove $move): ?string => $move->description(), $this->series))), 490);
    }

    /** @throws RotaEntryChangedElsewhere */
    public function batch(): RotaBatch
    {
        if (! $this->canBeSaved()) {
            throw new RotaEntryChangedElsewhere;
        }

        $plans = $this->services->edited === null ? [] : [$this->services->edited->id => $this->edit];
        $items = [];

        foreach ($this->series as $move) {
            $items += $move->items;

            foreach ($move->plans as $id => $attributes) {
                $plans[$id] = [...$plans[$id] ?? [], ...$attributes];
            }
        }

        return new RotaBatch($this->signature, $plans, $items);
    }
}
