<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Actions\AddRotaSundays;
use App\Actions\PlanRotaSeries;
use App\Actions\SaveRotaEntry;
use App\Data\RotaDateRange;
use App\Data\RotaSeriesRequest;
use App\Enums\RotaMaterial;
use App\Enums\SermonService;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\MoveSeries;
use App\Livewire\Admin\Rota\PlanSeries;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaOperation;
use App\Models\RotaOperationChange;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Constraints\SeeInOrder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/** Planning an ordered series of children's talks or sermons (#1603). */
class RotaSeriesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 12:00:00');
        $this->admin = User::factory()->crockenhillAdmin()->create(['name' => 'Ann Admin']);
        $this->actingAs($this->admin);
        app(AddRotaSundays::class)->execute(RotaDateRange::between('2026-12-14', '2027-02-14'));
    }

    #[Test]
    public function genesis_onward_goes_across_new_year_around_a_morning_without_a_talk_a_one_off_and_a_speaker(): void
    {
        $listed = Preacher::factory()->create(['name' => 'Pru Listed']);
        $this->morning('2026-12-27')->update(['childrens_talk_speaker' => 'Tam Talker', 'needs_cover' => ['childrens_talk'], 'leader' => 'Lee Leader']);
        $this->morning('2027-01-03')->update(['has_childrens_talk' => false]);
        $this->morning('2027-01-10')->update(['childrens_talk_subject' => 'New Year', 'childrens_talk_speaker' => 'Ollie Once']);
        $this->morning('2027-01-24')->update(['not_held_here' => true, 'not_held_reason' => '5 Churches']);
        $this->morning('2027-01-31')->update(['childrens_talk_preacher_id' => $listed->id, 'childrens_talk_speaker' => 'Pru Listed']);
        $untouched = $this->rows();

        $page = $this->plan('2026-12-20')
            ->call('fillBooks')
            ->assertSet('form.name', 'Books of the Bible')
            ->call('preview')
            ->assertHasNoErrors()
            ->tap($this->showsInOrder([
                '20 December 2026', 'Genesis',
                '27 December 2026', 'Exodus', 'Tam Talker',
                '3 January 2027', 'Passed over: No children’s talk this morning',
                '10 January 2027', 'Passed over: Already has “New Year”',
                '17 January 2027', 'Leviticus',
                '24 January 2027', 'Passed over: No service at Crockenhill · 5 Churches',
                '31 January 2027', 'Numbers', 'Pru Listed',
                '7 February 2027', 'Deuteronomy',
                '14 February 2027', 'Joshua',
                '60 with no date yet', 'The rota goes up to 14 February 2027.', 'Judges', 'Revelation',
            ]));

        $page->call('toggleSunday', '2027-01-31')
            ->tap($this->showsInOrder(['31 January 2027', 'Left out by you', '7 February 2027', 'Numbers', '14 February 2027', 'Deuteronomy', '61 with no date yet']));

        // A preview writes nothing, so cancelling leaves nothing.
        $this->assertSame($untouched, $this->rows());
        $this->assertDatabaseCount('rota_series', 0);

        $page->call('save')->assertHasNoErrors()->assertDispatched('rota-series-closed')
            ->assertDispatched('notify', type: 'success', message: 'Saved the series “Books of the Bible”');

        $placed = ['2026-12-20' => 'Genesis', '2026-12-27' => 'Exodus', '2027-01-17' => 'Leviticus', '2027-02-07' => 'Numbers', '2027-02-14' => 'Deuteronomy'];
        foreach ($placed as $date => $title) {
            $plan = $this->morning($date);
            $this->assertSame([$title, 'Books of the Bible', 2], [$plan->childrens_talk_subject, $plan->childrens_talk_series, $plan->version]);
        }
        $exodus = $this->morning('2026-12-27');
        $this->assertSame(['Tam Talker', ['childrens_talk'], 'Lee Leader'], [$exodus->childrens_talk_speaker, $exodus->needs_cover, $exodus->leader]);
        $this->assertSame(array_diff_key($untouched, $this->idsOn(array_keys($placed))), array_diff_key($this->rows(), $this->idsOn(array_keys($placed))));

        $series = RotaSeries::query()->sole();
        $this->assertSame([RotaMaterial::ChildrensTalk, SermonService::Morning, ['2027-01-31']], [$series->material, $series->service, $series->skipped_dates]);
        $this->assertSame(range(1, 66), $series->items->pluck('position')->all());
        $this->assertSame([...array_values($placed), 'Joshua'], $series->items->take(6)->map->label()->all());
        $this->assertSame(61, $series->items->whereNull('rota_service_plan_id')->count());

        Livewire::test(ManageRota::class)
            ->assertSee('In a series, with no date yet')->assertSee('Joshua, Judges, Ruth and 58 more')
            ->call('showSeries', $series->id)
            ->tap($this->showsInOrder(['data-rota-series', 'Children’s talks, morning', 'Genesis', '20 December 2026', 'Exodus', '27 December 2026', 'Deuteronomy', '14 February 2027', 'Joshua', 'No date yet', 'Revelation', 'Left out on purpose: 31 January 2027']))
            ->call('closeSeries')
            ->assertDontSeeHtml('data-rota-series>');
    }

    #[Test]
    public function each_change_is_in_its_services_history_and_all_belong_to_one_operation(): void
    {
        $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => "Saul\nDavid"])->call('preview')->call('save');

        $operation = RotaOperation::query()->sole();
        $this->assertSame(['Planned the series “Kings”', $this->admin->id, 'Ann Admin'], [$operation->description, $operation->user_id, $operation->user_name]);
        [$saul, $david] = [$this->morning('2027-01-03'), $this->morning('2027-01-10')];
        $items = RotaSeriesItem::query()->orderBy('position')->get();
        $changes = RotaOperationChange::query()->orderBy('id')->get();
        $this->assertSame([$saul->id, $david->id, null, null], $changes->pluck('rota_service_plan_id')->all());
        $this->assertSame([null, null, $items[0]->id, $items[1]->id], $changes->pluck('rota_series_item_id')->all());
        $this->assertSame([2, 2, null, null], $changes->pluck('version_after')->all());
        $this->assertEquals([
            ['childrens_talk_series' => null, 'childrens_talk_subject' => null], ['childrens_talk_series' => 'Kings', 'childrens_talk_subject' => 'David'],
        ], [$changes[1]->before, $changes[1]->after]);
        $this->assertEquals([['title' => 'David', 'rota_service_plan_id' => null], ['title' => null, 'rota_service_plan_id' => $david->id]], [$changes[3]->before, $changes[3]->after]);

        $this->assertEquals([
            ['field' => 'Children’s talk series', 'from' => null, 'to' => 'Kings'], ['field' => 'Children’s talk title', 'from' => null, 'to' => 'Saul'],
        ], $saul->latestChange?->changes);
        $this->assertTrue($saul->latestChange->operation?->is($operation));
        Livewire::test(ManageRota::class)->call('editService', $saul->id)
            ->tap($this->showsInOrder(['This is part of the series “Kings”, 1 of 2.', 'Ann Admin, 14 Dec 2026', 'Planned the series “Kings”']));
    }

    #[Test]
    public function a_short_sermon_series_takes_passages_and_refuses_one_that_is_not_a_reference(): void
    {
        $this->evening('2027-01-03')->update(['preacher_name' => 'Pat Preacher']);
        $page = $this->plan('2027-01-03', [
            'form.material' => 'sermon', 'form.service' => 'evening', 'form.name' => 'Mark',
            'form.titles' => "The beginning\r\n\r\n  Fishermen \nA busy day\nThe sower", 'form.passages' => "mk 1:1-13\n\nsomewhere in Mark\nJude 3\nMark 4",
        ])
            ->call('preview')
            ->assertHasErrors('form.passages')
            ->assertSee('There are more passages than titles.')
            ->set('form.passages', "mk 1:1-13\n\nsomewhere in Mark")
            ->call('preview')
            ->assertSee('“somewhere in Mark” for “A busy day” is not a Bible reference.')
            ->assertSet('previewing', false)
            ->set('form.passages', "mk 1:1-13\n\nMark 1:21-39\n");
        $this->assertDatabaseCount('rota_series', 0);

        $page->call('preview')->assertHasNoErrors()->tap($this->showsInOrder(['The beginning · Mark 1:1-13', 'Pat Preacher', 'Fishermen', 'A busy day · Mark 1:21-39', 'The sower']))->call('save');

        $this->assertSame([
            ['Mark', 'The beginning', 'Mark 1:1-13'], ['Mark', 'Fishermen', null], ['Mark', 'A busy day', 'Mark 1:21-39'], ['Mark', 'The sower', null],
        ], array_map(fn (string $date): array => array_values($this->evening($date)->only(['sermon_series', 'sermon_title', 'passage'])), ['2027-01-03', '2027-01-10', '2027-01-17', '2027-01-24']));
        $this->assertSame('Pat Preacher', $this->evening('2027-01-03')->preacher_name);
        $this->assertSame(0, RotaServicePlan::query()->where('service', SermonService::Morning)->whereNotNull('sermon_title')->count());
    }

    #[Test]
    public function a_talk_is_only_ever_in_the_morning(): void
    {
        $this->plan('2027-01-03', ['form.material' => 'sermon', 'form.service' => 'evening', 'form.source' => 'linked', 'form.chosen' => [$this->evening('2027-01-03')->id]])
            // A choice made for another service is dropped, not left to be refused out of sight.
            ->set('form.material', 'childrens_talk')->assertSet('form.service', 'morning')->assertSet('form.chosen', [])
            ->set('form.source', 'new')->set('form.name', 'Kings')->set('form.titles', 'Saul')
            ->call('preview')->call('save')->assertHasNoErrors();

        $this->assertSame('Saul', $this->morning('2027-01-03')->childrens_talk_subject);
        $this->assertNull($this->evening('2027-01-03')->childrens_talk_subject);
    }

    #[Test]
    public function two_series_with_one_name_and_a_service_that_only_shares_it_stay_apart(): void
    {
        $this->morning('2027-02-07')->update(['childrens_talk_series' => 'Kings', 'childrens_talk_subject' => 'Not in either']);
        $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => "Saul\nDavid"])->call('preview')->call('save');
        $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => "Hezekiah\nJosiah"])->call('preview')->call('save')->assertHasNoErrors();

        $this->assertSame([['Saul', 'David'], ['Hezekiah', 'Josiah']], RotaSeries::query()->orderBy('id')->get()->map(fn (RotaSeries $series): array => $series->items->map->label()->all())->all());
        $this->assertSame(['Hezekiah', 'Josiah'], [$this->morning('2027-01-17')->childrens_talk_subject, $this->morning('2027-01-24')->childrens_talk_subject]);
        $this->assertNull($this->morning('2027-02-07')->seriesItem(RotaMaterial::ChildrensTalk));
    }

    #[Test]
    public function chosen_talks_already_on_the_rota_become_a_series_and_the_others_do_not(): void
    {
        $this->morning('2027-01-03')->update(['childrens_talk_series' => 'Kings of Judah', 'childrens_talk_subject' => 'Saul', 'childrens_talk_speaker' => 'Tam Talker']);
        $this->morning('2027-01-10')->update(['childrens_talk_series' => 'Kings of Judah', 'childrens_talk_subject' => 'David']);
        $this->morning('2027-01-17')->update(['childrens_talk_subject' => 'Solomon']);
        $this->morning('2027-01-24')->update(['childrens_talk_series' => 'Kings of Judah']);
        $this->morning('2027-01-31')->update(['childrens_talk_subject' => 'Kept but off', 'has_childrens_talk' => false]);
        $chosen = [$this->morning('2027-01-17')->id, $this->morning('2027-01-03')->id];
        $before = array_diff_key($this->rows(), array_flip([$chosen[0]]));

        $page = $this->plan('2027-01-03', ['form.source' => 'linked'])
            ->assertSet('form.name', 'Kings of Judah')
            ->assertSee(['Saul', 'David', 'Solomon'])
            ->assertDontSee(['24 January 2027', 'Kept but off'])
            ->set('form.name', 'Kings')
            ->call('preview')->assertHasErrors('form.chosen')
            ->set('form.chosen', array_map(strval(...), $chosen))
            ->call('preview')->assertHasNoErrors()
            ->tap($this->showsInOrder(['3 January 2027', 'Saul', '17 January 2027', 'Solomon']))->assertDontSee('David');
        $this->assertDatabaseCount('rota_series_items', 0);
        $page->call('save')->assertHasNoErrors();

        $this->assertSame(['Saul', 'Solomon'], RotaSeries::query()->sole()->items->map->label()->all());
        // Only the one with no series name is changed, to give it one.
        $this->assertSame($before, array_diff_key($this->rows(), array_flip([$chosen[0]])));
        $solomon = $this->morning('2027-01-17');
        $this->assertSame(['Kings', 'Solomon', 2], [$solomon->childrens_talk_series, $solomon->childrens_talk_subject, $solomon->version]);

        // One already in a series can't be put in another, even from a page opened before.
        $this->plan('2027-01-03', ['form.source' => 'linked', 'form.name' => 'Again'])->assertDontSee('Saul')
            ->set('form.chosen', $chosen)->call('preview')->assertHasErrors('form.chosen.0');
    }

    #[Test]
    public function a_first_sunday_must_be_coming_and_on_the_rota_and_the_form_needs_titles_and_a_name(): void
    {
        $this->plan('2027-01-03')->call('preview')->assertHasErrors(['form.titles', 'form.name'])
            ->set('form.titles', " \n ")->set('form.name', 'Kings')->call('preview')->assertHasErrors('form.titles')
            ->set('form.titles', str_repeat('a', 256))->call('preview')->assertHasErrors('form.titles')
            ->set('form.titles', 'Saul')->set('form.firstSunday', '2026-12-13')->call('preview')->assertHasErrors('form.firstSunday')
            ->set('form.firstSunday', '2027-02-21')->call('preview')->assertHasErrors('form.firstSunday')
            ->set('form.firstSunday', '2027-01-03')->call('preview')->assertHasNoErrors()->assertSet('previewing', true)
            // Touching the form drops the preview, so what is saved is always what was shown.
            ->set('form.titles', 'David')->assertSet('previewing', false)
            ->call('save');

        $this->assertDatabaseCount('rota_series', 0);
    }

    #[Test]
    public function a_series_with_no_sunday_left_is_kept_waiting_and_a_week_missing_from_the_rota_is_said(): void
    {
        $this->morning('2027-02-07')->sunday->delete();
        $this->morning('2027-02-14')->update(['childrens_talk_subject' => 'One-off']);

        $this->plan('2027-01-31', ['form.name' => 'Kings', 'form.titles' => "Saul\nDavid"])->call('preview')
            ->tap($this->showsInOrder(['31 January 2027', 'Saul', '7 February 2027', 'Not on the rota yet', '14 February 2027', 'Already has “One-off”', '1 with no date yet']))
            ->call('save')->assertHasNoErrors();

        $this->assertSame([$this->morning('2027-01-31')->id, null], RotaSeriesItem::query()->orderBy('position')->pluck('rota_service_plan_id')->all());
        $this->assertSame('One-off', $this->morning('2027-02-14')->childrens_talk_subject);
    }

    /** @param array<string, mixed> $edit */
    #[Test]
    #[TestWith(['2027-01-03', ['leader' => 'Lee Leader']])]
    #[TestWith(['2027-01-10', ['has_childrens_talk' => true]], 'the Sunday passed over')]
    #[TestWith(['2027-01-17', ['childrens_talk_subject' => 'Harvest']])]
    public function an_edit_to_any_service_in_the_preview_stops_the_save_and_shows_a_new_preview(string $date, array $edit): void
    {
        $this->morning('2027-01-10')->update(['has_childrens_talk' => false]);
        $page = $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => "Saul\nDavid"])->call('preview');
        $plan = $this->morning($date);
        app(SaveRotaEntry::class)->execute($plan, $plan->version, $edit, User::factory()->crockenhillAdmin()->create());
        $rows = $this->rows();

        $page->call('save')->assertSet('changedElsewhere', true)->assertSee('Nothing was saved.')->assertNotDispatched('rota-series-closed');

        $this->assertSame($rows, $this->rows());
        foreach (['rota_series', 'rota_series_items', 'rota_operations', 'rota_operation_changes'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $page->call('save')->assertDispatched('rota-series-closed');
        $this->assertDatabaseCount('rota_series', 1);
    }

    #[Test]
    public function a_preview_left_open_past_its_first_sunday_is_not_saved_in_the_past(): void
    {
        $page = $this->plan('2026-12-20', ['form.name' => 'Kings', 'form.titles' => 'Saul'])->call('preview');
        // Still Sunday in the UK, then Monday.
        $this->travelTo('2026-12-20 23:59:00');
        $page->call('$refresh')->assertSet('previewing', true)->assertSee('20 December 2026');
        $this->travelTo('2026-12-21 00:01:00');

        $page->call('save')->assertHasErrors('form.firstSunday')->assertSet('previewing', false);

        $this->assertDatabaseCount('rota_series', 0);
    }

    #[Test]
    public function the_same_save_sent_twice_is_saved_once_even_when_nothing_gets_a_date(): void
    {
        RotaServicePlan::query()->update(['has_childrens_talk' => false]);
        $request = new RotaSeriesRequest(RotaMaterial::ChildrensTalk, SermonService::Morning, 'Kings', CarbonImmutable::parse('2027-01-03', 'UTC'), [
            new RotaSeriesItem(['material' => RotaMaterial::ChildrensTalk, 'position' => 1, 'title' => 'Saul']),
        ]);
        $send = fn (): RotaOperation => app(PlanRotaSeries::class)->execute($request, '0b7c5f3e-4b0c-4f0e-8a43-111111111111', $request->schedule()->signature, $this->admin);
        $send();

        try {
            $send();
            $this->fail('The second copy was saved.');
        } catch (RotaOperationAlreadySaved) {
            $this->assertDatabaseCount('rota_series', 1);
            $this->assertDatabaseCount('rota_series_items', 1);
        }
    }

    #[Test]
    public function a_repeated_save_from_the_page_says_it_was_already_saved(): void
    {
        $page = $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => 'Saul'])->call('preview')->call('save');

        $page->call('save')->assertDispatched('notify', type: 'warning', message: 'This series was already saved');

        $this->assertDatabaseCount('rota_series', 1);
        $this->assertSame(2, $this->morning('2027-01-03')->version);
    }

    #[Test]
    public function a_failure_part_of_the_way_through_saves_nothing(): void
    {
        $page = $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => "Saul\nDavid\nSolomon"])->call('preview');
        $rows = $this->rows();
        $saved = 0;
        RotaChange::created(function () use (&$saved): void {
            if (++$saved === 2) {
                throw new RuntimeException('The disk is full.');
            }
        });

        try {
            $page->call('save');
            $this->fail('The save went ahead.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The disk is full.', $exception->getMessage());
        }

        $this->assertSame($rows, $this->rows());
        foreach (['rota_series', 'rota_series_items', 'rota_operations', 'rota_operation_changes', 'rota_changes'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    #[Test]
    public function the_services_are_locked_in_order_before_anything_about_them_is_read(): void
    {
        $page = $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => 'Saul'])->call('preview');
        $request = $page->instance()->form->request([]);
        DB::enableQueryLog();

        app(PlanRotaSeries::class)->execute($request, $page->get('token'), $page->get('signature'), $this->admin);

        $queries = array_column(DB::getQueryLog(), 'query');
        $locked = array_find_key($queries, fn (string $query): bool => str_ends_with($query, 'for update'));
        $this->assertMatchesRegularExpression('/^select \* from `rota_service_plans` where `rota_service_plans`.`id` in .* order by `id` asc for update$/', $queries[$locked]);
        $firstWrite = array_find_key($queries, fn (string $query): bool => str_starts_with($query, 'insert'));
        $this->assertSame([], preg_grep('/^select/', array_slice($queries, $firstWrite, $locked - $firstWrite)));
    }

    #[Test]
    public function only_an_admin_can_save_one(): void
    {
        $page = $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => 'Saul'])->call('preview');
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $page->call('save')->assertForbidden();

        $this->assertDatabaseCount('rota_series', 0);
    }

    #[Test]
    public function a_signature_from_another_preview_is_refused(): void
    {
        $page = $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => 'Saul'])->call('preview');

        $this->expectException(RotaEntryChangedElsewhere::class);
        app(PlanRotaSeries::class)->execute($page->instance()->form->request(['2027-01-03']), $page->get('token'), $page->get('signature'), $this->admin);
    }

    /** @param array<string, string|bool|null> $typed */
    #[Test]
    #[TestWith([['childrensTalkTitle' => 'King Saul'], 'King Saul', true], 'reworded')]
    #[TestWith([['childrensTalkSeries' => 'Kings of Judah'], 'Saul', true], 'another name for the series')]
    #[TestWith([['childrensTalkSpeaker' => 'Tam Talker', 'leader' => 'Lee Leader'], 'Saul', true], 'other details')]
    #[TestWith([['hasChildrensTalk' => false], 'Saul', false], 'the talk switched off')]
    #[TestWith([['notHeldHere' => true], 'Saul', false], 'no service')]
    #[TestWith([['childrensTalkTitle' => 'Harvest', 'childrensTalkSeries' => ''], 'Saul', false], 'something else instead')]
    #[TestWith([['childrensTalkTitle' => ''], 'Saul', false], 'taken away')]
    public function editing_one_service_by_hand_keeps_the_series_whole_and_moves_nothing_else(array $typed, string $label, bool $stays): void
    {
        $this->plan('2027-01-03', ['form.name' => 'Kings', 'form.titles' => "Saul\nDavid"])->call('preview')->call('save');
        $saul = $this->morning('2027-01-03');
        $david = $this->morning('2027-01-10')->getAttributes();

        $page = Livewire::test(ManageRota::class)->call('editService', $saul->id);
        foreach ($typed as $field => $value) {
            $page->set("serviceForm.{$field}", $value);
        }
        $page->call('saveService')->assertHasNoErrors();

        // Where the talk can't stay, the page first asks (#1604).
        $this->assertSame($stays, $page->get('pendingEdit') === null);
        if (! $stays) {
            $this->assertSame('Saul', $this->morning('2027-01-03')->childrens_talk_subject);
            Livewire::test(MoveSeries::class, $page->get('pendingEdit'))->set('choices.childrens_talk', 'hold')->call('save');
            $page->dispatch('rota-moved');
        }

        $item = RotaSeriesItem::query()->orderBy('position')->firstOrFail();
        $this->assertSame([$stays ? $saul->id : null, $label], [$item->rota_service_plan_id, $item->label()]);
        $this->assertSame($david, $this->morning('2027-01-10')->getAttributes());
        $stays ? $page->assertDontSee('In a series, with no date yet') : $page->assertSee('In a series, with no date yet');
        if (array_key_exists('notHeldHere', $typed)) {
            $page->call('showSeries', $item->rota_series_id)->tap($this->showsInOrder(['Saul', 'No date yet', 'David', '10 January 2027']));
        }
    }

    #[Test]
    public function a_series_is_planned_from_a_coming_services_form_and_nothing_typed_there_is_lost(): void
    {
        $morning = $this->morning('2027-01-03');
        $evening = $this->evening('2027-01-03');

        $page = Livewire::test(ManageRota::class)
            ->assertDontSee('Plan a series')
            ->call('editService', $evening->id)
            ->assertSeeHtml('wire:click="planSeries(\'sermon\')"')->assertDontSeeHtml('planSeries(\'childrens_talk\')')
            ->call('editService', $morning->id)
            ->assertSeeHtml('wire:click="planSeries(\'childrens_talk\')"')
            ->set('serviceForm.leader', 'Lee Leader')
            ->call('planSeries', 'childrens_talk')
            ->assertSee('Save or cancel your changes to this service first.')
            ->assertSet('editingServiceId', $morning->id)->assertSet('serviceForm.leader', 'Lee Leader')->assertDontSeeLivewire(PlanSeries::class)
            ->set('serviceForm.leader', '')
            ->call('planSeries', 'childrens_talk')
            ->assertSet('editingServiceId', null)->assertSeeLivewire(PlanSeries::class);

        $page->dispatch('rota-series-closed')->assertDontSeeLivewire(PlanSeries::class);
        $this->travelTo('2027-01-04 12:00:00');
        $page->call('editService', $morning->id)->assertDontSee('Plan a series');
    }

    /** @param array<string, mixed> $fields */
    private function plan(string $firstSunday, array $fields = []): Testable
    {
        $page = Livewire::test(PlanSeries::class, ['plan' => $this->morning($firstSunday), 'material' => 'childrens_talk'])
            ->assertSet('form.firstSunday', $firstSunday);

        foreach ($fields as $field => $value) {
            $page->set($field, $value);
        }

        return $page;
    }

    /**
     * Livewire has no assertSeeInOrder() of its own.
     *
     * @param  list<string>  $values
     */
    private function showsInOrder(array $values): Closure
    {
        return fn (Testable $page) => $this->assertThat($values, new SeeInOrder($page->html()));
    }

    private function morning(string $date): RotaServicePlan
    {
        return RotaServicePlan::forService($date, SermonService::Morning) ?? $this->fail("No morning on {$date}.");
    }

    private function evening(string $date): RotaServicePlan
    {
        return RotaServicePlan::forService($date, SermonService::Evening) ?? $this->fail("No evening on {$date}.");
    }

    /** @return array<int, array<string, mixed>> Every service as saved, by ID */
    private function rows(): array
    {
        return RotaServicePlan::query()->orderBy('id')->get()->keyBy('id')->map->getAttributes()->all();
    }

    /**
     * @param  list<string>  $dates
     * @return array<int, int>
     */
    private function idsOn(array $dates): array
    {
        return array_flip(array_map(fn (string $date): int => $this->morning($date)->id, $dates));
    }
}
