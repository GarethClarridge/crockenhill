<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\RotaRole;
use App\Models\RotaServicePlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Runs the real migration on a rota from before #1601. MySQL commits each structure change at once,
 * so RefreshDatabase cannot undo these: tearDown() removes the rows and leaves the migrated schema.
 */
class MorningSlotSwitchesMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_31_120000_add_morning_slot_switches_to_the_rota.php'))->down();
    }

    protected function tearDown(): void
    {
        if (! Schema::hasColumn('rota_service_plans', 'has_childrens_talk')) {
            (require database_path('migrations/2026_12_31_120000_add_morning_slot_switches_to_the_rota.php'))->up();
        }
        DB::table('rota_sundays')->delete();

        parent::tearDown();
    }

    #[Test]
    public function services_already_on_the_rota_keep_their_details_with_both_slots_on(): void
    {
        $sunday = DB::table('rota_sundays')->insertGetId(['date' => '2027-01-03']);
        $row = ['rota_sunday_id' => $sunday, 'service' => 'morning', 'childrens_talk_speaker' => 'Tam Talker', 'mission_partner' => 'Example Mission', 'needs_cover' => '["mission"]', 'version' => 4];
        $plan = DB::table('rota_service_plans')->insertGetId($row);

        (require database_path('migrations/2026_12_31_120000_add_morning_slot_switches_to_the_rota.php'))->up();
        // The release still running while this deploys knows nothing of the switches.
        DB::table('rota_service_plans')->insert(['rota_sunday_id' => $sunday, 'service' => 'evening', 'needs_cover' => '[]']);

        $upgraded = RotaServicePlan::query()->findOrFail($plan);
        $this->assertSame($row, array_intersect_key($upgraded->getAttributes(), $row));
        $this->assertSame([true, true], [$upgraded->has_childrens_talk, $upgraded->has_mission_slot]);
        $this->assertSame('Tam Talker', $upgraded->settledPerson(RotaRole::ChildrensTalk));
        $this->assertTrue($upgraded->needsCover(RotaRole::Mission));
        $this->assertSame(2, DB::table('rota_service_plans')->where('has_childrens_talk', true)->where('has_mission_slot', true)->count());
    }
}
