<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Runs the real migration on series planned before #1604. MySQL commits each structure change at once,
 * so RefreshDatabase cannot undo these: tearDown() removes the rows and leaves the migrated schema.
 */
class RotaMoveMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const string MIGRATION = 'migrations/2026_12_31_180000_let_series_items_be_removed_and_operations_be_undone.php';

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path(self::MIGRATION))->down();
    }

    protected function tearDown(): void
    {
        if (! Schema::hasColumn('rota_operations', 'undoes_id')) {
            (require database_path(self::MIGRATION))->up();
        }
        DB::table('rota_series')->delete();
        DB::table('rota_sundays')->delete();

        parent::tearDown();
    }

    #[Test]
    public function planned_series_and_their_operations_keep_what_they_have(): void
    {
        $this->assertFalse(Schema::hasColumn('rota_series_items', 'removed_at'));
        $sunday = DB::table('rota_sundays')->insertGetId(['date' => '2027-01-03']);
        $plan = DB::table('rota_service_plans')->insertGetId(['rota_sunday_id' => $sunday, 'service' => 'morning', 'needs_cover' => '[]', 'childrens_talk_subject' => 'Genesis']);
        $series = DB::table('rota_series')->insertGetId(['material' => 'childrens_talk', 'service' => 'morning', 'name' => 'Books', 'skipped_dates' => '[]']);
        DB::table('rota_series_items')->insert([
            ['rota_series_id' => $series, 'material' => 'childrens_talk', 'position' => 1, 'rota_service_plan_id' => $plan, 'title' => null],
            ['rota_series_id' => $series, 'material' => 'childrens_talk', 'position' => 2, 'rota_service_plan_id' => null, 'title' => 'Exodus'],
        ]);
        DB::table('rota_operations')->insert(['token' => '0b7c5f3e-4b0c-4f0e-8a43-111111111111', 'rota_series_id' => $series, 'description' => 'Planned the series “Books”', 'user_name' => 'Ann Admin']);
        $read = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        [$items, $operations] = [$read('rota_series_items'), $read('rota_operations')];

        (require database_path(self::MIGRATION))->up();

        $this->assertEquals(array_map(fn (array $row): array => [...$row, 'series_name' => null, 'removed_at' => null], $items), $read('rota_series_items'));
        $this->assertEquals(array_map(fn (array $row): array => [...$row, 'kind' => 'plan', 'undoes_id' => null], $operations), $read('rota_operations'));
    }
}
