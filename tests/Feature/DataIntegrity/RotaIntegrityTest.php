<?php

declare(strict_types=1);

namespace Tests\Feature\DataIntegrity;

use App\Data\RotaDateRange;
use App\Enums\RotaMaterial;
use App\Enums\RotaOperationKind;
use App\Enums\SermonService;
use App\Models\RotaChange;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RotaIntegrityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_date_is_on_the_rota_once(): void
    {
        RotaSunday::factory()->create(['date' => '2027-01-03']);

        $this->expectException(UniqueConstraintViolationException::class);
        RotaSunday::factory()->create(['date' => '2027-01-03']);
    }

    #[Test]
    public function a_sunday_has_each_service_once(): void
    {
        $plan = RotaServicePlan::factory()->create();
        RotaServicePlan::factory()->evening()->create(['rota_sunday_id' => $plan->rota_sunday_id]);

        $this->expectException(UniqueConstraintViolationException::class);
        RotaServicePlan::factory()->create(['rota_sunday_id' => $plan->rota_sunday_id]);
    }

    #[Test]
    public function the_2027_document_is_loaded_once_and_keeps_what_is_already_there(): void
    {
        RotaServicePlan::factory()->on('2027-01-10')->create(['leader' => 'Already here']);
        $migration = require database_path('migrations/2026_12_30_130000_add_2027_to_the_sunday_rota.php');

        $migration->up();
        $migration->up();

        $this->assertSame(RotaDateRange::year(2027)->sundays(), RotaSunday::query()->orderBy('date')->get()->map(fn (RotaSunday $sunday): string => $sunday->date->toDateString())->all());
        $this->assertSame(104, RotaServicePlan::query()->count());
        $this->assertSame('Already here', RotaServicePlan::forService('2027-01-10', SermonService::Morning)?->leader);
        $this->assertSame('No service at Crockenhill · 5 Churches', RotaServicePlan::forService('2027-02-28', SermonService::Evening)?->notHeldLabel());
        $this->assertSame(2, RotaServicePlan::query()->where('not_held_here', true)->count());
        $this->assertSame(['leader', 'preacher'], RotaServicePlan::forService('2027-08-15', SermonService::Morning)?->needs_cover);
        $this->assertSame([], RotaServicePlan::forService('2027-08-15', SermonService::Evening)?->needs_cover);
        $this->assertSame(['Motto Text', 'Easter Sunday'], RotaSunday::query()->whereNotNull('notes')->orderBy('date')->pluck('notes')->all());
    }

    #[Test]
    public function usual_communion_is_planned_except_where_somebody_has_decided(): void
    {
        $evening = RotaServicePlan::factory()->on('2027-01-03')->evening()->create();
        $edited = RotaServicePlan::factory()->on('2027-01-17')->create(['leader' => 'Lee Leader']);
        $decided = RotaServicePlan::factory()->on('2027-02-07')->evening()->create();
        $away = RotaServicePlan::factory()->on('2027-03-07')->evening()->create(['not_held_here' => true]);
        $otherService = RotaServicePlan::factory()->on('2027-01-03')->create();
        $otherWeek = RotaServicePlan::factory()->on('2027-01-10')->evening()->create();
        foreach ([[$edited, 'Leader'], [$decided, 'Communion']] as [$plan, $field]) {
            RotaChange::query()->create([...$plan->changeKeys(), 'user_name' => 'Ann Admin', 'changes' => [['field' => $field, 'from' => null, 'to' => null]]]);
        }
        $migration = require database_path('migrations/2026_12_30_150000_plan_usual_communion_on_the_rota.php');

        $migration->up();
        $migration->up();

        $this->assertEqualsCanonicalizing([$evening->id, $edited->id], RotaServicePlan::query()->where('communion', true)->pluck('id')->all());
        $this->assertSame([2, 2, 1, 1, 1, 1], array_map(
            fn (RotaServicePlan $plan): int => $plan->refresh()->version,
            [$evening, $edited, $decided, $away, $otherService, $otherWeek],
        ));
    }

    #[Test]
    public function a_series_item_has_its_words_only_while_it_has_no_service(): void
    {
        $plan = RotaServicePlan::factory()->create();
        $waiting = RotaSeriesItem::factory()->create();
        $placed = RotaSeriesItem::factory()->on($plan)->create();

        foreach ([[$waiting, ['title' => null]], [$placed, ['title' => 'Exodus']], [$placed, ['passage' => 'Mark 1']], [$placed, ['rota_service_plan_id' => null]]] as [$item, $change]) {
            $this->assertRefused(fn () => $item->fresh()?->update($change), 'rota_series_items_words_in_one_place_check');
        }
        $waiting->update(['title' => null, 'passage' => 'Mark 1']);
        // Deleting the service would lose the words, so it is refused.
        $this->assertRefused(fn () => $plan->sunday->delete(), 'foreign key constraint fails');
    }

    #[Test]
    public function a_service_has_one_series_item_for_its_talk_and_one_for_its_sermon(): void
    {
        $plan = RotaServicePlan::factory()->create();
        $talk = RotaSeriesItem::factory()->on($plan)->create();
        RotaSeriesItem::factory()->on($plan)->for(RotaSeries::factory()->sermons(), 'series')->create();

        $this->assertRefused(fn () => RotaSeriesItem::factory()->on($plan)->create(), 'rota_series_items_rota_service_plan_id_material_unique');
        $this->assertRefused(fn () => $talk->update(['material' => RotaMaterial::Sermon]), 'constraint');
        $this->assertRefused(fn () => RotaSeriesItem::factory()->create(['rota_series_id' => $talk->rota_series_id, 'position' => $talk->position]), 'rota_series_items_rota_series_id_position_unique');
    }

    #[Test]
    public function an_operation_on_the_rota_is_saved_once(): void
    {
        $operation = ['token' => '0b7c5f3e-4b0c-4f0e-8a43-111111111111', 'rota_series_id' => RotaSeries::factory()->create()->id, 'description' => 'Planned a series', 'user_name' => 'Ann Admin'];
        RotaOperation::query()->create($operation);

        $this->expectException(UniqueConstraintViolationException::class);
        RotaOperation::query()->create($operation);
    }

    #[Test]
    public function an_item_taken_out_of_its_series_has_no_service(): void
    {
        $placed = RotaSeriesItem::factory()->on(RotaServicePlan::factory()->create())->create();

        foreach ([['removed_at' => now()], ['series_name' => 'Kings']] as $change) {
            $this->assertRefused(fn () => $placed->fresh()?->update($change), 'rota_series_items_nothing_kept_with_a_service_check');
        }
        $placed->update(['rota_service_plan_id' => null, 'title' => 'Genesis', 'removed_at' => now()]);
        $this->assertSame([], $placed->series->items->all());
    }

    #[Test]
    public function an_operation_is_undone_once(): void
    {
        $move = RotaOperation::factory()->create();
        RotaOperation::factory()->create(['kind' => RotaOperationKind::Undo, 'undoes_id' => $move->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        RotaOperation::factory()->create(['kind' => RotaOperationKind::Undo, 'undoes_id' => $move->id]);
    }

    private function assertRefused(callable $write, string $reason): void
    {
        try {
            $write();
        } catch (QueryException $exception) {
            $this->assertStringContainsString($reason, $exception->getMessage());

            return;
        }

        $this->fail("Nothing refused it: {$reason}");
    }
}
