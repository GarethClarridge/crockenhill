<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ChurchServiceItemSource;
use App\Models\ChurchService;
use App\Models\Sermon;
use App\Presenters\PlannedServicePresenter;
use Illuminate\Support\Collection;

/**
 * What the site holds for a service on the rota: its order and its recording, each on its own, as
 * one says nothing about the other.
 *
 * @phpstan-import-type PlannedRow from PlannedServicePresenter
 */
final readonly class RotaServiceRecord
{
    /**
     * @param  ChurchService|null  $service  Null when nothing has made a record of the service yet
     * @param  list<ChurchServiceItemSource>  $orderSources  Where its order came from. A recording is never one of these
     * @param  bool  $orderToCheck  An order has arrived, but nobody has checked it into the service
     * @param  int  $uploads  Recordings uploaded for the service, whatever became of them
     * @param  Collection<int, Sermon>  $sermons  Those with something to play
     * @param  list<PlannedRow>  $recorded  What is recorded about each part of the plan
     */
    public function __construct(
        public ?ChurchService $service,
        public array $orderSources,
        public bool $orderToCheck,
        public int $uploads,
        public Collection $sermons,
        public array $recorded,
    ) {}

    public function hasOrder(): bool
    {
        return $this->orderSources !== [];
    }

    public function orderSourceLabel(): string
    {
        return implode(' + ', array_map(static fn (ChurchServiceItemSource $source): string => $source->label(), $this->orderSources));
    }

    public function hasRecording(): bool
    {
        return $this->uploads > 0 || $this->sermons->isNotEmpty();
    }
}
