<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Actions\AddRotaSundays;
use App\Actions\MoveRotaSeries;
use App\Actions\SaveRotaEntry;
use App\Actions\UndoRotaMove;
use App\Data\RotaDateRange;
use App\Data\RotaMoveRequest;
use App\Data\RotaUndo;
use App\Enums\RotaMaterial;
use App\Enums\RotaOperationKind;
use App\Enums\SermonService;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\MoveSeries;
use App\Livewire\Admin\Rota\ShowRotaSunday;
use App\Livewire\Admin\Rota\UndoMove;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\Sermon;
use App\Models\User;
use App\Queries\RecordedRotaDates;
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

/** Moving the rest of a series around a one-off, and undoing it (#1604). */
class RotaSeriesMoveTest extends TestCase
{
    use RefreshDatabase;

    private const array BOOKS = ['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy'];

    private const array SPECIAL = ['childrensTalkSeries' => '', 'childrensTalkTitle' => 'Mission special'];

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
    public function a_one_off_shifts_the_rest_once_across_new_year_then_a_second_does_and_removing_one_brings_them_back(): void
    {
        $this->series('2026-12-20');
        $others = $this->otherRows();

        $this->edit('2027-01-03', self::SPECIAL)->call('saveService')->assertHasNoErrors();
        // Nothing is saved until the preview is confirmed.
        $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy', null, null]);

        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))
            ->assertSet('choices.childrens_talk', 'move_on')
            ->tap($this->showsInOrder([
                '“Leviticus” from the series “Books” was planned here.', '4 Sundays change.',
                '3 January 2027', 'Leviticus', 'Mission special',
                '10 January 2027', 'Numbers', 'Leviticus',
                '17 January 2027', 'Deuteronomy', 'Numbers',
                '24 January 2027', 'Nothing planned', 'Deuteronomy',
            ]))
            ->call('save')->assertDispatched('rota-moved');
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Leviticus', 'Numbers', 'Deuteronomy', null]);
        $this->assertSame(['Books', null], [$this->morning('2027-01-10')->childrens_talk_series, $this->morning('2027-01-03')->childrens_talk_series]);

        $this->mover($this->edit('2027-01-17', ['childrensTalkSeries' => '', 'childrensTalkTitle' => 'Harvest'])->call('saveService'))->call('save')->assertHasNoErrors();
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Leviticus', 'Harvest', 'Numbers', 'Deuteronomy']);

        // The other one-off is passed over on the way back.
        $this->mover($this->edit('2027-01-03', ['childrensTalkTitle' => ''])->call('saveService'))
            ->assertSet('choices.childrens_talk', 'bring_forward')
            ->tap($this->showsInOrder(['3 January 2027', 'Leviticus', '10 January 2027', 'Numbers', '17 January 2027', 'Already has “Harvest”', '24 January 2027', 'Deuteronomy', '31 January 2027', 'Nothing planned']))
            ->call('save')->assertHasNoErrors();
        $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Harvest', 'Deuteronomy', null]);

        $this->assertSame($others, $this->otherRows());
        $this->assertSame(self::BOOKS, $this->labels());
    }

    #[Test]
    public function later_dates_can_stay_and_the_one_held_is_given_a_date_in_its_place_afterwards(): void
    {
        $series = $this->series('2026-12-20');

        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))
            ->set('choices.childrens_talk', 'hold')
            ->tap($this->showsInOrder(['1 Sunday changes.', '1 has no date.', 'Kept in the series', 'Leviticus']))
            ->assertDontSee('10 January 2027')
            ->call('save');
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Numbers', 'Deuteronomy', null, null]);
        $this->assertSame(['Leviticus', 'Books', null], array_values($this->item('Leviticus')->only(['title', 'series_name', 'rota_service_plan_id'])));

        $page = Livewire::test(ManageRota::class)->assertSee('Find dates')->call('giveDates', $series->id);
        $this->mover($page)
            ->tap($this->showsInOrder(['10 January 2027', 'Numbers', 'Leviticus', '17 January 2027', 'Deuteronomy', 'Numbers', '24 January 2027', 'Deuteronomy']))
            ->call('save')->assertHasNoErrors();
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Leviticus', 'Numbers', 'Deuteronomy', null]);
        $this->assertSame(self::BOOKS, $this->labels());
    }

    #[Test]
    public function one_taken_out_of_the_series_leaves_the_rest_and_is_not_counted_or_lost(): void
    {
        $series = $this->series('2026-12-20');

        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))->set('choices.childrens_talk', 'remove')->call('save');

        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Numbers', 'Deuteronomy', null, null]);
        $this->assertSame(['Genesis', 'Exodus', 'Numbers', 'Deuteronomy'], $this->labels());
        $this->assertSame('Leviticus', RotaSeriesItem::query()->whereNotNull('removed_at')->sole()->label());
        Livewire::test(ManageRota::class)
            ->assertDontSee('In a series, with no date yet')
            ->call('editService', $this->morning('2027-01-10')->id)->assertSee('3 of 4')
            ->call('showSeries', $series->id)->assertDontSee('Leviticus</span>', false);
    }

    #[Test]
    public function switching_the_talk_off_asks_too_and_each_answer_treats_the_words_there_rightly(): void
    {
        $this->series('2026-12-20');
        $off = fn (string $choice): Testable => $this->mover($this->edit('2027-01-03', ['hasChildrensTalk' => false])->call('saveService'))->set('choices.childrens_talk', $choice)->call('save')->assertHasNoErrors();

        $off('move_on');
        $this->assertTalks(['Genesis', 'Exodus', null, 'Leviticus', 'Numbers', 'Deuteronomy', null]);
        $this->assertFalse($this->morning('2027-01-03')->has_childrens_talk);
        $this->undoLast();

        $off('hold');
        $this->assertTalks(['Genesis', 'Exodus', null, 'Numbers', 'Deuteronomy', null, null]);
        $this->undoLast();
        $this->assertTrue($this->morning('2027-01-03')->has_childrens_talk);

        // Kept but not used, as the form says of anything switched off.
        $off('remove');
        $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy', null, null]);
        $this->assertNull($this->morning('2027-01-03')->seriesItem(RotaMaterial::ChildrensTalk));
        $this->undoLast();
        $this->assertSame(self::BOOKS, $this->labels());
    }

    #[Test]
    public function a_morning_not_held_here_asks_about_its_talk_and_its_sermon_and_leaves_the_evening_alone(): void
    {
        $this->series('2026-12-20');
        $this->series('2026-12-27', RotaMaterial::Sermon, titles: [['The beginning', 'Mark 1:1-13'], ['Fishermen', 'Mark 1:14-20'], ['A busy day', null]], name: 'Mark');
        $this->series('2026-12-27', RotaMaterial::Sermon, SermonService::Evening, [['Faith', 'Hebrews 11'], ['Hope', 'Romans 5']], 'Evenings');
        $evenings = RotaServicePlan::query()->where('service', SermonService::Evening)->orderBy('id')->get()->map->getAttributes()->all();

        $this->mover($this->edit('2027-01-03', ['notHeldHere' => true, 'notHeldReason' => '5 Churches'])->call('saveService'))
            ->assertSee(['“Leviticus” from the series “Books”', '“Fishermen · Mark 1:14-20” from the series “Mark”'])
            ->set('choices.childrens_talk', 'hold')
            ->call('save')->assertHasNoErrors();

        $this->assertTalks(['Genesis', 'Exodus', null, 'Numbers', 'Deuteronomy', null, null]);
        $words = fn (string $date): array => array_values($this->morning($date)->only(['sermon_series', 'sermon_title', 'passage']));
        $this->assertSame([[null, null, null], ['Mark', 'Fishermen', 'Mark 1:14-20'], ['Mark', 'A busy day', null]], array_map($words, ['2027-01-03', '2027-01-10', '2027-01-17']));
        $this->assertSame($evenings, RotaServicePlan::query()->where('service', SermonService::Evening)->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseCount('rota_operations', 1);

        $this->undoLast();
        $this->assertSame([['Mark', 'Fishermen', 'Mark 1:14-20'], ['Mark', 'A busy day', null], [null, null, null]], array_map($words, ['2027-01-03', '2027-01-10', '2027-01-17']));
        $this->assertTalks([...self::BOOKS, null, null]);
    }

    #[Test]
    public function everything_that_is_not_this_series_is_passed_over_with_its_reason_and_the_overflow_waits(): void
    {
        $series = $this->series('2026-12-20', titles: ['Genesis', 'Exodus', 'Leviticus']);
        $series->update(['skipped_dates' => ['2027-01-24']]);
        $this->morning('2027-01-10')->update(['childrens_talk_subject' => 'New Year']);
        $this->morning('2027-01-17')->update(['has_childrens_talk' => false]);
        $this->morning('2027-01-31')->update(['not_held_here' => true, 'not_held_reason' => '5 Churches']);
        $this->series('2027-02-07', titles: ['Saul', 'David'], name: 'Kings');
        $before = $this->otherRows(['2026-12-27', '2027-01-03']);

        $page = $this->mover($this->edit('2026-12-27', self::SPECIAL)->call('saveService'))
            ->tap($this->showsInOrder(['2 Sundays change.', '1 has no date.', '3 January 2027', 'Exodus', '1 with no date', 'Leviticus', 'No Sunday left on the rota has room.']))
            ->call('save')->assertHasNoErrors();
        $this->assertSame($before, $this->otherRows(['2026-12-27', '2027-01-03']));
        $this->assertSame(['Genesis', 'Exodus', 'Leviticus'], $series->fresh()?->items->map->label()->all());
        $this->assertNull($this->item('Leviticus')->rota_service_plan_id);

        // With one Sunday free the reasons are shown on the way to it.
        $this->undoLast();
        RotaSeries::query()->where('name', 'Kings')->sole()->items->each->delete();
        $this->morning('2027-02-07')->update(['childrens_talk_series' => null, 'childrens_talk_subject' => null]);
        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))
            ->tap($this->showsInOrder([
                '10 January 2027', 'Already has “New Year”', '17 January 2027', 'No children’s talk this morning', '24 January 2027', 'Left out of this series on purpose',
                '31 January 2027', 'No service at Crockenhill · 5 Churches', '7 February 2027', 'Nothing planned', 'Leviticus',
            ]));
        $this->assertNotNull($page);
    }

    #[Test]
    public function what_has_passed_or_is_recorded_stays_put(): void
    {
        $series = $this->series('2026-12-20');
        $this->travelTo('2027-01-03 15:00:00');
        MediaProcessingLog::factory()->create(['extracted_date' => '2027-01-03', 'extracted_service' => SermonService::Morning]);

        // The recorded one keeps the ordinary save, so nothing else moves.
        $this->edit('2027-01-03', self::SPECIAL)->call('saveService')->assertSet('pendingEdit', null)->assertDispatched('notify', type: 'success', message: 'Rota updated');
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Numbers', 'Deuteronomy', null, null]);
        $this->edit('2026-12-27', ['childrensTalkTitle' => ''])->call('saveService')->assertSet('pendingEdit', null);

        // Both go in at the first Sunday to come.
        $this->morning('2027-01-03')->update(['childrens_talk_subject' => null]);
        $this->mover(Livewire::test(ManageRota::class)->call('giveDates', $series->id))->call('save');
        $this->assertTalks(['Genesis', null, null, 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy']);
    }

    #[Test]
    public function a_sermon_uploaded_today_counts_as_recorded_and_one_with_no_recording_does_not(): void
    {
        $this->series('2026-12-20', RotaMaterial::Sermon, titles: ['The beginning', 'Fishermen']);
        $this->travelTo('2026-12-20 15:00:00');
        $edit = ['sermonSeries' => '', 'sermonTitle' => 'Carol service'];
        $sermon = Sermon::factory()->create(['date' => '2026-12-20', 'service' => SermonService::Morning, 'recording_availability' => 'no_recording']);

        $this->edit('2026-12-20', $edit)->call('saveService')->assertNotSet('pendingEdit', null);
        $sermon->update(['recording_availability' => 'available']);
        $this->edit('2026-12-20', $edit)->call('saveService')->assertSet('pendingEdit', null);
    }

    #[Test]
    public function speakers_keep_their_dates_unless_asked_to_move_and_nobody_else_ever_does(): void
    {
        $this->series('2026-12-20');
        $listed = Preacher::factory()->create(['name' => 'Pru Listed']);
        $this->morning('2027-01-03')->update(['childrens_talk_speaker' => 'Tam Talker', 'leader' => 'Lee Leader', 'mission_speaker' => 'Mo Mission']);
        $this->morning('2027-01-10')->update(['childrens_talk_preacher_id' => $listed->id, 'childrens_talk_speaker' => 'Pru Listed', 'reader' => 'Ray Reader']);
        $this->morning('2027-01-10')->sunday->update(['notes' => 'Epiphany']);
        $people = fn (string $date): array => array_values($this->morning($date)->only(['childrens_talk_preacher_id', 'childrens_talk_speaker', 'leader', 'reader', 'mission_speaker']));
        $special = [...self::SPECIAL, 'childrensTalkSpeaker' => 'Sam Special'];

        $this->mover($this->edit('2027-01-03', $special)->call('saveService'))
            ->assertSet('withSpeakers.childrens_talk', false)
            ->tap($this->showsInOrder(['3 January 2027', 'Leviticus', 'by Tam Talker', 'Mission special', 'by Sam Special', '10 January 2027', 'Leviticus', 'by Pru Listed', 'Epiphany']))
            ->call('save');
        $this->assertSame([$listed->id, 'Pru Listed', null, 'Ray Reader', null], $people('2027-01-10'));
        $this->assertSame([null, null, null, null, null], $people('2027-01-17'));
        $this->undoLast();

        $this->mover($this->edit('2027-01-03', $special)->call('saveService'))
            ->set('withSpeakers.childrens_talk', true)
            ->tap($this->showsInOrder([
                'Speakers who change date', 'Tam Talker, from 3 January 2027 to 10 January 2027', 'Pru Listed, from 10 January 2027 to 17 January 2027',
                '3 January 2027', 'Mission special', 'by Sam Special', '10 January 2027', 'Leviticus', 'by Tam Talker', '17 January 2027', 'Numbers', 'by Pru Listed',
            ]))
            ->call('save')->assertHasNoErrors();
        $this->assertSame([null, 'Sam Special', 'Lee Leader', null, 'Mo Mission'], $people('2027-01-03'));
        $this->assertSame([null, 'Tam Talker', null, 'Ray Reader', null], $people('2027-01-10'));
        $this->assertSame([$listed->id, 'Pru Listed', null, null, null], $people('2027-01-17'));
        $this->undoLast();
        $this->assertSame([$listed->id, 'Pru Listed', null, 'Ray Reader', null], $people('2027-01-10'));
    }

    #[Test]
    public function a_preacher_moves_with_the_sermon_and_leaves_nobody_behind(): void
    {
        $listed = Preacher::factory()->create(['name' => 'Pat Preacher']);
        $this->series('2027-01-03', RotaMaterial::Sermon, SermonService::Evening, [['Faith', 'Hebrews 11']], 'Evenings');
        $this->evening('2027-01-03')->update(['preacher_id' => $listed->id, 'preacher_name' => 'Pat Preacher']);

        // The same name still in the form is the speaker who moves, so the Sunday they leave has nobody.
        $page = Livewire::test(ManageRota::class)->call('editService', $this->evening('2027-01-03')->id)
            ->set('serviceForm.sermonSeries', '')->set('serviceForm.sermonTitle', 'Carols')->set('serviceForm.passage', '')->call('saveService');
        $this->mover($page)->set('withSpeakers.sermon', true)
            ->tap($this->showsInOrder(['3 January 2027', 'Carols', 'by nobody yet', '10 January 2027', 'Faith · Hebrews 11', 'by Pat Preacher']))
            ->call('save');

        $this->assertSame(['Carols', null, null], array_values($this->evening('2027-01-03')->only(['sermon_title', 'preacher_id', 'preacher_name'])));
        $this->assertSame(['Evenings', 'Faith', 'Hebrews 11', $listed->id], array_values($this->evening('2027-01-10')->only(['sermon_series', 'sermon_title', 'passage', 'preacher_id'])));
        $this->assertNull($this->morning('2027-01-10')->preacher_id);
    }

    /** @param array<string, mixed> $there */
    #[Test]
    #[TestWith([['childrens_talk_speaker' => 'Ollie Once'], 'Tam Talker can’t go to 17 January 2027, as Ollie Once is down for it.'], 'somebody else is down for it')]
    #[TestWith([['needs_cover' => ['childrens_talk']], '17 January 2027 is marked as needing cover.'], 'needs cover')]
    #[TestWith([['childrens_talk_subject' => 'Harvest'], '“Exodus” would have no date, so Tam Talker can’t go with it.'], 'no date to go to')]
    public function speakers_who_collide_block_the_save_until_they_stay_put(array $there, string $problem): void
    {
        RotaServicePlan::query()->whereHas('sunday', fn ($query) => $query->where('date', '>', '2027-01-17'))->update(['has_childrens_talk' => false]);
        $this->series('2027-01-03', titles: ['Genesis', 'Exodus']);
        $this->morning('2027-01-10')->update(['childrens_talk_speaker' => 'Tam Talker']);
        $this->morning('2027-01-17')->update($there);
        $rows = $this->rows();

        $page = $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))
            ->set('withSpeakers.childrens_talk', true)
            ->assertSee($problem)->assertDontSee('Save all of this')
            ->call('save')->assertNotDispatched('rota-moved')->assertDontSee('The rota has changed');
        $this->assertSame($rows, $this->rows());

        $page->set('withSpeakers.childrens_talk', false)->assertDontSee($problem)->assertSee('Save all of this')->call('save')->assertDispatched('rota-moved');
        $this->assertSame('Tam Talker', $this->morning('2027-01-10')->childrens_talk_speaker);
    }

    #[Test]
    public function a_title_that_may_be_something_else_is_asked_about_and_a_reworded_one_is_not(): void
    {
        $this->series('2026-12-20');

        $this->edit('2027-01-03', ['childrensTalkTitle' => 'Leviticus: being holy'])->call('saveService')->assertSet('pendingEdit', null);
        $this->assertSame('Leviticus: being holy', $this->item('Leviticus: being holy')->label());

        // The series name was left in the form, which is easily done.
        $page = $this->edit('2027-01-03', ['childrensTalkTitle' => 'Mission special'])->call('saveService');
        $mover = $this->mover($page)->assertSet('choices.childrens_talk', 'move_on')->assertSee('Nothing: this is the same talk, reworded');
        $mover->set('choices.childrens_talk', 'leave')->tap($this->showsInOrder(['1 Sunday changes.', 'Leviticus: being holy', 'Mission special']))->call('save');
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Numbers', 'Deuteronomy', null, null]);
        $this->assertDatabaseCount('rota_operations', 0);
        $this->assertSame(['Genesis', 'Exodus', 'Mission special', 'Numbers', 'Deuteronomy'], $this->labels());

        $this->mover($this->edit('2027-01-03', ['childrensTalkTitle' => 'Harvest'])->call('saveService'))->call('save');
        $this->assertTalks(['Genesis', 'Exodus', 'Harvest', 'Mission special', 'Numbers', 'Deuteronomy', null]);
    }

    #[Test]
    public function a_talk_is_postponed_from_its_own_button_and_keeps_its_own_series_name(): void
    {
        $this->series('2026-12-20');
        $this->morning('2027-01-03')->update(['childrens_talk_series' => 'Books of Moses']);

        $page = $this->edit('2027-01-03', ['leader' => 'Lee Leader'])->assertSee('Postpone this talk')->call('postpone', 'childrens_talk')
            ->assertSet('pendingEdit', null)->assertSee('Save or cancel your changes to this service first.')
            ->set('serviceForm.leader', '')->call('postpone', 'childrens_talk')->assertDontSeeHtml('data-rota-editor');
        $this->mover($page)->call('save');

        $this->assertTalks(['Genesis', 'Exodus', null, 'Leviticus', 'Numbers', 'Deuteronomy', null]);
        $this->assertSame(['Books of Moses', 'Books'], [$this->morning('2027-01-10')->childrens_talk_series, $this->morning('2027-01-17')->childrens_talk_series]);
    }

    #[Test]
    #[TestWith([ManageRota::class])]
    #[TestWith([ShowRotaSunday::class])]
    public function cancelling_keeps_what_was_typed_and_saving_offers_the_undo_on_both_pages(string $component): void
    {
        $this->series('2026-12-20');
        $rows = $this->rows();
        $page = Livewire::test($component, $component === ShowRotaSunday::class ? ['date' => '2027-01-03'] : [])
            ->call('editService', $this->morning('2027-01-03')->id)
            ->set('serviceForm.childrensTalkSeries', '')->set('serviceForm.childrensTalkTitle', 'Mission special')->set('serviceForm.leader', 'Lee Leader')
            ->call('saveService')
            ->assertSeeLivewire(MoveSeries::class)->assertDontSeeHtml('data-rota-editor')
            ->call('cancelMove')
            ->assertDontSeeLivewire(MoveSeries::class)->assertSeeHtml('data-rota-editor')
            ->assertSet('serviceForm.childrensTalkTitle', 'Mission special')->assertSet('serviceForm.leader', 'Lee Leader')->assertSet('changedElsewhere', false);
        $this->assertSame($rows, $this->rows());
        $this->assertDatabaseCount('rota_operations', 0);

        $this->mover($page->call('saveService'))->call('save');
        $move = RotaOperation::query()->sole();
        $this->assertSame([RotaOperationKind::Move, 'Moved the series “Books” on from 3 January 2027'], [$move->kind, $move->description]);
        $this->assertSame('Lee Leader', $this->morning('2027-01-03')->leader);
        $page->dispatch('rota-moved', operationId: $move->id)
            ->assertSet('editingServiceId', null)->assertSee('Moved the series “Books” on from 3 January 2027.')->assertSee('Undo this move')
            ->call('undoMove', $move->id)->assertSeeLivewire(UndoMove::class);
    }

    #[Test]
    public function a_series_that_is_left_alone_and_an_edit_with_no_series_ask_nothing(): void
    {
        $this->series('2026-12-20');

        foreach ([['2027-01-03', ['leader' => 'Lee Leader', 'childrensTalkSpeaker' => 'Tam Talker']], ['2027-01-24', self::SPECIAL], ['2027-01-24', ['childrensTalkTitle' => 'Harvest']]] as [$date, $typed]) {
            $this->edit($date, $typed)->call('saveService')->assertSet('pendingEdit', null)->assertHasNoErrors();
        }
        // After the last of the series, there is nothing to bring forward.
        $this->edit('2027-01-24', ['childrensTalkTitle' => ''])->call('saveService')->assertSet('pendingEdit', null);
        $this->assertDatabaseCount('rota_operations', 0);
        $this->assertTalks([...self::BOOKS, null, null]);
    }

    #[Test]
    public function leaving_the_series_where_it_is_saves_only_the_removed_one_off(): void
    {
        $this->morning('2027-01-03')->update(['childrens_talk_subject' => 'New Year']);
        $this->series('2026-12-20', titles: ['Genesis', 'Exodus', null, 'Leviticus']);

        $this->mover($this->edit('2027-01-03', ['childrensTalkTitle' => ''])->call('saveService'))->set('choices.childrens_talk', 'leave')->call('save')->assertDispatched('rota-moved', operationId: null);

        $this->assertTalks(['Genesis', 'Exodus', null, 'Leviticus', null, null, null]);
        $this->assertDatabaseCount('rota_operations', 0);
    }

    #[Test]
    public function the_last_sunday_freed_goes_to_an_item_that_waits(): void
    {
        $series = $this->series('2026-12-20', titles: ['Genesis', 'Exodus']);
        $waiting = $series->items()->create(['material' => RotaMaterial::ChildrensTalk, 'position' => 9, 'title' => 'Leviticus']);
        $this->mover($this->edit('2026-12-20', self::SPECIAL)->call('saveService'))->call('save');
        $this->assertTalks(['Mission special', 'Genesis', 'Exodus', null, null, null, null]);

        $this->mover($this->edit('2026-12-20', ['childrensTalkTitle' => ''])->call('saveService'))->call('save');

        $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', null, null, null, null]);
        // It had no series name of its own, so it took the run's.
        $this->assertSame(['Books', $this->morning('2027-01-03')->id], [$this->morning('2027-01-03')->childrens_talk_series, $waiting->refresh()->rota_service_plan_id]);
    }

    /** A slot switched off before moving was offered can still hold an item of a later Sunday. */
    #[Test]
    public function an_item_that_waits_is_not_passed_over_for_a_later_one_on_a_switched_off_slot(): void
    {
        $series = $this->series('2026-12-20', titles: ['Genesis', null, null, 'Leviticus', 'Numbers']);
        $this->item('Numbers')->update(['position' => 40]);
        $this->item('Leviticus')->update(['position' => 30]);
        $waiting = $series->items()->create(['material' => RotaMaterial::ChildrensTalk, 'position' => 20, 'title' => 'Exodus']);
        $this->morning('2027-01-10')->update(['has_childrens_talk' => false]);
        $this->save('2026-12-27', ['childrens_talk_subject' => 'Mission special']);

        $this->mover($this->edit('2026-12-27', ['childrensTalkTitle' => ''])->call('saveService'))->call('save')->assertDispatched('rota-moved');

        $this->assertSame($this->morning('2026-12-27')->id, $waiting->refresh()->rota_service_plan_id);
        $this->assertSame('Numbers', $this->morning('2027-01-17')->childrens_talk_subject);
    }

    #[Test]
    public function an_edit_to_a_service_in_the_preview_blocks_the_save_and_shows_a_new_preview(): void
    {
        $this->series('2026-12-20');
        $page = $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'));
        $this->save('2027-01-24', ['childrens_talk_subject' => 'Harvest']);
        $rows = $this->rows();

        $page->call('save')->assertNotDispatched('rota-moved')->assertSee('The rota has changed since this preview')
            ->tap($this->showsInOrder(['24 January 2027', 'Already has “Harvest”', '31 January 2027', 'Deuteronomy']));
        $this->assertSame($rows, $this->rows());
        $this->assertDatabaseCount('rota_operations', 0);

        $page->call('save')->assertDispatched('rota-moved');
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Leviticus', 'Numbers', 'Harvest', 'Deuteronomy']);
    }

    #[Test]
    public function an_edit_to_the_same_service_is_never_overwritten(): void
    {
        $this->series('2026-12-20');
        $page = $this->edit('2027-01-03', self::SPECIAL)->call('saveService');
        $mover = $this->mover($page);
        $this->save('2027-01-03', ['leader' => 'Lee Leader']);

        $mover->call('save')->assertNotDispatched('rota-moved')->assertSee('Someone else has changed this service since you opened it');
        $page->call('cancelMove')->assertSet('changedElsewhere', true)->assertSet('serviceForm.childrensTalkTitle', 'Mission special')->assertSee('Drop my changes and show theirs');

        $this->assertSame(['Lee Leader', 'Leviticus'], [$this->morning('2027-01-03')->leader, $this->morning('2027-01-03')->childrens_talk_subject]);
    }

    #[Test]
    public function an_edit_between_the_check_and_the_lock_saves_nothing(): void
    {
        $this->series('2026-12-20');
        $request = $this->request('2027-01-03', ['childrens_talk_series' => null, 'childrens_talk_subject' => 'Mission special']);
        $signature = $request->preview()->signature;
        RotaOperation::created(fn () => DB::table('rota_service_plans')->where('id', $this->morning('2027-01-10')->id)->increment('version'));

        try {
            app(MoveRotaSeries::class)->execute($request, $this->token(1), $signature, $this->admin);
            $this->fail('The stale preview was saved.');
        } catch (RotaEntryChangedElsewhere) {
            $this->assertTalks([...self::BOOKS, null, null]);
            $this->assertDatabaseCount('rota_operations', 0);
        }
    }

    #[Test]
    public function the_same_move_or_undo_sent_twice_is_saved_once(): void
    {
        $this->series('2026-12-20');
        $request = $this->request('2027-01-03', ['childrens_talk_series' => null, 'childrens_talk_subject' => 'Mission special']);
        $signature = $request->preview()->signature;
        $move = app(MoveRotaSeries::class)->execute($request, $this->token(1), $signature, $this->admin);
        $this->assertNotNull($move);
        $this->assertRefused(RotaOperationAlreadySaved::class, fn () => app(MoveRotaSeries::class)->execute($request, $this->token(1), $signature, $this->admin));
        $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Leviticus', 'Numbers', 'Deuteronomy', null]);

        $undo = RotaUndo::of($move->id)->signature;
        app(UndoRotaMove::class)->execute($move, $this->token(2), $undo, $this->admin);
        $this->assertRefused(RotaOperationAlreadySaved::class, fn () => app(UndoRotaMove::class)->execute($move, $this->token(3), $undo, $this->admin));
        $this->assertTalks([...self::BOOKS, null, null]);
        $this->assertDatabaseCount('rota_operations', 2);
        Livewire::test(UndoMove::class, ['operation' => $move->id])->assertSee('It was already undone, by Ann Admin')->call('save')->assertDispatched('notify', type: 'warning', message: 'This was already undone');
        $this->assertDatabaseCount('rota_operations', 2);
    }

    #[Test]
    public function a_failure_part_of_the_way_through_saves_none_of_the_edit_or_the_move(): void
    {
        $this->series('2026-12-20');
        $page = $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'));
        [$rows, $items] = [$this->rows(), RotaSeriesItem::query()->get()->map->getAttributes()->all()];
        $saved = 0;
        RotaSeriesItem::updated(function () use (&$saved): void {
            if (++$saved === 2) {
                throw new RuntimeException('The disk is full.');
            }
        });

        $this->assertRefused(RuntimeException::class, fn () => $page->call('save'));

        $this->assertSame([$rows, $items], [$this->rows(), RotaSeriesItem::query()->get()->map->getAttributes()->all()]);
        $this->assertDatabaseCount('rota_operations', 0);
        $this->assertDatabaseCount('rota_changes', 0);
    }

    #[Test]
    public function the_history_keeps_the_move_and_its_undo_with_who_did_them(): void
    {
        $this->series('2026-12-20');
        $before = [$this->words(), RotaSeriesItem::query()->orderBy('id')->get()->map->only(['id', 'position', 'rota_service_plan_id', 'title'])->all()];
        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))->call('save');
        $move = RotaOperation::query()->sole();

        Livewire::test(UndoMove::class, ['operation' => $move->id])
            ->tap($this->showsInOrder(['Moved the series “Books” on from 3 January 2027', '3 January 2027', 'Mission special', 'Leviticus', '24 January 2027', 'Children’s talk title: Deuteronomy → blank']))
            ->call('save')->assertDispatched('rota-moved')->assertDispatched('notify', type: 'success', message: 'Move undone');

        $this->assertEquals($before, [$this->words(), RotaSeriesItem::query()->orderBy('id')->get()->map->only(['id', 'position', 'rota_service_plan_id', 'title'])->all()]);
        $undo = RotaOperation::query()->latest('id')->firstOrFail();
        $this->assertSame([RotaOperationKind::Undo, $move->id, 'Undid: Moved the series “Books” on from 3 January 2027', 'Ann Admin'], [$undo->kind, $undo->undoes_id, $undo->description, $undo->user_name]);
        $this->assertSame([8, 8], [$move->changes()->count() + 1, $undo->changes()->count() + 1]);
        $history = RotaChange::query()->where('rota_service_plan_id', $this->morning('2027-01-10')->id)->orderBy('id')->get();
        $this->assertSame([$move->description, $undo->description], $history->map(fn (RotaChange $change): ?string => $change->operation?->description)->all());
        $this->assertEquals([['field' => 'Children’s talk title', 'from' => 'Numbers', 'to' => 'Leviticus']], $history[0]->changes);
    }

    #[Test]
    public function an_edit_since_the_move_blocks_its_undo_and_says_whose_it_was(): void
    {
        $this->series('2026-12-20');
        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))->call('save');
        $move = RotaOperation::query()->sole();
        $page = Livewire::test(UndoMove::class, ['operation' => $move->id])->assertDontSee('can’t be undone');
        $this->save('2027-01-17', ['leader' => 'Lee Leader']);
        $rows = $this->rows();

        $page->call('save')->assertNotDispatched('rota-moved')
            ->assertSee(['Nothing was undone.', 'This move can’t be undone now', '17 January 2027 was changed since, by Ann Admin'])
            ->call('save')->assertNotDispatched('rota-moved');
        $this->assertSame($rows, $this->rows());
        $this->assertDatabaseCount('rota_operations', 1);
    }

    #[Test]
    public function an_undo_is_refused_when_another_series_has_taken_the_place_since(): void
    {
        $this->series('2026-12-20');
        $this->mover($this->edit('2027-01-03', ['childrensTalkSeries' => 'Mission', 'childrensTalkTitle' => 'Mission special'])->call('saveService'))->call('save')->assertDispatched('rota-moved');
        $other = RotaSeries::factory()->create(['material' => RotaMaterial::ChildrensTalk, 'service' => SermonService::Morning, 'name' => 'Mission']);
        RotaSeriesItem::factory()->on($this->morning('2027-01-03'))->create(['rota_series_id' => $other->id]);
        $undo = RotaUndo::of(RotaOperation::query()->sole()->id);

        $this->assertSame(['3 January 2027 now has “Mission special” from another series.'], $undo->problems);
        $this->assertRefused(RotaEntryChangedElsewhere::class, fn () => app(UndoRotaMove::class)->execute($undo->operation, $this->token(1), $undo->signature, $this->admin));
        $this->assertSame('Mission special', $this->morning('2027-01-03')->childrens_talk_subject);
    }

    #[Test]
    public function an_edit_blocks_an_undo_where_only_the_item_moved_because_the_words_were_the_same(): void
    {
        $this->series('2026-12-20', titles: ['Joseph', 'Joseph', 'Joseph', 'Moses']);
        $this->mover($this->edit('2026-12-20', self::SPECIAL)->call('saveService'))->call('save')->assertDispatched('rota-moved');
        $operation = RotaOperation::query()->sole();
        $this->assertSame([], RotaUndo::of($operation->id)->problems);
        $this->assertNotContains('27 December 2026', array_map(static fn (array $service): string => $service['plan']->sunday->date->format('j F Y'), RotaUndo::of($operation->id)->services));

        // The item moved here from another Sunday, but the service said “Joseph” already.
        $this->save('2026-12-27', ['childrens_talk_subject' => 'Joseph in Egypt']);

        $this->assertStringStartsWith('27 December 2026 was changed since', implode(' ', RotaUndo::of($operation->id)->problems));
    }

    #[Test]
    public function a_move_after_an_undone_one_can_be_undone_when_a_service_kept_its_words(): void
    {
        $this->series('2026-12-20', titles: ['Joseph', 'Joseph', 'Moses']);
        $this->mover($this->edit('2026-12-27', self::SPECIAL)->call('saveService'))->call('save')->assertDispatched('rota-moved');
        $this->undoLast();
        $this->mover($this->edit('2026-12-20', self::SPECIAL)->call('saveService'))->call('save')->assertDispatched('rota-moved');
        $this->assertTalks(['Mission special', 'Joseph', 'Joseph', 'Moses', null, null, null]);

        $this->undoLast();

        $this->assertTalks(['Joseph', 'Joseph', 'Moses', null, null, null, null]);
    }

    #[Test]
    public function an_undo_looks_up_recorded_dates_once_however_many_sundays_it_covers(): void
    {
        $this->series('2026-12-20');
        $this->mover($this->edit('2026-12-20', self::SPECIAL)->call('saveService'))->call('save');
        $operation = RotaOperation::query()->sole();
        $this->assertGreaterThan(4, count(RotaUndo::planIds($operation)));

        $this->mock(RecordedRotaDates::class)->shouldReceive('for')->once()->andReturn([]);

        $this->assertSame([], RotaUndo::of($operation->id)->problems);
    }

    #[Test]
    public function a_sermon_with_only_a_passage_is_asked_about_when_the_passage_becomes_another(): void
    {
        $this->series('2026-12-20', RotaMaterial::Sermon, titles: [[null, 'Mark 1:1–8'], [null, 'Mark 1:9–15']], name: 'Mark');
        $before = $this->morning('2026-12-27');
        $item = $before->seriesItems()->sole();

        $this->assertTrue($item->mayBeReplaced($before, (clone $before)->fill(['passage' => 'Psalm 121'])));
        $this->assertFalse($item->mayBeReplaced($before, (clone $before)->fill(['passage' => 'Mark 1:9–20'])));
    }

    #[Test]
    public function two_moves_are_undone_one_after_the_other_and_a_date_that_has_passed_stops_it(): void
    {
        $series = $this->series('2026-12-20');
        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))->call('save');
        $this->mover($this->edit('2027-01-10', ['childrensTalkSeries' => '', 'childrensTalkTitle' => 'Harvest'])->call('saveService'))->call('save');
        [$first, $second] = RotaOperation::query()->orderBy('id')->get()->all();
        $this->assertTrue(RotaOperation::lastMoveOf($series)?->is($second));
        Livewire::test(UndoMove::class, ['operation' => $first->id])->assertSee('10 January 2027 was changed since');

        $this->undoLast();
        $this->assertTrue(RotaOperation::lastMoveOf($series)?->is($first));
        $this->undoLast();
        $this->assertTalks([...self::BOOKS, null, null]);
        $this->assertNull(RotaOperation::lastMoveOf($series));

        $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'))->call('save');
        $this->travelTo('2027-01-04 12:00:00');
        Livewire::test(UndoMove::class, ['operation' => RotaOperation::query()->latest('id')->value('id')])->assertSee('3 January 2027 has passed.');
    }

    #[Test]
    public function an_undo_puts_back_a_speaker_who_is_no_longer_on_the_list_by_name(): void
    {
        $listed = Preacher::factory()->create(['name' => 'Pru Listed']);
        $this->series('2027-01-03', titles: ['Genesis']);
        $this->morning('2027-01-03')->update(['childrens_talk_preacher_id' => $listed->id, 'childrens_talk_speaker' => 'Pru Listed', 'needs_cover' => ['leader', 'reader']]);
        $this->mover($this->edit('2027-01-03', [...self::SPECIAL, 'childrensTalkSpeakerId' => null, 'needsCover' => []])->call('saveService'))->call('save');
        $listed->delete();

        $this->undoLast();

        $this->assertSame([null, 'Pru Listed', ['leader', 'reader'], 'Genesis'], array_values($this->morning('2027-01-03')->only(['childrens_talk_preacher_id', 'childrens_talk_speaker', 'needs_cover', 'childrens_talk_subject'])));
    }

    #[Test]
    public function only_an_admin_can_move_or_undo(): void
    {
        $this->series('2026-12-20');
        $mover = $this->mover($this->edit('2027-01-03', self::SPECIAL)->call('saveService'));
        $done = $this->mover($this->edit('2027-01-10', ['childrensTalkTitle' => ''])->call('saveService'))->call('save');
        $undo = Livewire::test(UndoMove::class, ['operation' => RotaOperation::query()->sole()->id]);
        $rows = $this->rows();
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $mover->call('save')->assertForbidden();
        $undo->call('save')->assertForbidden();

        $this->assertNotNull($done);
        $this->assertSame($rows, $this->rows());
        $this->assertDatabaseCount('rota_operations', 1);
    }

    /**
     * Items one a week from a first Sunday. A null leaves that Sunday out.
     *
     * @param  list<string|array{string, string|null}|null>  $titles
     */
    private function series(string $first, RotaMaterial $material = RotaMaterial::ChildrensTalk, SermonService $service = SermonService::Morning, array $titles = self::BOOKS, string $name = 'Books'): RotaSeries
    {
        $series = RotaSeries::factory()->create(['material' => $material, 'service' => $service, 'name' => $name]);

        foreach ($titles as $week => $title) {
            if ($title !== null) {
                [$title, $passage] = [...(array) $title, null];
                $plan = RotaServicePlan::forService(now()->parse($first)->addWeeks($week)->toDateString(), $service) ?? $this->fail('Not on the rota.');
                $plan->update($material->planAttributes($name, $title, $passage));
                RotaSeriesItem::factory()->on($plan)->create(['rota_series_id' => $series->id]);
            }
        }

        return $series;
    }

    /** @param array<string, mixed> $typed */
    private function edit(string $date, array $typed): Testable
    {
        $page = Livewire::test(ManageRota::class)->call('editService', $this->morning($date)->id);

        foreach ($typed as $field => $value) {
            $page->set("serviceForm.{$field}", $value);
        }

        return $page;
    }

    /** The question the page asks, as the browser would open it. */
    private function mover(Testable $page): Testable
    {
        $page->assertHasNoErrors()->assertSeeLivewire(MoveSeries::class);
        $edit = $page->get('pendingEdit');

        return Livewire::test(MoveSeries::class, $edit ?? ['seriesId' => $page->get('datingSeriesId')]);
    }

    private function undoLast(): void
    {
        $move = RotaOperation::query()->where('kind', RotaOperationKind::Move)->whereDoesntHave('undoneBy')->latest('id')->firstOrFail();
        Livewire::test(UndoMove::class, ['operation' => $move->id])->assertDontSee('can’t be undone')->call('save')->assertDispatched('rota-moved');
    }

    /** @param array<string, mixed> $edit */
    private function request(string $date, array $edit): RotaMoveRequest
    {
        $plan = $this->morning($date);

        return new RotaMoveRequest($plan->id, $plan->version, $edit);
    }

    /** @param array<string, mixed> $edit */
    private function save(string $date, array $edit): void
    {
        $plan = $this->morning($date);
        app(SaveRotaEntry::class)->execute($plan, $plan->version, $edit, $this->admin);
    }

    private function token(int $number): string
    {
        return "0b7c5f3e-4b0c-4f0e-8a43-11111111111{$number}";
    }

    /** @param class-string<\Throwable> $exception */
    private function assertRefused(string $exception, Closure $save): void
    {
        try {
            $save();
        } catch (\Throwable $thrown) {
            $this->assertInstanceOf($exception, $thrown);

            return;
        }

        $this->fail('It was saved.');
    }

    /** @param list<string|null> $titles From 20 December on */
    private function assertTalks(array $titles): void
    {
        $this->assertSame($titles, array_map(fn (string $date): ?string => $this->morning($date)->childrens_talk_subject, ['2026-12-20', '2026-12-27', '2027-01-03', '2027-01-10', '2027-01-17', '2027-01-24', '2027-01-31']));
    }

    /** @return list<string> Every item still in the first series, in order */
    private function labels(): array
    {
        return array_values(RotaSeries::query()->orderBy('id')->firstOrFail()->items->map(fn (RotaSeriesItem $item): string => $item->label())->all());
    }

    private function item(string $title): RotaSeriesItem
    {
        return RotaSeriesItem::query()->get()->firstOrFail(fn (RotaSeriesItem $item): bool => $item->words()['title'] === $title);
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

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return RotaServicePlan::query()->orderBy('id')->get()->keyBy('id')->map->getAttributes()->all();
    }

    /** @return array<int, mixed> Every service without its version and times */
    private function words(): array
    {
        return array_map(static fn (array $row): array => array_diff_key($row, array_flip(['version', 'updated_at'])), $this->rows());
    }

    /**
     * Services other than the mornings that have, or were given, one of the talks.
     *
     * @param  list<string>|null  $but  Mornings to leave out
     * @return array<int, array<string, mixed>>
     */
    private function otherRows(?array $but = null): array
    {
        $but ??= ['2026-12-20', '2026-12-27', '2027-01-03', '2027-01-10', '2027-01-17', '2027-01-24', '2027-01-31'];

        return array_diff_key($this->rows(), array_flip(array_map(fn (string $date): int => $this->morning($date)->id, $but)));
    }
}
