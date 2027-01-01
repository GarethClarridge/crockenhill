<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Enums\CalendarEventStatus;
use App\Enums\CalendarServiceStatus;
use App\Livewire\Admin\Rota\ManageRota;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\User;
use App\Queries\RotaCalendarDisagreements;
use App\Services\Calendar\SundayServiceCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

        // The event the sync left out that day may be the service.
        CalendarSync::factory()->create(['skipped_dates' => [self::SUNDAY]]);
        $this->assertSame([CalendarServiceStatus::AtChurch, CalendarServiceStatus::Unknown], $this->read());
    }

    #[Test]
    public function a_tentative_service_says_nothing(): void
    {
        $this->event(self::SUNDAY, 'morning', ['status' => CalendarEventStatus::Tentative]);

        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[0]);
    }

    #[Test]
    public function an_unrelated_event_never_stands_in_for_a_service_or_shows_it_is_missing(): void
    {
        $this->event(self::SUNDAY, 'evening', ['meeting_slug' => null, 'title' => 'Church social']);
        $this->event('2027-03-21', 'morning');
        $this->event('2027-03-21', 'evening');
        $this->assertSame([CalendarServiceStatus::Unknown, CalendarServiceStatus::Unknown], $this->read());

        // With the morning confirmed, the social still leaves it unclear whether the evening is on.
        $this->event(self::SUNDAY, 'morning');
        $this->assertSame([CalendarServiceStatus::AtChurch, CalendarServiceStatus::Unknown], $this->read());

        $this->event(self::SUNDAY, 'evening', ['title' => 'No evening service']);
        $this->assertSame([CalendarServiceStatus::AtChurch, CalendarServiceStatus::NotHeld], $this->read());
    }

    #[Test]
    public function tentative_events_never_show_that_a_service_is_missing(): void
    {
        $morning = $this->event(self::SUNDAY, 'morning', ['status' => CalendarEventStatus::Tentative]);
        $later = $this->event('2027-03-21', 'evening');
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $morning->update(['status' => CalendarEventStatus::Confirmed]);
        $later->update(['status' => CalendarEventStatus::Tentative]);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $later->update(['status' => CalendarEventStatus::Confirmed, 'title' => 'No evening service']);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $later->update(['title' => 'Evening service']);
        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);
    }

    #[Test]
    public function a_renamed_occurrence_moved_into_the_other_window_counts_only_for_its_own_service(): void
    {
        foreach (['2027-03-07', '2027-03-21'] as $date) {
            $this->event($date, 'morning');
            $this->event($date, 'evening', ['google_event_id' => 'abc_'.str_replace('-', '', $date).'T183000Z']);
        }
        $this->event(self::SUNDAY, 'evening', ['google_event_id' => 'abc_20270314T183000Z', 'meeting_slug' => null, 'title' => 'Joint service', 'location' => 'Another Church', 'start_datetime' => self::SUNDAY.' 10:30:00']);

        $this->assertSame([CalendarServiceStatus::Unknown, CalendarServiceStatus::Elsewhere], $this->read());
    }

    #[Test]
    public function an_occurrence_whose_title_names_both_services_belongs_to_its_series(): void
    {
        foreach (['2027-03-07', '2027-03-21'] as $date) {
            $this->event($date, 'morning');
            $this->event($date, 'evening', ['google_event_id' => 'abc_'.str_replace('-', '', $date).'T183000Z']);
        }
        // The sync matches this title to the morning, whose pattern it tries first.
        $event = $this->event(self::SUNDAY, 'evening', ['google_event_id' => 'abc_20270314T183000Z', 'meeting_slug' => 'sunday-mornings', 'title' => 'Evening service (morning service cancelled)', 'is_categorized_automatically' => true]);
        $this->assertSame([CalendarServiceStatus::NotHeld, CalendarServiceStatus::AtChurch], $this->read());

        // An admin's own choice of meeting stands.
        $event->update(['title' => 'Family service', 'is_categorized_automatically' => false]);
        $this->assertSame([CalendarServiceStatus::AtChurch, CalendarServiceStatus::Unknown], $this->read());
    }

    #[Test]
    #[DataProvider('separateEvents')]
    public function a_separate_event_counts_only_when_it_is_clearly_the_service(string $title, CalendarServiceStatus $expected): void
    {
        $this->event(self::SUNDAY, 'morning');
        $this->event('2027-03-21', 'evening');
        $this->event(self::SUNDAY, 'evening', ['meeting_slug' => null, 'title' => $title, 'location' => 'Another Church']);

        $this->assertSame($expected, $this->read()[1]);
    }

    /** @return array<string, array{string, CalendarServiceStatus}> */
    public static function separateEvents(): array
    {
        return [
            'joint service' => ['Joint service', CalendarServiceStatus::Elsewhere],
            'joint service with a church' => ['Joint service with Another Church', CalendarServiceStatus::Elsewhere],
            '5 Churches' => ['5 Churches', CalendarServiceStatus::Elsewhere],
            'five churches service' => ['Five Churches joint service', CalendarServiceStatus::Elsewhere],
            '5 Churches social' => ['5 Churches quiz night', CalendarServiceStatus::Unknown],
            'planning' => ['Joint service planning', CalendarServiceStatus::Unknown],
            'rehearsal' => ['Joint service: music rehearsal', CalendarServiceStatus::Unknown],
            'to be confirmed' => ['Joint service (TBC)', CalendarServiceStatus::Unknown],
            'negative' => ['Joint service will not take place', CalendarServiceStatus::Unknown],
            'boiler' => ['Boiler service', CalendarServiceStatus::Unknown],
            'cancelled social' => ['Craft evening cancelled', CalendarServiceStatus::Unknown],
        ];
    }

    #[Test]
    public function a_replacement_must_be_the_only_one_confirmed_and_say_where_it_is(): void
    {
        $this->event(self::SUNDAY, 'evening', ['title' => 'Evening service cancelled']);
        $joint = $this->event(self::SUNDAY, 'evening', ['meeting_slug' => null, 'title' => 'Joint service', 'location' => 'Another Church']);
        $this->assertSame(CalendarServiceStatus::Elsewhere, $this->read()[1]);

        $joint->update(['location' => 'Crockenhill Baptist Church']);
        $this->assertSame(CalendarServiceStatus::AtChurch, $this->read()[1]);

        $joint->update(['location' => null]);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $joint->update(['location' => 'Another Church', 'status' => CalendarEventStatus::Tentative]);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $joint->update(['status' => CalendarEventStatus::Cancelled]);
        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);

        $joint->update(['status' => CalendarEventStatus::Confirmed]);
        $other = $this->event(self::SUNDAY, 'evening', ['meeting_slug' => null, 'title' => '5 Churches', 'location' => 'Third Church']);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        // A joint service in the afternoon could be either service's replacement, so it settles nothing.
        $other->delete();
        $joint->update(['start_datetime' => self::SUNDAY.' 15:00:00']);
        $this->assertSame([CalendarServiceStatus::Unknown, CalendarServiceStatus::Unknown], $this->read());
    }

    #[Test]
    public function contradictory_or_tentative_cancellations_say_nothing(): void
    {
        $usual = $this->event(self::SUNDAY, 'evening', ['google_event_id' => 'abc_20270314T183000Z']);
        $notice = $this->event(self::SUNDAY, 'evening', ['title' => 'No evening service']);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $usual->delete();
        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);

        $notice->update(['status' => CalendarEventStatus::Tentative]);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);
    }

    #[Test]
    #[DataProvider('unclearTitles')]
    public function an_unclear_title_says_nothing_and_gives_no_rota_warning(string $title): void
    {
        foreach (['morning', 'evening'] as $index => $service) {
            $this->event('2027-03-21', $service);
            $event = $this->event(self::SUNDAY, $service, ['title' => sprintf($title, ucfirst($service))]);
            $on = RotaServicePlan::factory()->on(self::SUNDAY)->create(['service' => $service, 'not_held_here' => false]);

            $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[$index]);
            $this->assertSame([], $this->warnings($on));

            $event->update(['title' => ucfirst($service).' service']);
            $this->assertSame(CalendarServiceStatus::AtChurch, $this->read()[$index]);
        }
    }

    /** @return array<string, array{string}> */
    public static function unclearTitles(): array
    {
        return [
            'asked' => ['%s service cancelled?'],
            'denied' => ['%s service not cancelled'],
            'part of it' => ['%s service - lunch cancelled'],
            'denied first' => ['No, the %s service is on'],
            'denied another way' => ['%s service is on, no service cancelled'],
        ];
    }

    #[Test]
    #[DataProvider('cancelledTitles')]
    public function a_plain_cancellation_is_understood(string $title): void
    {
        $this->event(self::SUNDAY, 'evening', ['google_event_id' => 'abc_20270314T183000Z', 'title' => $title]);

        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);
    }

    /** @return array<string, array{string}> */
    public static function cancelledTitles(): array
    {
        return [
            'no evening service' => ['No evening service'],
            'no service' => ['NO SERVICE tonight'],
            'no Sunday service' => ['No Sunday evening service this week'],
            'dated' => ['No evening service on 14th March'],
            'cancelled' => ['Sunday evening service - CANCELLED'],
            'cancelled for a reason' => ['Evening service cancelled due to snow'],
            'American spelling' => ['Canceled: evening service'],
            'both services' => ['Morning and evening services cancelled'],
        ];
    }

    #[Test]
    public function an_unclear_later_service_does_not_show_that_services_carry_on(): void
    {
        $this->event(self::SUNDAY, 'morning');
        $later = $this->event('2027-03-21', 'evening', ['title' => 'Evening service cancelled?']);
        $this->assertSame(CalendarServiceStatus::Unknown, $this->read()[1]);

        $later->update(['title' => 'Evening service']);
        $this->assertSame(CalendarServiceStatus::NotHeld, $this->read()[1]);
    }

    #[Test]
    public function the_december_2026_carol_services_and_missing_evening_are_read_correctly(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Europe/London'));
        $dates = ['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27', '2027-01-03'];
        $titles = ['2026-12-13' => 'Alternative Carols', '2026-12-20' => 'Carols by Candlelight'];
        foreach ($dates as $date) {
            $this->event($date, 'morning');
            if ($date !== '2026-12-27') {
                $this->event($date, 'evening', [
                    'google_event_id' => 'abc_'.str_replace('-', '', $date).'T180000Z',
                    'meeting_slug' => isset($titles[$date]) ? null : 'sunday-evenings',
                    'title' => $titles[$date] ?? 'Sunday evening service',
                    'location' => 'Crockenhill Baptist Church',
                    'start_datetime' => "{$date} 18:00:00",
                ]);
            }
        }

        $readings = app(SundayServiceCalendar::class)->read($dates);

        $this->assertSame([
            '2026-12-06' => CalendarServiceStatus::AtChurch,
            '2026-12-13' => CalendarServiceStatus::AtChurch,
            '2026-12-20' => CalendarServiceStatus::AtChurch,
            '2026-12-27' => CalendarServiceStatus::NotHeld,
            '2027-01-03' => CalendarServiceStatus::AtChurch,
        ], array_map(fn (array $reading): CalendarServiceStatus => $reading['evening']->status, $readings));
    }

    #[Test]
    public function an_unclear_calendar_gives_no_rota_warning_either_way(): void
    {
        $plan = RotaServicePlan::factory()->on(self::SUNDAY)->evening()->create(['not_held_here' => false]);
        $this->event(self::SUNDAY, 'morning');
        $this->event('2027-03-21', 'evening');
        $this->assertSame([$plan->id => 'The calendar has no evening service.'], $this->warnings($plan));

        $event = $this->event(self::SUNDAY, 'evening', ['meeting_slug' => null, 'title' => 'Church social', 'location' => 'The Chequers']);
        $this->assertSame([], $this->warnings($plan));

        $event->update(['title' => 'Joint service']);
        $this->assertSame([$plan->id => 'The calendar has this service at The Chequers.'], $this->warnings($plan));

        $plan->update(['not_held_here' => true]);
        $this->assertSame([], $this->warnings($plan));

        $event->update(['title' => 'Church social', 'location' => null]);
        $this->assertSame([], $this->warnings($plan));

        $event->update(['title' => 'Joint service', 'location' => 'Crockenhill Baptist Church']);
        $this->assertSame([$plan->id => 'The calendar still has “Joint service” at 6:30pm.'], $this->warnings($plan));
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

    /** @return array<int, string> */
    private function warnings(RotaServicePlan $plan): array
    {
        return app(RotaCalendarDisagreements::class)->for(RotaSunday::query()->with('servicePlans')->whereKey($plan->rota_sunday_id)->get());
    }

    /** @return list<CalendarServiceStatus> The morning's status, then the evening's */
    private function read(): array
    {
        $readings = app(SundayServiceCalendar::class)->read([self::SUNDAY])[self::SUNDAY];

        return [$readings['morning']->status, $readings['evening']->status];
    }
}
