<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Services\HistoricMedia\ProductionSermonBinding;
use Illuminate\Support\Facades\DB;

/**
 * The importer refuses a few production sermons by number, and a test's sermons take whatever numbers come next.
 * Without this, a test fails whenever enough sermons were made before it for its own to get a refused number.
 */
trait NumbersSermonsPastHeldOnes
{
    protected function setUpNumbersSermonsPastHeldOnes(): void
    {
        $id = max(ProductionSermonBinding::HELD_IDS) + 1;
        DB::table('sermons')->insert(['id' => $id, 'date' => '2000-01-01', 'title' => 'Placeholder', 'slug' => 'placeholder-sermon']);
        DB::table('sermons')->delete($id);
    }
}
