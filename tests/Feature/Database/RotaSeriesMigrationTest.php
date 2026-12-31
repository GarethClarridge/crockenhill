<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Runs the real migration on a rota from before #1603. MySQL commits each structure change at once,
 * so RefreshDatabase cannot undo these: tearDown() removes the rows and leaves the migrated schema.
 */
class RotaSeriesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const string MIGRATION = 'migrations/2026_12_31_160000_create_rota_series_tables.php';

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path(self::MIGRATION))->down();
    }

    protected function tearDown(): void
    {
        if (! Schema::hasTable('rota_series')) {
            (require database_path(self::MIGRATION))->up();
        }
        DB::table('rota_sundays')->delete();

        parent::tearDown();
    }

    #[Test]
    public function services_already_on_the_rota_are_untouched_and_join_no_series(): void
    {
        foreach (['2026-12-27', '2027-01-03', '2027-01-10'] as $date) {
            $sunday = DB::table('rota_sundays')->insertGetId(['date' => $date]);
            $plan = DB::table('rota_service_plans')->insertGetId([
                'rota_sunday_id' => $sunday, 'service' => 'morning', 'needs_cover' => '[]', 'version' => 3,
                'childrens_talk_series' => 'Books of the Bible', 'childrens_talk_subject' => "Talk {$date}", 'sermon_series' => 'Mark',
            ]);
            DB::table('rota_changes')->insert(['rota_sunday_id' => $sunday, 'rota_service_plan_id' => $plan, 'user_name' => 'Ann Admin', 'changes' => '[]']);
        }
        $tables = ['rota_sundays', 'rota_service_plans', 'rota_changes'];
        $read = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), $tables);
        $before = $read();

        (require database_path(self::MIGRATION))->up();

        $this->assertSame($before, $read());
        foreach (['rota_series', 'rota_series_items', 'rota_operations', 'rota_operation_changes'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }
}
