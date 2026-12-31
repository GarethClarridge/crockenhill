<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceSource;
use App\Enums\InboundEmailStatus;
use App\Enums\ProcessingStatus;
use App\Enums\RotaRole;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\PlanSeries;
use App\Livewire\Admin\Rota\ShowRotaSunday;
use App\Models\CalendarEvent;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Models\Meeting;
use App\Models\Preacher;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\Sermon;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** One Sunday from the rota, with both its services (#1602). */
class ShowRotaSundayTest extends TestCase
{
    use RefreshDatabase;

    private const string COMING = '2027-01-03';

    private const string PAST = '2024-05-12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00', 'Europe/London'));
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
    }

    #[Test]
    public function a_visitor_and_a_member_are_refused(): void
    {
        $plan = RotaServicePlan::factory()->on(self::COMING)->create(['leader' => 'Before']);
        $page = $this->page()->call('editService', $plan->id)->set('serviceForm.leader', 'After');
        $address = route('admin.rota.show', self::COMING);

        $this->actingAs(User::factory()->create());
        $this->get($address)->assertForbidden();
        $page->call('saveService')->assertForbidden();

        auth()->logout();
        $this->get($address)->assertRedirect(route('login'));

        $this->assertSame('Before', $plan->refresh()->leader);
        $this->assertDatabaseCount('rota_changes', 0);
    }

    #[Test]
    #[DataProvider('datesWithNoPage')]
    public function a_date_that_is_not_a_sunday_on_the_rota_has_no_page(string $date): void
    {
        $this->get("/admin/rota/{$date}")->assertNotFound();
        $this->assertDatabaseCount('rota_sundays', 0);
    }

    /** @return array<string, array{string}> */
    public static function datesWithNoPage(): array
    {
        return ['no such day' => ['2027-02-30'], 'a Monday' => ['2027-01-04'], 'not a date' => ['next-sunday'], 'too far ahead' => ['2050-01-02']];
    }

    #[Test]
    public function opening_a_sunday_never_writes_anything(): void
    {
        DB::enableQueryLog();

        foreach ([self::COMING, self::PAST] as $date) {
            $this->get(route('admin.rota.show', ['date' => $date, 'service' => ['x'], 'dates' => 'rubbish', 'gaps' => ['x']]))->assertOk();
        }

        $this->assertSame([], array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $query): bool => preg_match('/^\s*(insert|update|delete)\b.*(rota|church_services|sermons)/i', $query) === 1,
        )));
        $this->assertDatabaseEmpty('rota_sundays');
        $this->assertDatabaseEmpty('church_services');
        $this->page()
            ->assertSee(['not on the rota yet', 'There is no service record yet', 'Awaited'])
            ->assertDontSee('Nothing.');
        $this->page(self::PAST)
            ->assertSee(['Nothing now, as this Sunday has passed.', 'Nothing was planned here.', 'None received'])
            ->assertDontSee(['Awaited', 'not on the rota yet']);
    }

    #[Test]
    public function a_service_page_links_straight_to_its_own_sunday_and_service(): void
    {
        $evening = $this->service(self::PAST, 'evening');
        $link = e(route('admin.rota.show', ['date' => self::PAST, 'service' => 'evening']));

        Livewire::test(ShowChurchService::class, ['churchService' => $evening])->assertSeeHtml("href=\"{$link}\"");

        RotaServicePlan::factory()->on(self::PAST)->evening()->create(['leader' => 'Lee Leader']);
        Livewire::test(ShowChurchService::class, ['churchService' => $evening])->assertSeeHtml("href=\"{$link}\"")->assertSee('Lee Leader');

        // Neither of these can be on the rota.
        foreach ([$this->service(self::PAST, 'other'), $this->service('2024-12-25', 'morning')] as $service) {
            Livewire::test(ShowChurchService::class, ['churchService' => $service])->assertDontSee('Open this Sunday');
        }
    }

    #[Test]
    public function both_services_show_in_order_with_usual_duties_and_slots_that_are_off(): void
    {
        $morning = RotaServicePlan::factory()->on(self::COMING)->create([
            'leader' => 'Lee Leader', 'preacher_name' => 'Pat Preacher', 'has_childrens_talk' => false, 'childrens_talk_speaker' => 'Kept Hidden',
        ]);
        $morning->sunday->update(['notes' => 'New Year service']);
        RotaServicePlan::factory()->on(self::COMING)->evening()->create([
            'leader' => 'Eve Leader', 'preacher_name' => 'Ed Preacher', 'reader' => 'Robin Reader', 'communion' => true, 'communion_leader' => 'Lou Table',
        ]);

        $this->page()
            ->assertSeeInOrder([
                'Nothing. Every service at Crockenhill has a leader', 'New Year service',
                'Morning', 'Lee Leader', 'None this morning', 'Lee Leader (leading the service)', 'Pat Preacher',
                'Evening', 'Eve Leader', 'Robin Reader', 'Ed Preacher', 'Lou Table', 'Lou Table (leading communion)',
            ])
            ->assertDontSee('Kept Hidden');

        // The dense table still leaves out who does what as usual.
        Livewire::test(ManageRota::class)->assertDontSee('(leading the service)');
    }

    #[Test]
    public function only_a_missing_leader_or_preacher_and_cover_that_was_asked_for_need_arranging(): void
    {
        $morning = RotaServicePlan::factory()->on(self::COMING)->create(['leader' => 'Lee Leader', 'reader' => 'Robin Reader', 'needs_cover' => [RotaRole::Reader->value]]);
        $evening = RotaServicePlan::factory()->on(self::COMING)->evening()->create(['not_held_here' => true, 'not_held_reason' => '5 Churches']);

        $page = $this->page()
            ->assertSeeInOrder(['Morning:', 'Bible reader (needs cover), Preacher (nobody yet)', 'Edit the morning'])
            ->assertSee('No service at Crockenhill · 5 Churches')
            ->assertDontSee(['Evening:', 'Edit the evening', 'Mission slot (', 'Children’s talk (']);

        $page->call('editService', $morning->id)
            ->set('serviceForm.visitingPreacher', 'Vic Visitor')
            ->set('serviceForm.needsCover', [])
            ->call('saveService')
            ->assertHasNoErrors()
            ->assertSee('Nothing. Every service at Crockenhill has a leader')
            ->assertDontSee('Edit the morning');
        $this->assertSame(['Vic Visitor', 2], [$morning->refresh()->preacher_name, $morning->version]);

        $morning->update(['not_held_here' => true]);
        $page->call('$refresh')->assertSee('Nothing. There is no service at Crockenhill this Sunday.');

        $evening->delete();
        $page->call('$refresh')->assertSee('not on the rota yet, so nobody is down for it')->assertDontSee('Nothing.');
    }

    #[Test]
    public function a_change_made_elsewhere_is_never_overwritten(): void
    {
        $plan = RotaServicePlan::factory()->on(self::COMING)->create(['leader' => 'Before']);
        $first = $this->page()->call('editService', $plan->id)->set('serviceForm.leader', 'Mine');
        Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.leader', 'Theirs')->call('saveService');

        $first->call('saveService')->assertSet('changedElsewhere', true)->call('reopen')->assertSet('serviceForm.leader', 'Theirs');
        $this->assertSame('Theirs', $plan->refresh()->leader);
    }

    #[Test]
    public function an_order_is_received_only_when_something_other_than_a_recording_gives_one(): void
    {
        $service = $this->service(self::COMING, 'morning');
        $this->assertRecord('Awaited', 'None yet');

        ChurchServiceItem::factory()->livestream()->for($service)->create();
        $this->assertRecord('Awaited', 'None yet');

        ChurchServiceItem::factory()->for($service)->create(['source' => ChurchServiceItemSource::Email]);
        $this->assertRecord('Received (Email)', 'None yet');

        $page = $this->page()->assertSeeHtml('href="'.route('admin.services.show', $service).'"');
        $this->assertStringContainsString('Awaited', $this->record($page, 'evening'));
    }

    #[Test]
    public function an_order_nobody_has_checked_is_not_called_awaited(): void
    {
        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending,
            'processing_metadata' => ['parsing' => ['resolved_date' => self::COMING, 'resolved_service' => 'morning']],
        ]);
        $this->assertRecord('Received, but waiting to be checked', 'None yet');

        InboundEmail::query()->delete();
        $record = ChurchServiceSourceRecord::factory()->for($this->service(self::COMING, 'morning'))->create(['source' => ChurchServiceSource::Email]);
        $this->assertRecord('Awaited', 'None yet');

        ChurchServiceItemAssertion::factory()->create(['source_record_id' => $record->id]);
        $this->assertRecord('Received, but waiting to be checked', 'None yet');
    }

    #[Test]
    public function a_recording_alone_is_shown_apart_from_the_order_and_beside_what_was_planned(): void
    {
        RotaServicePlan::factory()->on(self::PAST)->create([
            'leader' => 'Lee Leader', 'preacher_id' => Preacher::factory()->create(['name' => 'Pat Planned'])->id, 'passage' => 'John 3:16-21',
        ]);
        $sermon = Sermon::factory()->create([
            'date' => self::PAST, 'service' => 'morning', 'title' => 'A Better Hope', 'reference' => 'John 3',
            'preacher_id' => Preacher::factory()->create(['name' => 'Sam Stand-in'])->id,
        ]);

        $record = $this->record($page = $this->page(self::PAST));
        foreach (['Order of service None received', 'Recording A Better Hope', 'Preacher Sam Stand-in Different from the plan', 'There is no service record.'] as $expected) {
            $this->assertStringContainsString($expected, $record);
        }
        $this->assertStringNotContainsString('Pat Planned', $record);
        $this->assertSame(1, substr_count($record, 'Different from the plan'));
        $page->assertSee('Pat Planned')->assertSeeHtml('href="'.route('admin.sermons.edit', $sermon).'"');
        $this->assertStringContainsString('Recording None', $this->record($page, 'evening'));
        $this->assertDatabaseEmpty('church_services');
    }

    #[Test]
    public function an_upload_counts_only_for_its_own_service(): void
    {
        MediaProcessingLog::factory()->livestream()->create(['church_service_id' => null, 'extracted_date' => null, 'extracted_service' => null, 'status' => ProcessingStatus::Processing]);
        $this->assertStringContainsString('Recording None', $this->record($this->page(self::PAST)));

        MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $this->service(self::PAST, 'morning')->id, 'status' => ProcessingStatus::Processing]);
        $page = $this->page(self::PAST);
        $this->assertStringContainsString('Recording 1 uploaded', $this->record($page));
        $this->assertStringContainsString('Recording None', $this->record($page, 'evening'));
    }

    #[Test]
    public function an_other_service_is_named_and_never_matched(): void
    {
        $other = $this->service(self::COMING, 'other');
        ChurchServiceItem::factory()->for($other)->create(['source' => ChurchServiceItemSource::Email]);

        $page = $this->page()->assertSee('recorded on this date as “Other”')->assertSeeHtml('href="'.route('admin.services.show', $other).'"');

        foreach (['morning', 'evening'] as $time) {
            $this->assertStringContainsString('Order of service Awaited', $this->record($page, $time));
        }
    }

    #[Test]
    public function the_calendar_warns_only_when_it_is_clear(): void
    {
        RotaServicePlan::factory()->on(self::COMING)->create();
        $this->page()->assertSee('The church calendar does not clearly show this service.')->assertDontSee('The calendar has');

        CalendarEvent::factory()->create([
            'meeting_slug' => Meeting::factory()->create(['slug' => 'sunday-mornings'])->slug, 'title' => 'Morning service', 'location' => 'Another Church',
            'start_datetime' => self::COMING.' 10:30:00', 'end_datetime' => self::COMING.' 11:45:00',
        ]);
        $this->page()->assertSee('The calendar has this service at Another Church.')->assertDontSee('does not clearly show');
    }

    #[Test]
    public function a_series_can_be_planned_and_opened_from_a_service_here(): void
    {
        $plan = RotaServicePlan::factory()->on(self::COMING)->create();
        $page = $this->page()->call('editService', $plan->id)->assertSee('Plan a series')
            ->call('planSeries', 'sermon')->assertHasNoErrors()->assertSet('editingServiceId', null)->assertSet('planningPlanId', $plan->id)
            ->assertSeeLivewire(PlanSeries::class);

        $item = RotaSeriesItem::factory()->create(['rota_service_plan_id' => $plan->id, 'title' => null, 'passage' => null]);
        $page->call('editService', $plan->id)->assertSee('This is part of the series')
            ->call('showSeries', $item->rota_series_id)->assertSeeHtml('data-rota-series')
            ->call('closeSeries')->assertSet('openSeriesId', null);
    }

    #[Test]
    public function school_holidays_are_named_as_on_the_rota(): void
    {
        RotaServicePlan::factory()->on(self::COMING)->create();
        RotaServicePlan::factory()->on('2027-01-10')->create();

        $this->page()->assertSeeHtml('data-rota-date-label')->assertSee('School holidays');
        $this->page('2027-01-10')->assertDontSeeHtml('data-rota-date-label');
    }

    #[Test]
    public function a_service_held_elsewhere_waits_for_nothing(): void
    {
        RotaServicePlan::factory()->on(self::COMING)->create(['not_held_here' => true, 'leader' => 'Not Needed']);

        $this->page()->assertDontSee(['Not Needed', 'does not clearly show', 'Morning:'])->assertDontSeeHtml('data-rota-record="morning"');

        $this->service(self::COMING, 'morning');
        $this->assertRecord('None received', 'None yet');
    }

    #[Test]
    public function today_is_the_day_in_the_uk(): void
    {
        RotaServicePlan::factory()->on('2027-06-27')->create();

        $this->travelTo(CarbonImmutable::parse('2027-06-27 23:30', 'Europe/London'));
        $this->page('2027-06-27')->assertSee('Leader (nobody yet), Preacher (nobody yet)');

        // Still Sunday in UTC.
        $this->travelTo(CarbonImmutable::parse('2027-06-28 00:30', 'Europe/London'));
        $this->page('2027-06-27')->assertSee('this Sunday has passed')->assertDontSee('nobody yet)');
    }

    #[Test]
    public function the_way_back_keeps_the_dates_the_filter_and_the_place(): void
    {
        $plan = RotaServicePlan::factory()->on(self::COMING)->create(['leader' => 'Lee Leader']);
        $back = fn (array $query): string => (string) Livewire::withQueryParams($query)->test(ShowRotaSunday::class, ['date' => self::COMING])->viewData('rotaUrl');
        $rota = fn (array $query): string => route('admin.rota.index', $query);

        $this->assertSame($rota(['sunday' => self::COMING]), $back([]));
        $this->assertSame($rota(['dates' => '2027', 'gaps' => 'true', 'sunday' => self::COMING]), $back(['dates' => '2027', 'gaps' => 'true']));
        $this->assertSame($rota(['dates' => '2026-12-01_2027-01-31', 'sunday' => self::COMING]), $back(['dates' => '2026-12-01_2027-01-31']));
        // From dates that don't have it, or none that make sense, to some that do.
        $this->assertSame($rota(['dates' => '2027', 'sunday' => self::COMING]), $back(['dates' => '2025']));
        $this->assertSame($rota(['sunday' => self::COMING]), $back(['dates' => 'rubbish']));

        // The rota's own dates give the page its way back.
        Livewire::withQueryParams(['dates' => '2027', 'gaps' => 'true'])->test(ManageRota::class)
            ->assertSeeHtml('href="'.e(route('admin.rota.show', ['date' => self::COMING, 'dates' => '2027', 'gaps' => 'true'])).'"');

        // Filled in the meantime, it would be hidden by the filter.
        $plan->update(['preacher_name' => 'Pat Preacher']);
        Livewire::withQueryParams(['gaps' => 'true'])->test(ManageRota::class)->assertDontSee('Lee Leader');
        Livewire::withQueryParams(['gaps' => 'true', 'sunday' => self::COMING])->test(ManageRota::class)
            ->assertSet('revealedSundays', [$plan->rota_sunday_id])
            ->assertSee('Lee Leader');
    }

    #[Test]
    public function the_rota_can_show_a_past_sunday_the_filter_leaves_out(): void
    {
        $plan = RotaServicePlan::factory()->on(self::PAST)->create(['leader' => 'Old Leader']);
        $query = ['dates' => '2024', 'gaps' => 'true'];

        Livewire::withQueryParams($query)->test(ManageRota::class)->assertDontSee('Old Leader');
        Livewire::withQueryParams([...$query, 'sunday' => self::PAST])->test(ManageRota::class)
            ->assertSee('Old Leader')
            ->set('gaps', false)
            ->assertSet('revealedSundays', []);

        foreach (['2024-02-30', 'x', '2024-05-19'] as $sunday) {
            Livewire::withQueryParams([...$query, 'sunday' => $sunday])->test(ManageRota::class)->assertSet('revealedSundays', []);
        }
        $this->assertSame([$plan->rota_sunday_id], RotaSunday::query()->pluck('id')->all());
    }

    /** @return Testable<ShowRotaSunday> */
    private function page(string $date = self::COMING): Testable
    {
        return Livewire::test(ShowRotaSunday::class, ['date' => $date]);
    }

    private function service(string $date, string $service): ChurchService
    {
        return ChurchService::factory()->create(['date' => $date, 'service' => $service]);
    }

    private function assertRecord(string $order, string $recording): void
    {
        $this->assertStringContainsString("Order of service {$order} Recording {$recording}", $this->record($this->page()));
    }

    /**
     * What the page says has arrived for one service, as words.
     *
     * @param  Testable<ShowRotaSunday>  $page
     */
    private function record(Testable $page, string $service = 'morning'): string
    {
        preg_match('/data-rota-record="'.$service.'">(.*?)<\/section>/s', (string) $page->html(), $found);

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($found[1] ?? ''))));
    }
}
