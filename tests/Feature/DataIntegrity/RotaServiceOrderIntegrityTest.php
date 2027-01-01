<?php

declare(strict_types=1);

namespace Tests\Feature\DataIntegrity;

use App\Actions\SaveRotaEntry;
use App\Data\PlannedServiceItem;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\Song;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RotaServiceOrderIntegrityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_service_has_one_order(): void
    {
        $order = RotaServiceOrder::factory()->create();

        $this->expectException(UniqueConstraintViolationException::class);
        RotaServiceOrder::factory()->create(['rota_service_plan_id' => $order->rota_service_plan_id]);
    }

    #[Test]
    public function an_order_goes_with_its_service(): void
    {
        $order = RotaServiceOrder::factory()->create();
        $order->plan->sunday->delete();

        $this->assertDatabaseCount('rota_service_orders', 0);
    }

    #[Test]
    public function what_is_saved_comes_back_the_same_and_saving_it_again_changes_nothing(): void
    {
        $song = Song::factory()->create();
        $attributes = [
            'items' => [
                PlannedServiceItem::typed(ServiceSectionType::Song, $song->title, $song->id),
                PlannedServiceItem::typed(ServiceSectionType::Prayer),
                PlannedServiceItem::fromRota(RotaRole::Preacher),
            ],
            'sermon_points' => ['One', ['point' => 'Two', 'sub_points' => ['a', 'b']]],
        ];
        $order = RotaServiceOrder::query()->create(['rota_service_plan_id' => RotaServicePlan::factory()->create()->id]);
        $user = User::factory()->create();

        $this->assertTrue(app(SaveRotaEntry::class)->execute($order, 0, $attributes, $user));
        $order->refresh();
        $this->assertEquals($attributes['items'], $order->items);
        $this->assertSame($attributes['sermon_points'], $order->sermon_points);

        $this->assertFalse(app(SaveRotaEntry::class)->execute($order, 1, $attributes, $user));
        $this->assertSame(1, $order->refresh()->version);
        $this->assertDatabaseCount('rota_changes', 1);
    }

    /** The rota's words are read when they are needed, so a copy here could only go out of date. */
    #[Test]
    public function an_item_the_rota_fills_in_keeps_no_words_of_its_own(): void
    {
        $item = PlannedServiceItem::fromArray(['section_type' => 'song', 'role' => 'preacher', 'title' => 'Copied', 'song_id' => 4]);

        $this->assertSame(['section_type' => 'sermon', 'role' => 'preacher', 'title' => null, 'song_id' => null], $item?->toArray());
        $this->assertNull(PlannedServiceItem::fromArray(['section_type' => 'other', 'role' => 'leader']));
        $this->assertNull(PlannedServiceItem::fromArray(['section_type' => 'nonsense']));
    }
}
