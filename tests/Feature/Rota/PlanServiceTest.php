<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Data\PlannedServiceItem;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\PlanService;
use App\Models\RotaChange;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\Song;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Planning one service from the rota (#1587).
 */
class PlanServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-30 12:00:00');
        $this->actingAs(User::factory()->crockenhillAdmin()->create(['name' => 'Ann Admin']));
    }

    #[Test]
    public function an_admin_opens_it_from_the_rota_and_nobody_else_can(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-03')->create();
        RotaServicePlan::factory()->on('2027-01-03')->evening()->create(['not_held_here' => true]);
        $address = route('admin.rota.plan-service', $plan);

        $rota = $this->get(route('admin.rota.index'))->assertOk()->assertSee($address, false);
        // Once in the table and once in the cards, and never for a service that isn't held here.
        $this->assertSame(2, substr_count((string) $rota->getContent(), '/plan"'));
        $this->get($address)->assertOk()->assertSeeLivewire(PlanService::class)->assertSee('Morning service, 3 January 2027')
            ->assertSee(route('admin.rota.show', ['date' => '2027-01-03', 'service' => 'morning']), false);
        $this->get(route('admin.rota.show', '2027-01-03'))->assertOk()->assertSee($address, false);

        $this->actingAs(User::factory()->create());
        $this->get($address)->assertForbidden();
        auth()->logout();
        $this->get($address)->assertRedirect(route('login'));
    }

    #[Test]
    public function a_new_plan_starts_with_the_parts_the_rota_has(): void
    {
        $plan = RotaServicePlan::factory()->create(['passage' => 'John 3', 'leader' => 'Lee Leader', 'has_mission_slot' => false, 'communion' => true]);
        $page = $this->plan($plan)->assertSee('John 3, read by Lee Leader')->assertSee('Save the plan to see its order-of-service email');

        $this->assertSame(['Welcome', 'Notices', 'Song', 'Prayer', 'Children’s talk', 'Song', 'Bible reading', 'Song', 'Sermon', 'Communion', 'Song'], $this->labels($page));
        $this->assertDatabaseCount('rota_service_orders', 0);

        $evening = RotaServicePlan::factory()->evening()->create();
        $this->assertSame(['Welcome', 'Song', 'Prayer', 'Bible reading', 'Song', 'Sermon', 'Song'], $this->labels($this->plan($evening)));
    }

    #[Test]
    public function an_admin_adds_moves_and_removes_items_and_saves(): void
    {
        $plan = RotaServicePlan::factory()->evening()->create();
        $page = $this->plan($plan);
        [$welcome, $song, $prayer] = $this->keys($page);

        $page->call('moveItem', $prayer, 'up')
            ->assertDispatched('service-item-placed', key: $prayer, moved: 'up')
            ->assertSee('Prayer is item 2 of 7.')
            ->call('moveItem', $welcome, 'up')
            ->call('moveItem', $welcome, 'down')
            ->call('removeItem', $song)
            // The last of the typing arrives late.
            ->set("form.items.{$song}.title", 'Amaz')
            ->set('newKind', 'other')->set('newPlace', $prayer)->call('addItem');
        $this->assertSame(['Other', 'Prayer', 'Welcome', 'Bible reading', 'Song', 'Sermon', 'Song'], $this->labels($page));

        $other = $this->keys($page)[0];
        $page->call('save')->assertHasErrors("form.items.{$other}.title")
            ->set("form.items.{$other}.title", '  Baptism of Sam ')
            ->set('form.points', "1. One\n- a\nTwo")
            ->call('save')->assertHasNoErrors()->assertSee('Order of service: ');

        $order = RotaServiceOrder::query()->sole();
        $this->assertSame(1, $order->version);
        $this->assertSame('Baptism of Sam', $order->items[0]->title ?? null);
        $this->assertSame([['point' => 'One', 'sub_points' => ['a']], 'Two'], $order->sermon_points);
        $this->assertSame(1, $plan->refresh()->version);
        $change = RotaChange::query()->sole();
        $this->assertSame([$plan->id, 'Ann Admin'], [$change->rota_service_plan_id, $change->user_name]);
        $this->assertEquals([
            ['field' => 'Order of service', 'from' => null, 'to' => 'Other: Baptism of Sam; Prayer; Welcome; Bible reading; Song: to be chosen; Sermon; Song: to be chosen'],
            ['field' => 'Sermon points', 'from' => null, 'to' => 'One; - a; Two'],
        ], $change->changes);

        // The page and the rota both show it, and saving again changes nothing.
        $page->assertSee('Ann Admin, 30 Dec 2026, 12:00')->call('save');
        $this->assertSame(1, $order->refresh()->version);
        Livewire::test(ManageRota::class)->call('editService', $plan->id)->assertSee('Baptism of Sam');
    }

    #[Test]
    public function a_song_is_found_by_its_title_or_number_or_typed_in(): void
    {
        $song = Song::factory()->create(['title' => 'Amazing Grace #772', 'canonical_key' => 'amazing grace 772', 'praise_number' => '772']);
        $page = $this->plan(RotaServicePlan::factory()->evening()->create());
        [, $first, , , $second] = $this->keys($page);

        $page->assertSee('3 songs still to choose')
            ->set("form.items.{$first}.title", '772')->assertSee('Praise! 772 Amazing Grace')
            ->set("form.items.{$first}.title", 'amazing gr')->assertSee('Praise! 772 Amazing Grace')
            ->call('chooseSong', $first, $song->id)->assertSet("form.items.{$first}.song_id", $song->id)
            ->call('changeSong', $first)->assertSet("form.items.{$first}.song_id", null)
            ->call('chooseSong', $first, $song->id)
            ->set("form.items.{$second}.title", 'Brand new')->assertSee('No song on the site matches')
            ->call('save')->assertHasNoErrors()->assertSee('Typed in, so not linked')->assertSee('1 song still to choose')
            ->assertSee('Song: Brand new');

        $items = RotaServiceOrder::query()->sole()->items ?? [];
        $this->assertSame([['Amazing Grace #772', $song->id], ['Brand new', null], [null, null]], array_values(array_map(
            fn (PlannedServiceItem $item): array => [$item->title, $item->songId],
            array_filter($items, fn (PlannedServiceItem $item): bool => $item->type === ServiceSectionType::Song),
        )));

        // A song that leaves the site leaves its title behind, and typing over it is not choosing it.
        $song->delete();
        $page->call('$refresh')->assertSee('Song: Amazing Grace #772')->assertDontSee('This is the email for the plan as last saved')
            ->set("form.items.{$first}.title", 'Amazing Grace')->call('save')->assertHasNoErrors();
        $this->assertSame(['Amazing Grace', null], [RotaServiceOrder::query()->sole()->items[1]->title ?? null, RotaServiceOrder::query()->sole()->items[1]->songId ?? null]);
    }

    #[Test]
    public function the_page_follows_the_rota_after_it_is_saved(): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'Lee Leader', 'mission_speaker' => 'Mo Mission']);
        $page = $this->plan($plan)->call('save')->assertDontSee('On the rota, but not in this order')->assertSee('Leader: Lee Leader');

        // Changing who does what is another edit, and doesn't stop this plan being saved.
        $plan->update(['leader' => 'Nia New', 'has_mission_slot' => false, 'communion' => true, 'version' => 2]);
        $page->call('$refresh')
            ->assertSee('Leader: Nia New')
            ->assertSee('No longer on the rota for this service')
            ->assertDontSee('Mo Mission')
            ->assertSee('On the rota, but not in this order')
            ->call('addItem', 'communion_leader')
            ->assertDontSee('On the rota, but not in this order')
            ->assertSee('This is the email for the plan as last saved')
            ->assertDontSee('Copy email')
            ->call('addItem', 'communion_leader')
            ->call('save')->assertHasNoErrors()
            ->assertDontSee('This is the email for the plan as last saved')
            ->assertSee('Copy email');

        $this->assertCount(1, array_filter(RotaServiceOrder::query()->sole()->items ?? [], fn (PlannedServiceItem $item): bool => $item->role === RotaRole::CommunionLeader));
    }

    #[Test]
    public function two_people_cannot_overwrite_each_other(): void
    {
        $plan = RotaServicePlan::factory()->create();
        $mine = $this->plan($plan)->set('form.points', 'Mine');
        $this->plan($plan)->set('form.points', 'Theirs')->call('save');

        $mine->call('save')->assertSee('Someone else has changed this plan since you opened it')->assertSet('form.points', 'Mine');
        $this->assertSame(['Theirs'], RotaServiceOrder::query()->sole()->sermon_points);

        $mine->call('reopen')->assertSet('form.points', 'Theirs')->assertDontSee('Someone else has changed this plan')
            ->set('form.points', 'Both')->call('save');
        $this->assertSame(['Both'], RotaServiceOrder::query()->sole()->sermon_points);
    }

    #[Test]
    public function an_empty_order_and_an_overlong_point_are_refused(): void
    {
        $page = $this->plan(RotaServicePlan::factory()->create())->set('form.points', "Fine\n- ".str_repeat('x', 256))->call('save')->assertHasErrors('form.points');

        foreach ($this->keys($page) as $key) {
            $page->call('removeItem', $key);
        }

        $page->call('save')->assertHasErrors('form.items')->assertSee('Add at least one item.');
        $this->assertDatabaseCount('rota_service_orders', 0);
    }

    #[Test]
    public function a_service_not_held_here_has_nothing_to_plan(): void
    {
        $this->plan(RotaServicePlan::factory()->create(['not_held_here' => true, 'not_held_reason' => 'Away day']))
            ->assertSee('No service at Crockenhill · Away day')
            ->assertDontSee('Save the plan');
    }

    #[Test]
    public function a_plan_sends_nothing_and_stays_off_every_other_page_and_the_services_record(): void
    {
        Mail::fake();
        $song = Song::factory()->create(['title' => 'Amazing Grace', 'slug' => 'amazing-grace']);
        $page = $this->plan(RotaServicePlan::factory()->on('2027-01-03')->create());
        $page->call('chooseSong', $this->keys($page)[2], $song->id)->set('form.points', 'Secret point')->call('save')->assertHasNoErrors();

        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('church_services', 0);
        $this->assertDatabaseCount('church_service_items', 0);
        $this->assertDatabaseCount('sermons', 0);

        foreach (['/', '/christ/sermons', route('members.home'), route('church.songs.index'), route('church.songs.show', $song), route('admin.services.index')] as $address) {
            $this->get($address)->assertDontSee('Secret point')->assertDontSee('3 January 2027')->assertDontSee('3 Jan 2027');
        }
    }

    /** @return Testable<PlanService> */
    private function plan(RotaServicePlan $plan): Testable
    {
        return Livewire::test(PlanService::class, ['plan' => $plan]);
    }

    /**
     * @param  Testable<PlanService>  $page
     * @return list<string>
     */
    private function keys(Testable $page): array
    {
        return array_keys($page->instance()->form->items);
    }

    /**
     * @param  Testable<PlanService>  $page
     * @return list<string>
     */
    private function labels(Testable $page): array
    {
        return array_values(array_map(fn (PlannedServiceItem $item): string => $item->label(), $page->instance()->form->plannedItems()));
    }
}
