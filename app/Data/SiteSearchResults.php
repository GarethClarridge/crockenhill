<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\Sermon;
use Illuminate\Support\Collection;

/**
 * What a search of the whole site found, in the order it is shown.
 */
final readonly class SiteSearchResults
{
    /**
     * @param  bool  $searched  False when there was too little to search for.
     * @param  Collection<int, Sermon>  $sermons
     * @param  int  $sermonTotal  Every matching sermon, not only those listed here.
     * @param  list<array{name: string, url: string, snippet: string}>  $pages
     * @param  list<array{name: string, url: string}>  $preachers
     * @param  list<array{name: string, url: string}>  $series
     */
    public function __construct(
        public bool $searched,
        public Collection $sermons,
        public int $sermonTotal,
        public array $pages,
        public array $preachers,
        public array $series,
    ) {}

    public static function idle(): self
    {
        return new self(false, new Collection, 0, [], [], []);
    }

    public function isEmpty(): bool
    {
        return $this->shown() === 0;
    }

    public function shown(): int
    {
        return $this->sermons->count() + count($this->pages) + count($this->preachers) + count($this->series);
    }
}
