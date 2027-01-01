<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PageArea;
use App\Models\CalendarEvent;
use App\Models\Meeting;
use App\Models\Page;
use App\Services\Calendar\GoogleCalendarSyncService;
use Carbon\Carbon;
use Database\Seeders\MeetingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Spatie\GoogleCalendar\Event;
use Tests\TestCase;

class MeetingControllerTest extends TestCase
{
    use RefreshDatabase;

    // ── show (public) ──────────────────────────────────────────────────────

    #[Test]
    public function public_meeting_show_returns_200(): void
    {
        $meeting = Meeting::factory()->create([
            'slug' => 'youth-group',
            'day' => 'Friday',
            'start_time' => '19:00:00',
            'end_time' => '21:00:00',
            'location' => 'Church Hall',
            'who' => 'All ages',
            'type' => 'Adults',
        ]);

        $response = $this->get('/community/youth-group');
        $response->assertStatus(200);
        $response->assertSee('Church Hall');
    }

    #[Test]
    public function seeded_meeting_details_agree_with_the_january_2027_calendar(): void
    {
        $this->travelTo('2027-01-01 12:00:00');
        $this->seed(MeetingSeeder::class);

        $events = [
            ['baby-talk', 'Baby Talk', '2027-01-06 09:30:00', '2027-01-06 11:30:00'],
            ['baby-talk', 'Baby Talk', '2027-01-13 09:30:00', '2027-01-13 11:30:00'],
            ['coffee-cup', 'Coffee Cup', '2027-01-07 10:30:00', '2027-01-07 12:00:00'],
            ['prayer-meeting', 'Prayer meeting', '2027-01-03 10:00:00', '2027-01-03 10:10:00'],
            ['bible-study', 'Bible study: Group 1', '2027-01-05 14:00:00', '2027-01-05 15:30:00'],
            ['bible-study', 'Bible study: Group 2', '2027-01-05 19:30:00', '2027-01-05 21:00:00'],
            ['bible-study', 'Bible study: Group 3', '2027-01-06 20:00:00', '2027-01-06 21:30:00'],
        ];

        $sync = app(GoogleCalendarSyncService::class);
        foreach ($events as $index => [$slug, $title, $start, $end]) {
            $event = new Event;
            $event->id = 'january-fixture-'.$index;
            $event->name = $title;
            $event->description = 'January 2027 calendar fixture';
            $event->location = 'Crockenhill Baptist Church';
            $event->startDateTime = Carbon::parse($start, 'Europe/London');
            $event->endDateTime = Carbon::parse($end, 'Europe/London');
            $event->status = 'confirmed';

            $synced = $sync->syncSingleEvent($event);
            $this->assertSame($slug, $synced->meeting_slug);
            $this->assertSame($start, $synced->start_datetime->format('Y-m-d H:i:s'));
            $this->assertSame($end, $synced->end_datetime->format('Y-m-d H:i:s'));
        }

        $this->assertDatabaseHas('meetings', [
            'slug' => 'baby-talk', 'day' => 'Wednesday', 'start_time' => '09:30:00', 'end_time' => '11:30:00',
        ]);
        $this->get('/community/baby-talk')->assertOk()
            ->assertSee('Wednesday | 9:30am')
            ->assertSee('6 Jan 2027')
            ->assertSee('13 Jan 2027')
            ->assertDontSee('9:15am');

        $this->assertDatabaseHas('meetings', [
            'slug' => 'coffee-cup', 'day' => 'Thursday', 'start_time' => '10:30:00', 'end_time' => '12:00:00',
        ]);
        $this->get('/community/coffee-cup')->assertOk()
            ->assertSee('Thursday | 10:30am')
            ->assertDontSee('11:00am');

        $this->assertDatabaseHas('meetings', [
            'slug' => 'prayer-meeting', 'day' => 'Sundays', 'start_time' => '10:00:00', 'end_time' => '10:10:00',
            'location' => 'Crockenhill Baptist Church',
        ]);
        $this->get('/community/prayer-meeting')->assertOk()
            ->assertSee('Sundays | 10:00am')
            ->assertDontSee('Zoom (ask for the link or dial-in)');

        $this->assertDatabaseHas('meetings', [
            'slug' => 'bible-study',
            'day' => 'Tuesday 2:00–3:30pm; Tuesday 7:30–9:00pm; Wednesday 8:00–9:30pm',
            'start_time' => null,
            'end_time' => null,
        ]);
        $this->get('/community/bible-study')->assertOk()
            ->assertSee('Tuesday 2:00–3:30pm; Tuesday 7:30–9:00pm; Wednesday 8:00–9:30pm')
            ->assertSee('Bible study: Group 1')
            ->assertSee('Bible study: Group 2')
            ->assertSee('Bible study: Group 3')
            ->assertDontSee('Tuesdays or Thursdays');
    }

    #[Test]
    public function public_meeting_show_drops_the_carols_card_once_the_carols_have_passed(): void
    {
        $this->travelTo('2026-12-17 09:00:00');

        $this->assertNotContains('carols-in-the-chequers', $this->relatedSlugsBesideTheCarols());
    }

    #[Test]
    public function public_meeting_show_offers_the_carols_card_before_the_carols(): void
    {
        $this->travelTo('2026-12-01 09:00:00');

        $this->assertContains('carols-in-the-chequers', $this->relatedSlugsBesideTheCarols());
    }

    /**
     * @return list<string>
     */
    private function relatedSlugsBesideTheCarols(): array
    {
        Meeting::factory()->create(['slug' => 'youth-group']);
        Page::factory()->create(['area' => PageArea::Community, 'slug' => 'carols-in-the-chequers', 'admin' => 'no']);

        return $this->get('/community/youth-group')->assertOk()->viewData('links')->pluck('slug')->all();
    }

    #[Test]
    public function show_returns_404_for_nonexistent_meeting(): void
    {
        $response = $this->get('/community/does-not-exist');
        $response->assertStatus(404);
    }

    #[Test]
    public function public_meeting_show_renders_when_cache_serializes_values(): void
    {
        // Production caches (Redis) serialise the read model and rehydrate it under the
        // cache.serializable_classes allow-list. The test array driver skips that by
        // default, hiding 500s caused by an un-allow-listed (or stale, renamed) class in
        // the cached graph. Opt the array store into the same serialise-and-allow-list
        // path so the second (cache-read) request exercises unserialize() like production.
        config(['cache.stores.array.serialize' => true]);
        Cache::purge('array');

        $meeting = Meeting::factory()->create([
            'slug' => 'sunday-mornings',
            'location' => 'Main Hall',
            'who' => 'Everyone welcome',
            'page_id' => null,
        ]);

        // A confirmed upcoming event forces a CalendarEvent (with its enum + Carbon
        // casts) into the cached graph, so the cache-read request rehydrates the full
        // object tree under the allow-list rather than an empty collection.
        CalendarEvent::factory()->forMeeting($meeting)->upcoming()->create([
            'title' => 'Morning Worship',
        ]);

        // First request populates the cache; the second reads it back via unserialize().
        $this->get('/community/sunday-mornings')->assertOk();

        $this->get('/community/sunday-mornings')
            ->assertOk()
            ->assertSee('Main Hall');
    }
}
