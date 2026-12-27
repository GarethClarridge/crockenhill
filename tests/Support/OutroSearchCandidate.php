<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\ChurchService\OutputEdges\SongEnds\SpokenOutroSearch;

final class OutroSearchCandidate extends SpokenOutroSearch
{
    /** @var list<array{estimate: float, onset: float|null, reason: string}> */
    public array $assessments = [];

    protected function assessed(float $estimate, ?float $onset, string $reason): void
    {
        $this->assessments[] = compact('estimate', 'onset', 'reason');
    }
}
