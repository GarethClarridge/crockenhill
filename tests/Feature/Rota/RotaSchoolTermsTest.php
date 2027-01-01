<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Data\RotaDateRange;
use App\Livewire\Admin\Rota\ManageRota;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\User;
use App\Services\Rota\KentSchoolTerms;
use App\Services\Rota\RotaDateLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * School terms, holidays and bank holiday weekends on the Sunday rota (#1599).
 *
 * The dates here are a copy that stays as it is, so adding a published year breaks none of these tests.
 */
class RotaSchoolTermsTest extends TestCase
{
    use RefreshDatabase;

    private const array YEARS = [
        '2026/27' => [
            ['2026-09-01', '2026-10-23'], ['2026-11-02', '2026-12-18'], ['2027-01-04', '2027-02-12'],
            ['2027-02-22', '2027-03-25'], ['2027-04-12', '2027-05-28'], ['2027-06-07', '2027-07-21'],
        ],
        '2027/28' => [
            ['2027-09-01', '2027-10-22'], ['2027-11-01', '2027-12-17'], ['2028-01-04', '2028-02-11'],
            ['2028-02-21', '2028-03-31'], ['2028-04-18', '2028-05-26'], ['2028-06-05', '2028-07-21'],
        ],
    ];

    private const array BANK_HOLIDAYS = [
        '2026-01-01', '2026-04-03', '2026-04-06', '2026-05-04', '2026-05-25', '2026-08-31', '2026-12-25', '2026-12-28',
        '2027-01-01', '2027-03-26', '2027-03-29', '2027-05-03', '2027-05-31', '2027-08-30', '2027-12-27', '2027-12-28',
        '2028-01-03', '2028-04-14', '2028-04-17', '2028-05-01', '2028-05-29', '2028-08-28', '2028-12-25', '2028-12-26',
    ];

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->file = tempnam(sys_get_temp_dir(), 'bank-holidays');
        $this->storeBankHolidays(self::BANK_HOLIDAYS);
        config(['school-calendar.kent.years' => self::YEARS, 'school-calendar.bank_holidays.path' => $this->file]);
        $this->travelTo('2026-12-31 12:00:00');
    }

    protected function tearDown(): void
    {
        File::delete($this->file);

        parent::tearDown();
    }

    #[Test]
    #[DataProvider('moments')]
    public function this_term_is_the_one_with_the_coming_sunday_in_it(string $now, string $term): void
    {
        $this->travelTo($now);

        $this->assertSame($term, app(KentSchoolTerms::class)->current()?->key);
    }

    /** @return array<string, array{string, string}> The moment is in GMT. */
    public static function moments(): array
    {
        return [
            'in term time' => ['2026-10-07 12:00:00', 'autumn-2026'],
            'in half term' => ['2026-10-28 12:00:00', 'autumn-2026'],
            'at Christmas' => ['2026-12-25 12:00:00', 'autumn-2026'],
            'on the last Sunday of a term' => ['2026-12-27 23:59:00', 'autumn-2026'],
            'after it, though school is still closed' => ['2026-12-28 00:00:00', 'spring-2027'],
            'in the Easter holidays' => ['2027-04-01 12:00:00', 'spring-2027'],
            'in the summer holidays' => ['2027-08-20 12:00:00', 'summer-2027'],
            'the last summer Sunday is over in the UK but not in GMT' => ['2027-08-22 23:30:00', 'autumn-2027'],
        ];
    }

    #[Test]
    public function terms_run_on_from_each_other_with_every_sunday_in_one(): void
    {
        $range = RotaDateRange::term('autumn-2026');
        $seen = [];
        $sundays = [];

        for (; $range !== null; $range = $range->next()) {
            $seen[$range->key()] = $range->inWords();
            $sundays = [...$sundays, ...$range->sundays()];
        }

        $this->assertSame([
            'autumn-2026' => '30 August to 27 December 2026',
            'spring-2027' => '3 January to 4 April 2027',
            'summer-2027' => '11 April to 22 August 2027',
            'autumn-2027' => '29 August to 26 December 2027',
            'spring-2028' => '2 January to 9 April 2028',
        ], $seen);
        $this->assertSame([
            ...RotaDateRange::between('2026-08-30', '2026-12-31')->sundays(),
            ...RotaDateRange::year(2027)->sundays(),
            ...RotaDateRange::between('2028-01-01', '2028-04-09')->sundays(),
        ], $sundays);
        $this->assertSame('autumn-2027', RotaDateRange::term('spring-2028')->previous()?->key());
        $this->assertNull(RotaDateRange::term('autumn-2026')->previous());
        $this->assertSame('Spring 2027: 3 January to 4 April 2027', RotaDateRange::term('spring-2027')->title());
    }

    #[Test]
    public function an_address_keeps_a_term_apart_from_the_same_dates_typed_in(): void
    {
        $this->assertSame('spring-2027', RotaDateRange::fromKey('spring-2027')->key());
        $typed = RotaDateRange::between('2027-01-03', '2027-04-04');
        $this->assertSame('2027-01-03_2027-04-04', $typed->key());
        $this->assertSame('2027-04-05', $typed->next()?->from->toDateString());
    }

    #[Test]
    #[DataProvider('termsThatCannotBeShown')]
    public function a_term_without_published_dates_is_refused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('That term can’t be shown');

        RotaDateRange::fromKey($key);
    }

    /** @return array<string, array{string}> */
    public static function termsThatCannotBeShown(): array
    {
        return ['nobody knows when it ends' => ['summer-2028'], 'not published' => ['autumn-2028'], 'not a term' => ['winter-2027']];
    }

    #[Test]
    #[DataProvider('labels')]
    public function a_sunday_is_labelled_only_when_people_may_be_away(string $date, ?string $label, ?string $notes = null): void
    {
        $this->assertSame($label, app(RotaDateLabels::class)->for(new RotaSunday(['date' => $date, 'notes' => $notes])));
    }

    /** @return array<string, array{0: string, 1: string|null, 2?: string}> */
    public static function labels(): array
    {
        return [
            'an ordinary Sunday' => ['2027-01-10', null],
            'before the first day of the year' => ['2026-08-30', 'School holidays, bank holiday weekend'],
            'the week before half term' => ['2026-10-18', null],
            'as half term begins' => ['2026-10-25', 'Half term'],
            'as half term ends' => ['2026-11-01', 'Half term'],
            'the week after half term' => ['2026-11-08', null],
            'as Christmas holidays begin' => ['2026-12-20', 'School holidays'],
            'Christmas Friday and a substitute Monday' => ['2026-12-27', 'School holidays, bank holiday weekend'],
            'New Year’s Day on the Friday' => ['2027-01-03', 'School holidays, bank holiday weekend'],
            'Easter Day' => ['2027-03-28', 'School holidays, bank holiday weekend'],
            'after Easter' => ['2027-04-04', 'School holidays'],
            'as the Easter holidays end' => ['2027-04-11', 'School holidays'],
            'the Sunday before Good Friday 2028' => ['2028-04-09', 'School holidays'],
            'Easter Day at the end of the holidays' => ['2028-04-16', 'School holidays, bank holiday weekend'],
            'a bank holiday in term time' => ['2027-05-02', 'Bank holiday weekend'],
            'half term and a bank holiday' => ['2027-05-30', 'Half term, bank holiday weekend'],
            'as half term ends without one' => ['2027-06-06', 'Half term'],
            'summer begins' => ['2027-07-25', 'School holidays'],
            'the end of summer' => ['2027-08-29', 'School holidays, bank holiday weekend'],
            'term has begun' => ['2027-09-05', null],
            'a substitute Monday for Christmas' => ['2027-12-26', 'School holidays, bank holiday weekend'],
            'a substitute Monday for New Year' => ['2028-01-02', 'School holidays, bank holiday weekend'],
            'the last week that is known' => ['2028-07-23', 'School holidays'],
            'past what is known about schools' => ['2028-07-30', null],
            'only the bank holiday is known' => ['2028-08-27', 'Bank holiday weekend'],
            'past everything' => ['2029-04-01', null],
            'a note about something else' => ['2027-05-30', 'Half term, bank holiday weekend', 'Church weekend away'],
            'a note that says one of them' => ['2027-05-30', 'Bank holiday weekend', 'Many away: Half-Term'],
            'a note that says both' => ['2027-05-30', null, 'Half term. Bank Holiday.'],
        ];
    }

    #[Test]
    public function dates_past_what_is_known_are_said_not_to_be_marked(): void
    {
        $labels = app(RotaDateLabels::class);

        $this->assertNull($labels->limits(RotaDateRange::year(2027)));
        $this->assertSame('School holidays are only marked from 25 August 2026 to 28 July 2028.', $labels->limits(RotaDateRange::between('2028-07-01', '2028-08-01')));
        $this->assertStringContainsString('Bank holiday weekends are only marked from 1 January 2026 to 31 December 2028.', (string) $labels->limits(RotaDateRange::between('2028-12-31', '2028-12-31')));

        config(['school-calendar.kent.years' => []]);
        $this->storeBankHolidays([]);
        $labels = app(RotaDateLabels::class);
        $this->assertSame('School holidays are not marked, as no dates have been added. Bank holiday weekends are not marked, as no dates have been added.', $labels->limits(RotaDateRange::year(2027)));
        $this->assertNull($labels->for(new RotaSunday(['date' => '2027-05-30'])));
    }

    #[Test]
    public function the_page_shows_this_term_and_the_next_across_christmas(): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->signIn();
        $page = Livewire::test(ManageRota::class)->set('gaps', true);

        $page->call('nextTerm')
            ->assertSet('dates', 'spring-2027')->assertSet('chosenTerm', 'spring-2027')->assertSet('gaps', true)
            ->assertSet('chosenFrom', '2027-01-03')->assertSet('chosenTo', '2027-04-04')
            ->assertSee('Spring 2027: 3 January to 4 April 2027')
            ->call('thisTerm')->assertSet('dates', 'autumn-2026')
            ->call('nextDates')->assertSet('dates', 'spring-2027')
            ->set('chosenTerm', 'autumn-2027')->assertSet('dates', 'autumn-2027')
            ->call('thisSunday')->assertSet('dates', '')->assertSet('chosenTerm', '')->assertSet('gaps', true)
            ->assertDontSee('can’t be shown');
    }

    #[Test]
    public function a_term_that_cannot_be_shown_says_why_and_changes_nothing_else(): void
    {
        $this->travelTo('2028-02-01 12:00:00');
        $this->signIn();

        $page = Livewire::test(ManageRota::class, ['dates' => '2028'])->set('gaps', true)
            ->assertSee('Next term can’t be shown until more of Kent’s school dates are added. They run out in July 2028.')
            ->assertSee('Summer 2028 (needs the next school year’s dates)')
            ->assertSeeHtml('wire:click="thisTerm"')
            ->assertDontSeeHtml('wire:click="nextTerm"');

        foreach ([fn () => $page->call('nextTerm'), fn () => $page->set('chosenTerm', 'summer-2028')] as $ask) {
            $ask()->assertHasErrors('chosenTerm')->assertSet('dates', '2028')->assertSet('gaps', true);
        }

        $page->call('thisTerm')->assertHasNoErrors()->assertSet('dates', 'spring-2028')->assertSet('gaps', true);

        $this->travelTo('2028-08-01 12:00:00');
        Livewire::test(ManageRota::class)->assertSee('This term and next term can’t be shown')->assertDontSeeHtml('wire:click="thisTerm"');
    }

    #[Test]
    public function the_labels_are_by_the_date_on_a_phone_and_in_the_table_and_change_nothing(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-05-30')->create(['sermon_series' => 'Ruth']);
        $plan->sunday->update(['notes' => 'Church lunch']);
        RotaServicePlan::factory()->on('2027-06-13')->create();
        $this->signIn();

        $html = Livewire::test(ManageRota::class, ['dates' => 'summer-2027'])->call('addSundays')->html();

        foreach ([Str::between($html, 'data-rota-table', 'data-rota-cards'), Str::after($html, 'data-rota-cards')] as $layout) {
            $this->assertSame(1, substr_count($layout, 'Half term, bank holiday weekend'));
            $this->assertSame(1, substr_count($layout, 'Church lunch'));
        }
        $this->assertSame(20, substr_count(Str::between($html, 'data-rota-table', 'data-rota-cards'), 'wire:key="rota-row-'));
        $this->assertSame('Church lunch', $plan->sunday->refresh()->notes);
        $this->assertSame(['Ruth', false], [$plan->refresh()->sermon_series, $plan->not_held_here]);
        $this->assertDatabaseCount('rota_changes', 0);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_operator_can_refresh_the_bank_holidays(): void
    {
        $this->storeBankHolidays(['2026-01-01', '2026-12-25']);
        Http::fake(['www.gov.uk/bank-holidays.json' => Http::response([
            'england-and-wales' => ['division' => 'england-and-wales', 'events' => array_map(
                static fn (string $date): array => ['title' => 'A holiday', 'date' => $date, 'notes' => '', 'bunting' => true],
                [...self::wholeYear(2028), ...self::wholeYear(2027)],
            )],
            'scotland' => ['division' => 'scotland', 'events' => [['title' => '2nd January', 'date' => '2027-01-04', 'notes' => 'Substitute day', 'bunting' => true]]],
        ])]);

        $this->artisan('rota:refresh-bank-holidays')->expectsOutputToContain('Bank holidays stored for 2027 to 2028')->assertSuccessful();

        $stored = File::json($this->file);
        $this->assertSame([...self::wholeYear(2027), ...self::wholeYear(2028)], array_column($stored['events'], 'date'));
        $this->assertSame(['https://www.gov.uk/bank-holidays.json', '2026-12-31', '2027 to 2028'], [$stored['source'], $stored['confirmed'], $stored['covers']]);
    }

    #[Test]
    #[DataProvider('badAnswers')]
    public function a_refresh_that_fails_keeps_the_dates_already_stored(mixed $answer, int $status): void
    {
        $before = File::get($this->file);
        Http::fake(['www.gov.uk/*' => Http::response($answer, $status)]);

        $this->artisan('rota:refresh-bank-holidays')->expectsOutputToContain('the ones already stored are kept')->assertFailed();

        $this->assertSame($before, File::get($this->file));
    }

    /** @return array<string, array{mixed, int}> */
    public static function badAnswers(): array
    {
        $events = fn (array $dates): array => ['england-and-wales' => ['events' => array_map(static fn (string $date): array => ['title' => 'A holiday', 'date' => $date, 'notes' => ''], $dates)]];

        return [
            'the site is down' => ['', 503],
            'not JSON' => ['<html></html>', 200],
            'no dates' => [$events([]), 200],
            'a date that makes no sense' => [$events([...self::wholeYear(2028), '2028-02-31']), 200],
            'cut short' => [$events(array_slice(self::wholeYear(2028), 0, -2)), 200],
            'older than what is stored' => [$events([...self::wholeYear(2026), ...self::wholeYear(2027)]), 200],
            'a year left out' => [$events([...self::wholeYear(2027), ...self::wholeYear(2029)]), 200],
            'a holiday left out' => [$events([...self::wholeYear(2027), ...array_diff(self::wholeYear(2028), ['2028-05-29'])]), 200],
            'a date given twice' => [$events([...array_diff(self::wholeYear(2028), ['2028-05-29']), '2028-05-01']), 200],
        ];
    }

    #[Test]
    public function the_bank_holidays_are_not_changed_on_the_live_site(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('rota:refresh-bank-holidays')->expectsOutputToContain('Run this in a local checkout')->assertFailed();
        Http::assertNothingSent();
    }

    /** @return list<string> Eight dates, as in an ordinary year */
    private static function wholeYear(int $year): array
    {
        return array_map(static fn (string $day): string => "{$year}-{$day}", ['01-03', '04-14', '04-17', '05-01', '05-29', '08-28', '12-25', '12-26']);
    }

    private function signIn(): void
    {
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
    }

    /** @param  list<string>  $dates */
    private function storeBankHolidays(array $dates): void
    {
        File::put($this->file, json_encode(['events' => array_map(static fn (string $date): array => ['title' => 'A holiday', 'date' => $date, 'notes' => ''], $dates)], JSON_THROW_ON_ERROR));
    }
}
