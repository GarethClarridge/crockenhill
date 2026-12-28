<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\ChurchService\OutputEdges\SongEnds\SpokenOutroRemoval;

final class RecordedOutroRemoval extends SpokenOutroRemoval
{
    /** @var list<array{from: float, onset: float|null, reason: string}> */
    public array $assessments = [];

    protected function assessed(float $from, ?float $onset, string $reason): void
    {
        $this->assessments[] = compact('from', 'onset', 'reason');
    }
}
