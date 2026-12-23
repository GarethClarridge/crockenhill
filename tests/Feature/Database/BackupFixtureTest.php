<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * scripts/check-image-backup.sh restores a backup of these rows before every release. A schema change
 * that they no longer fit must fail here, before it is merged, and not in the release.
 */
class BackupFixtureTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_invented_rows_fit_the_schema_and_cover_every_generated_column(): void
    {
        $sql = (string) file_get_contents(base_path('tests/Fixtures/Backup/synthetic-rows.sql'));

        // One statement at a time: an error in a later statement of a batch would go unreported.
        foreach (array_filter(array_map(trim(...), explode(";\n", $sql))) as $statement) {
            DB::unprepared($statement);
        }

        $tables = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())
            ->where('extra', 'like', '% GENERATED%')
            ->distinct()
            ->selectRaw('table_name as name')
            ->pluck('name');

        $this->assertContains('church_service_items', $tables->all());

        foreach ($tables as $table) {
            $this->assertTrue(DB::table($table)->exists(), "Add a row for {$table}, which has a generated column.");
        }
    }
}
