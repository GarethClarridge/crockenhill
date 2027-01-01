<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\AddRotaSundays;
use App\Data\RotaDateRange;
use Illuminate\Console\Command;

/**
 * Keeps the Sunday rota filled in ahead, so that planning never waits for a new year to be added.
 * Runs every day, and only ever adds Sundays and services that are not there.
 */
class AddRotaSundaysCommand extends Command
{
    protected $signature = 'rota:add-sundays';

    protected $description = 'Add the Sundays missing from the rota, from last Sunday to the end of next year';

    public function handle(AddRotaSundays $add): int
    {
        $range = RotaDateRange::keptReady();
        $added = $add->execute($range);

        $this->info("Sundays added to the rota: {$added}. It now has every service from {$range->inWords()}.");

        return self::SUCCESS;
    }
}
