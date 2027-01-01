<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Admin\CalendarEvents\ListCalendarEvents;
use App\Livewire\Church\Songs\BrowseSongs;
use App\Models\CalendarEvent;
use App\Models\ChurchService;
use App\Models\Meeting;
use App\Models\Page;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\Song;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Lists opened with something in the address that no list can use.
 */
class UnusableAddressValuesTest extends TestCase
{
    use RefreshDatabase;

    private const string EMOJI = '%F0%9F%99%8F';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->crockenhillAdmin()->create(['name' => 'Zebra User']));
    }

    /**
     * Each list has a row, because an empty one never works out which rows to skip.
     *
     * @param  callable(): mixed  $createRow
     */
    #[Test]
    #[DataProvider('lists')]
    public function a_page_number_no_list_could_reach_opens_the_first_page(string $address, string $search, callable $createRow, string $row): void
    {
        $createRow();

        $this->get($address.'page=9223372036854775807')->assertOk()->assertSee($row);
    }

    #[Test]
    #[DataProvider('lists')]
    public function an_emoji_or_broken_text_in_the_search_finds_nothing(string $address, string $search, callable $createRow, string $row): void
    {
        $createRow();

        foreach ([self::EMOJI, 'Zebra'.self::EMOJI, '%FF', 'Zebra%FF', 'Zebra%C3'] as $words) {
            $this->get($address.$search.'='.$words)->assertOk()->assertDontSee($row);
        }

        $this->get($address.$search.'=Zebra')->assertOk()->assertSee($row);
    }

    /** @return iterable<string, array{string, string, callable(): mixed, string}> */
    public static function lists(): iterable
    {
        yield 'Talks' => ['/christ/talks?', 'q', fn () => Sermon::factory()->create(['title' => 'Zebra Row']), 'Zebra Row'];
        yield 'Songs' => ['/church/songs?range=all&', 'q', fn () => Song::factory()->create(['title' => 'Zebra Row']), 'Zebra Row'];
        yield 'Talks for apps' => ['/api/sermons?', 'search', fn () => Sermon::factory()->create(['title' => 'Zebra Row']), 'Zebra Row'];
        yield 'admin songs' => ['/admin/services/songs?', 'search', fn () => Song::factory()->create(['title' => 'Zebra Row']), 'Zebra Row'];
        // Far ahead, so it is not also the service shown above the list whatever the search is.
        yield 'admin services' => ['/admin/services?', 'search', fn () => ChurchService::factory()->create(['original_filename' => 'Zebra Row', 'date' => '2099-01-04']), 'Zebra Row'];
        yield 'admin sermons' => ['/admin/sermons?last12Months=0&', 'search', fn () => Sermon::factory()->create(['title' => 'Zebra Row']), 'Zebra Row'];
        yield 'admin pages' => ['/admin/pages?', 'search', fn () => Page::factory()->create(['heading' => 'Zebra Row', 'navigation' => false]), 'Zebra Row'];
        yield 'admin meetings' => ['/admin/meetings?', 'search', fn () => Meeting::factory()->create(['who' => 'Zebra Row', 'slug' => 'striped-row']), 'striped-row'];
        yield 'admin users' => ['/admin/member-list?', 'search', fn () => User::factory()->create(['name' => 'Zebra Row', 'email_verified_at' => null]), 'Zebra Row'];
        yield 'admin calendar events' => ['/admin/calendar-events?', 'search', fn () => CalendarEvent::factory()->create(['title' => 'Zebra Row']), 'Zebra Row'];
        yield 'admin preachers' => ['/admin/preachers?', 'search', fn () => Preacher::factory()->create(['name' => 'Zebra Row']), 'Zebra Row'];
    }

    #[Test]
    #[DataProvider('ordinaryAddresses')]
    public function an_ordinary_address_reaches_the_page_as_it_was_typed(string $query, mixed $expected): void
    {
        $this->get('/christ/talks?'.$query)->assertOk();

        $this->assertSame($expected, request()->query());
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function ordinaryAddresses(): iterable
    {
        yield 'page' => ['page=2', ['page' => '2']];
        yield 'page of nonsense' => ['page=two', ['page' => 'two']];
        yield 'accents and punctuation' => ['q='.rawurlencode('Señor – “Café” 主 100%'), ['q' => 'Señor – “Café” 主 100%']];
        yield 'emoji' => ['q='.self::EMOJI, ['q' => '🙏']];
        yield 'list' => ['tags[]=a&tags[]=b', ['tags' => ['a', 'b']]];
        yield 'long number elsewhere' => ['ref=9223372036854775807', ['ref' => '9223372036854775807']];
    }

    #[Test]
    public function typing_an_emoji_into_the_song_search_finds_nothing(): void
    {
        Song::factory()->create(['title' => 'Zebra Row']);

        Livewire::test(BrowseSongs::class)
            ->set('range', 'all')
            ->set('search', 'Zebra 🙏')
            ->assertOk()
            ->assertDontSee('Zebra Row')
            ->set('search', 'Zebra')
            ->assertSee('Zebra Row');
    }

    #[Test]
    public function a_calendar_event_can_still_be_found_by_its_emoji(): void
    {
        CalendarEvent::factory()->create(['title' => 'Carols 🎄 tonight']);
        CalendarEvent::factory()->create(['title' => 'Zebra Row']);

        Livewire::test(ListCalendarEvents::class)
            ->set('search', '🎄')
            ->assertSee('Carols 🎄 tonight')
            ->assertDontSee('Zebra Row');
    }
}
