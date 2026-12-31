<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Enums\CalendarEventStatus;
use App\Enums\CalendarServiceStatus;
use App\Livewire\Admin\Rota\ManageRota;
use App\Models\CalendarEvent;
use App\Models\Meeting;
use App\Models\RotaServicePlan;
use App\Models\User;
use App\Services\Calendar\SundayServiceCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** What the synced calendar says about a Sunday's services, and where the rota disagrees (#1584). */
class RotaCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const string SUNDAY = '2027-03-14';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-03-10 12:00', 'Europe/London'));
        Meeting::factory()->create(['slug' => 'sunday-mornings']);
        Meeting::factory()->create(['slug' => 'sunday-evenings']);
    }

    #[Test]
    public function a_matched_event_with_no_place_or_the_church_is_held_there(): void
    {
        $this->event(self::SUNDAY, 'morning');
        $this->event(self::SUNDAY, 'evening', ['location' => 'Crockenhill Baptist Church, Eynsford Road']);

        $this->assertSame([CalendarServiceStatus::AtChurch, CalendarServiceStatus::AtChurch], $this->read());
    }

    #[Test]
    public function a_renamed_occurrence_is_found_by_its_series(): void
    {
        $this->event('2027-03-07', 'evening', ['google_event_id' => 'abc_20270307T183000Z']);
        $this->event(self::SUNDAY, 'evening', ['google_event_id' => 'abc_20270314T183000Z', 'meeting_slug' => null, 'title' => '5 Churches', 'location' => 'Another Church', 'start_datetime' => self::SUNDAY.' 15:00:00']);

        $this->assertSame(CalendarServiceStatus::Elsewhere, $this->read()[1]);
    }

    #[Test]
    public function a_separate_event_replaces_a_cancelled_service(): void
    {
        $this->event(self::SUNDAY, 'evening', ['title' => 'No evening service']);
        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);

        $this->event(self::SUNDAY, 'evening', ['meeting_slug' => null, 'title' => 'Joint service', 'location' => 'Another Church']);
        $this->assertSame(CalendarServiceStatus::Elsewhere, $this->read()[1]);
    }

    #[Test]
    public function a_title_cancelling_the_other_service_leaves_this_one_on(): void
    {
        $morning = $this->event(self::SUNDAY, 'morning', ['title' => 'Morning service — no evening service']);
        $evening = $this->event(self::SUNDAY, 'evening', ['title' => 'Evening service (morning service cancelled)']);
        $this->assertSame([CalendarServiceStatus::AtChurch, CalendarServiceStatus::AtChurch], $this->read());

        $morning->update(['title' => 'Morning service cancelled']);
        $evening->update(['title' => 'No service']);
        $this->assertSame([CalendarServiceStatus::NotHeld, CalendarServiceStatus::NotHeld], $this->read());
    }

    #[Test]
    public function a_missing_service_counts_only_when_the_sync_covers_the_day(): void
    {
        $this->assertSame([CalendarServiceStatus::Unknown, CalendarServiceStatus::Unknown], $this->read());

        $this->event(self::SUNDAY, 'morning');
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $this->event('2027-03-21', 'evening');
        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);
    }

    #[Test]
    public function a_tentative_service_says_nothing(): void
    {
        $this->event(self::SUNDAY, 'morning', ['status' => CalendarEventStatus::Tentative]);

        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[0]);
    }

    #[Test]
    public function the_rota_warns_when_it_and_the_calendar_disagree(): void
    {
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
        $plan = RotaServicePlan::factory()->on(self::SUNDAY)->evening()->create(['not_held_here' => true]);
        $page = Livewire::test(ManageRota::class)->assertDontSee('The rota and the church calendar disagree');

        $event = $this->event(self::SUNDAY, 'evening', ['title' => 'Evening service']);
        $page->call('$refresh')
            ->assertSee('The rota and the church calendar disagree')
            ->assertSee('The calendar still has “Evening service” at 6:30pm.');

        $plan->update(['not_held_here' => false]);
        $page->call('$refresh')->assertDontSee('The rota and the church calendar disagree');

        $event->update(['location' => 'Another Church']);
        $page->call('$refresh')->assertSee('The calendar has this service at Another Church.');

        $event->update(['location' => null, 'status' => CalendarEventStatus::Cancelled]);
        $page->call('$refresh')->assertSee('The calendar has no evening service.');
    }

    #[Test]
    public function a_disagreement_stays_visible_when_the_gaps_filter_hides_its_sunday(): void
    {
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
        $gap = RotaServicePlan::factory()->on(self::SUNDAY)->create(['leader' => 'Lee Leader']);
        $event = $this->event(self::SUNDAY, 'morning', ['location' => 'Another Church']);
        $warning = 'Morning, 14 March: The calendar has this service at Another Church.';

        // Closing the last gap takes the Sunday off the page, but not what still needs sorting out.
        $page = Livewire::test(ManageRota::class)->set('gaps', true)
            ->assertSee($warning)
            ->assertDontSeeHtml('wire:click="revealSunday')
            ->call('editService', $gap->id)
            ->set('serviceForm.visitingPreacher', 'Vic Visitor')
            ->call('saveService')
            ->assertDontSee('14 March 2027</p>', false)
            ->assertSee($warning)
            ->assertSeeHtml("wire:click=\"revealSunday({$gap->rota_sunday_id})\"");

        $page->call('revealSunday', $gap->rota_sunday_id)
            ->assertSee('Vic Visitor')
            ->assertSee('No gaps in the services added so far')
            ->assertDontSeeHtml('wire:click="revealSunday');

        $event->delete();
        $page->call('$refresh')->assertDontSee('The rota and the church calendar disagree')->assertSee('Vic Visitor');

        // Asking for the gaps again starts from the gaps alone.
        $page->set('gaps', false)->set('gaps', true)->assertDontSee('Vic Visitor');
    }

    #[Test]
    public function a_past_sunday_gives_no_warning(): void
    {
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
        RotaServicePlan::factory()->on('2027-03-07')->create(['not_held_here' => true]);
        $this->event('2027-03-07', 'morning');

        Livewire::test(ManageRota::class)->assertDontSee('The rota and the church calendar disagree');
    }

    /** @param array<string, mixed> $attributes */
    private function event(string $date, string $service, array $attributes = []): CalendarEvent
    {
        $start = CarbonImmutable::parse($date.($service === 'morning' ? ' 10:30' : ' 18:30'));

        return CalendarEvent::factory()->create([
            'meeting_slug' => "sunday-{$service}s",
            'title' => ucfirst($service).' service',
            'location' => null,
            'start_datetime' => $start,
            'end_datetime' => $start->addMinutes(75),
            ...$attributes,
        ]);
    }

    /** @return list<CalendarServiceStatus> The morning's status, then the evening's */
    private function read(): array
    {
        $readings = app(SundayServiceCalendar::class)->read([self::SUNDAY])[self::SUNDAY];

        return [$readings['morning']->status, $readings['evening']->status];
    }
}
