<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\ChurchServices;

use App\Enums\SongFamiliarity;
use App\Livewire\Admin\ChurchServices\ListSongs;
use App\Livewire\Admin\ChurchServices\ShowSong;
use App\Livewire\Church\Songs\BrowseSongs;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\Song;
use App\Models\SongUsageReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SongFamiliarityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->actingAs(User::factory()->admin()->create());
    }

    /** @param  list<string>  $dates */
    #[Test]
    #[DataProvider('datedUses')]
    public function it_rates_a_song_from_the_dates_it_was_used(array $dates, SongFamiliarity $expected): void
    {
        $song = Song::factory()->create();

        foreach ($dates as $date) {
            $this->recordUse($song, $date);
        }

        $this->assertRated($expected, $song);
    }

    /** @return array<string, array{list<string>, SongFamiliarity}> */
    public static function datedUses(): array
    {
        $threeRecent = ['2026-01-04', '2026-02-01', '2026-03-01'];

        return [
            'never used' => [[], SongFamiliarity::NoRecordedUse],
            'three recent uses' => [$threeRecent, SongFamiliarity::Occasional],
            'fourth use on the first day of the two years' => [[...$threeRecent, '2024-06-15'], SongFamiliarity::Familiar],
            'fourth use the day before the two years' => [[...$threeRecent, '2024-06-14'], SongFamiliarity::Occasional],
            'fourth use today' => [[...$threeRecent, '2026-06-15'], SongFamiliarity::Familiar],
            'fourth use planned for tomorrow' => [[...$threeRecent, '2026-06-16'], SongFamiliarity::Occasional],
            'one use on the first day of the five years' => [['2021-06-15'], SongFamiliarity::Occasional],
            'one use the day before the five years' => [['2021-06-14'], SongFamiliarity::NoRecordedUse],
            'only a future plan' => [['2026-06-16'], SongFamiliarity::NoRecordedUse],
        ];
    }

    #[Test]
    public function no_recorded_use_is_not_shown_as_a_warning(): void
    {
        $this->assertSame('default', SongFamiliarity::NoRecordedUse->badgeVariant());
    }

    #[Test]
    public function a_song_repeated_in_one_service_counts_once(): void
    {
        $song = Song::factory()->create();
        $this->recordUse($song, '2026-01-04');
        $this->recordUse($song, '2026-02-01');
        $repeated = $this->recordUse($song, '2026-03-01');
        ChurchServiceItem::factory()->song()->create([
            'church_service_id' => $repeated->church_service_id,
            'song_id' => $song->id,
        ]);

        $this->assertRated(SongFamiliarity::Occasional, $song);
    }

    #[Test]
    public function an_item_removed_from_its_service_does_not_count(): void
    {
        $song = Song::factory()->create();
        $this->recordUse($song, '2026-01-04')->delete();

        $this->assertRated(SongFamiliarity::NoRecordedUse, $song);
    }

    #[Test]
    public function an_unresolved_historical_report_counts_and_a_resolved_one_does_not_count_twice(): void
    {
        $song = Song::factory()->create();
        $this->recordUse($song, '2026-01-04');
        $item = $this->recordUse($song, '2026-02-01');
        SongUsageReport::factory()->create([
            'song_id' => $song->id,
            'used_on' => '2026-02-01',
            'resolved_church_service_item_id' => $item->id,
        ]);
        SongUsageReport::factory()->quarantined()->create(['song_id' => $song->id, 'used_on' => '2026-03-01']);

        $this->assertRated(SongFamiliarity::Occasional, $song);

        SongUsageReport::factory()->create(['song_id' => $song->id, 'used_on' => '2026-04-05']);

        $this->assertRated(SongFamiliarity::Familiar, $song);
    }

    #[Test]
    public function the_thresholds_come_from_config(): void
    {
        config([
            'service-tracking.familiarity.familiar_min_occurrences' => 2,
            'service-tracking.familiarity.familiar_within_years' => 3,
            'service-tracking.familiarity.known_within_years' => 10,
        ]);
        $familiar = Song::factory()->create();
        $this->recordUse($familiar, '2023-06-18');
        $this->recordUse($familiar, '2023-06-25');
        $occasional = Song::factory()->create();
        $this->recordUse($occasional, '2016-06-19');

        $this->assertRated(SongFamiliarity::Familiar, $familiar);
        $this->assertRated(SongFamiliarity::Occasional, $occasional);
        $this->assertSame('At least 2 recorded uses in the last 3 years.', SongFamiliarity::Familiar->description());
    }

    #[Test]
    public function the_filter_pages_through_only_the_chosen_songs(): void
    {
        $occasional = Song::factory()->count(21)->create();
        $occasional->each(fn (Song $song) => SongUsageReport::factory()->create(['song_id' => $song->id, 'used_on' => '2026-01-04']));
        Song::factory()->count(3)->create();

        $list = Livewire::test(ListSongs::class)
            ->call('gotoPage', 2)
            ->set('familiarityFilter', SongFamiliarity::Occasional->value)
            ->assertSet('paginators.page', 1)
            ->assertSet('hasFilters', true)
            ->assertViewHas('songs', fn (LengthAwarePaginator $songs): bool => $songs->total() === 21 && $songs->count() === 20);
        $firstPage = $list->viewData('songs')->pluck('id');

        $list->call('gotoPage', 2);
        $this->assertEqualsCanonicalizing(
            $occasional->pluck('id')->all(),
            $firstPage->concat($list->viewData('songs')->pluck('id'))->all()
        );

        $list->call('resetFilters')
            ->assertSet('familiarityFilter', '')
            ->assertViewHas('songs', fn (LengthAwarePaginator $songs): bool => $songs->total() === 24);
    }

    #[Test]
    public function the_date_filter_does_not_change_the_rating(): void
    {
        $song = Song::factory()->create();
        $this->recordUse($song, '2026-01-04');

        Livewire::withQueryParams(['familiarityFilter' => 'occasional', 'dateFrom' => '2026-05-01'])
            ->test(ListSongs::class)
            ->assertSee($song->title);
    }

    #[Test]
    public function the_members_catalogue_does_not_show_the_rating(): void
    {
        $song = Song::factory()->create();
        $this->recordUse($song, '2026-01-04');

        Livewire::test(BrowseSongs::class)
            ->assertDontSee(SongFamiliarity::Occasional->label())
            ->assertDontSee(SongFamiliarity::NoRecordedUse->label());

        $this->get(route('church.songs.show', $song))
            ->assertOk()
            ->assertDontSee(SongFamiliarity::Occasional->label());
    }

    /** The list badge, each list filter and the detail page must all agree. */
    private function assertRated(SongFamiliarity $expected, Song $song): void
    {
        foreach (SongFamiliarity::cases() as $familiarity) {
            $list = Livewire::test(ListSongs::class)
                ->set('search', $song->title)
                ->set('familiarityFilter', $familiarity->value);

            if ($familiarity === $expected) {
                $list->assertSeeHtml(route('admin.services.songs.show', $song))
                    ->assertSeeHtml('title="'.$expected->description().'"');
            } else {
                $list->assertDontSeeHtml(route('admin.services.songs.show', $song));
            }
        }

        Livewire::test(ShowSong::class, ['song' => $song])
            ->assertSee($expected->label())
            ->assertSee($expected->description());
    }

    private function recordUse(Song $song, string $date): ChurchServiceItem
    {
        return ChurchServiceItem::factory()->song()->create([
            'church_service_id' => ChurchService::factory()->create(['date' => $date])->id,
            'song_id' => $song->id,
        ]);
    }
}
