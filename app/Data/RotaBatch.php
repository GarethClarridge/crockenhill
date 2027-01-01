<?php

declare(strict_types=1);

namespace App\Data;

use App\Actions\ApplyRotaBatch;

/** Changes to several services and series items, to save together with {@see ApplyRotaBatch}. */
final readonly class RotaBatch
{
    /**
     * @param  string  $signature  Differs when anything the preview showed or relied on differs, service versions included
     * @param  array<int, array<string, mixed>>  $plans  New values by service plan ID
     * @param  array<int, array<string, mixed>>  $items  New values by series item ID
     */
    public function __construct(public string $signature, public array $plans, public array $items) {}
}
