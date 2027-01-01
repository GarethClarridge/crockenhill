<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Actions\AddRotaSundays;
use App\Actions\MoveRotaSeries;
use App\Data\RotaDateRange;
use App\Data\RotaMoveRequest;
use App\Enums\SermonService;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\MoveSeries;
use App\Livewire\Admin\Rota\UndoMove;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\User;
use App\Services\Scripture\ScriptureReferenceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Gaps and overlaps when a sermon's passage in a series changes (#1605). */
class RotaSeriesPassageTest extends TestCase
{
    use RefreshDatabase;

    private const array MARK = ['Mark 1:1-8', 'Mark 1:9-13', 'Mark 1:14-20'];

    private const array SUNDAYS = ['2027-01-03', '2027-01-10', '2027-01-17', '2027-01-24', '2027-01-31', '2027-02-07'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo('2026-12-28 12:00:00');
        $this->admin = User::factory()->crockenhillAdmin()->create(['name' => 'Ann Admin']);
        $this->actingAs($this->admin);
        app(AddRotaSundays::class)->execute(RotaDateRange::between(self::SUNDAYS[0], self::SUNDAYS[5]));
    }

    #[Test]
    public function a_longer_passage_covers_the_next_sermon_and_the_one_after_comes_forward_past_a_one_off(): void
    {
        // A carol service on 10 January, so the second sermon is on 17 January and the third on 24 January.
        $series = $this->series(['Mark 1:1-8', null, 'Mark 1:9-13', 'Mark 1:14-20']);
        $this->morning(1)->update(['sermon_title' => 'Carols']);
        $this->morning(2)->update(['preacher_name' => 'Vic Visitor']);
        $before = $this->rows();

        $mover = $this->mover($this->edit(0, 'Mark 1:1-13'))
            ->assertSet('choices.sermon', 'mark_covered')
            ->assertSeeInOrder(['This sermon would now cover all of “Part 3 · Mark 1:9-13”.', '3 Sundays change.', '17 January 2027', 'Part 4 · Mark 1:14-20', '24 January 2027', 'Nothing planned']);
        $this->assertSame($before, $this->rows());

        $mover->call('save')->assertDispatched('rota-moved');
        $this->assertPassages(['Mark 1:1-13', null, 'Mark 1:14-20', null]);
        $this->assertSame(['Part 4', 'Vic Visitor'], [$this->morning(2)->sermon_title, $this->morning(2)->preacher_name]);
        $this->assertSame(['Part 1 · Mark 1:1-13', 'Part 4 · Mark 1:14-20'], $this->labels($series));

        $covered = RotaSeriesItem::query()->whereNotNull('removed_at')->sole();
        $move = RotaOperation::query()->sole();
        $this->assertSame('Part 3 · Mark 1:9-13', $covered->label());
        $this->assertSame('Marked “Part 3 · Mark 1:9-13” as covered by Mark 1:1-13 in the series “Mark”', $move->description);

        Livewire::test(UndoMove::class, ['operation' => $move->id])->call('save')->assertDispatched('rota-moved');
        $this->assertPassages(['Mark 1:1-8', null, 'Mark 1:9-13', 'Mark 1:14-20']);
        $this->assertNull($covered->refresh()->removed_at);
    }

    #[Test]
    #[TestWith(['Mark 1:1-5', 'Mark 1:6-8 would be missed, between this sermon and “Part 2 · Mark 1:9-13”.', 'Mark 1:6-13'], 'a gap')]
    #[TestWith(['Mark 1:1-10', 'Mark 1:9-10 would be in both this sermon and “Part 2 · Mark 1:9-13”.', 'Mark 1:11-13'], 'an overlap')]
    public function the_next_sermon_can_start_where_this_one_ends_and_that_can_be_undone(string $passage, string $notice, string $next): void
    {
        $series = $this->series(self::MARK);

        $this->mover($this->edit(0, $passage))
            ->assertSet('choices.sermon', 'start_next')
            ->assertSeeInOrder([$notice, "Change the next one to {$next}", '2 Sundays change.', '10 January 2027', "Part 2 · {$next}"])
            ->call('save')->assertDispatched('rota-moved');
        $this->assertPassages([$passage, $next, 'Mark 1:14-20']);
        $this->assertCount(3, $this->labels($series));

        $move = RotaOperation::query()->sole();
        $this->assertSame("Changed “Part 2 · Mark 1:9-13” to {$next} in the series “Mark”", $move->description);
        $this->assertTrue($move->is(RotaOperation::lastMoveOf($series)));
        Livewire::test(UndoMove::class, ['operation' => $move->id])->call('save')->assertDispatched('rota-moved');
        $this->assertPassages(self::MARK);
        $this->assertCount(3, $this->labels($series));
        $this->assertNull(RotaOperation::lastMoveOf($series));
    }

    #[Test]
    public function the_planned_dates_and_passages_can_always_be_kept(): void
    {
        $this->series(self::MARK);

        $this->mover($this->edit(0, 'Mark 1:1-13'))
            ->set('choices.sermon', 'leave')
            ->assertSee('1 Sunday changes.')
            ->call('save')->assertDispatched('rota-moved');

        $this->assertPassages(['Mark 1:1-13', 'Mark 1:9-13', 'Mark 1:14-20']);
        $this->assertDatabaseCount('rota_operations', 0);
        // The overlap is meant now, so it isn't raised again.
        $this->edit(0, 'Mark 1:1-12')->assertSet('pendingEdit', null);
    }

    /**
     * @param  list<string|null>  $planned
     * @param  list<string>  $after
     */
    #[Test]
    #[DataProvider('changes')]
    public function what_is_offered_follows_the_verses(array $planned, int $edited, string $passage, string $notice, array $after): void
    {
        $series = $this->series($planned);

        $this->mover($this->edit($edited, $passage))->assertSee($notice)->call('save')->assertDispatched('rota-moved');

        $this->assertSame($after, $series->items()->get()->map(fn (RotaSeriesItem $item): ?string => $item->words()['passage'])->all());
        $this->assertPassages([...$after, ...array_fill(0, count($planned) - count($after), null)]);
    }

    /** @return array<string, array{list<string>, int, string, string, list<string>}> */
    public static function changes(): array
    {
        return [
            'over the end of a chapter' => [['Mark 1:35-45', 'Mark 2:1-12'], 0, 'Mark 1:35-2:5', 'Mark 2:1-5 would be in both', ['Mark 1:35-2:5', 'Mark 2:6-12']],
            'short of the end of a chapter' => [['Mark 1:35-45', 'Mark 2:1-12'], 0, 'Mark 1:35-39', 'Mark 1:40-45 would be missed', ['Mark 1:35-39', 'Mark 1:40-2:12']],
            'whole chapters' => [['Genesis 1', 'Genesis 2-3', 'Genesis 4'], 0, 'Genesis 1:1-2:3', 'Genesis 2:1-3 would be in both', ['Genesis 1:1-2:3', 'Genesis 2:4-3:24', 'Genesis 4']],
            'a single-chapter book' => [['Jude 1-4', 'Jude 5-16'], 0, 'Jude 1-7', 'Jude 1:5-7 would be in both', ['Jude 1:1-7', 'Jude 1:8-16']],
            'different formatting' => [['Mk 1:1–8', 'Mark 1 v 9 to 13'], 0, 'Mark 1:1-5', 'Mark 1:6-8 would be missed', ['Mark 1:1-5', 'Mark 1:6-13']],
            'one verse left' => [self::MARK, 0, 'Mark 1:1-12', 'Mark 1:9-12 would be in both', ['Mark 1:1-12', 'Mark 1:13', 'Mark 1:14-20']],
            'several covered' => [[...self::MARK, 'Mark 1:21-28'], 0, 'Mark 1:1-20', 'cover all of “Part 3 · Mark 1:14-20”', ['Mark 1:1-20', 'Mark 1:21-28']],
            'one covered and part of the next' => [[...self::MARK, 'Mark 1:21-28'], 0, 'Mark 1:1-16', 'Mark 1:14-16 would be in both', ['Mark 1:1-16', 'Mark 1:17-20', 'Mark 1:21-28']],
            'the last one covered' => [self::MARK, 1, 'Mark 1:9-20', 'cover all of “Part 3', ['Mark 1:1-8', 'Mark 1:9-20']],
            'a gap left on purpose, then reached past' => [['Mark 1:1-8', 'Mark 1:14-20'], 0, 'Mark 1:1-15', 'Mark 1:14-15 would be in both', ['Mark 1:1-15', 'Mark 1:16-20']],
            'verses missed after the one before' => [self::MARK, 1, 'Mark 1:11-13', 'Mark 1:9-10 would be missed, between “Part 1 · Mark 1:1-8” and this sermon.', ['Mark 1:1-8', 'Mark 1:11-13', 'Mark 1:14-20']],
            'verses shared with the one before' => [self::MARK, 1, 'Mark 1:7-13', 'Mark 1:7-8 would be in both “Part 1 · Mark 1:1-8” and this sermon.', ['Mark 1:1-8', 'Mark 1:7-13', 'Mark 1:14-20']],
        ];
    }

    /** @param  list<string|null>  $planned */
    #[Test]
    #[TestWith([['Mk 1:1–8', 'Mark 1:9–13'], 0, 'Mark 1 verses 1 to 8'], 'the same verses written another way')]
    #[TestWith([['Mark 1:1-8', 'Mark 1:14-20'], 0, 'Mark 1:1-10'], 'inside a gap left on purpose')]
    #[TestWith([['Mark 1:1-8', 'Mark 1:14-20'], 0, 'Mark 1:1-5'], 'a gap left on purpose gets longer')]
    #[TestWith([['Mark 1:1-10', 'Mark 1:9-13'], 0, 'Mark 1:1-11'], 'verses already repeated on purpose')]
    #[TestWith([['Mark 1:1-10', 'Mark 1:9-13'], 0, 'Mark 1:1-8'], 'now continuous')]
    #[TestWith([self::MARK, 2, 'Mark 1:14-28'], 'nothing planned after it')]
    #[TestWith([['Mark 1:1-8', 'Mark 1:9-13, 21-28'], 0, 'Mark 1:1-10'], 'the next in several parts')]
    #[TestWith([self::MARK, 0, 'Mark 1:1-5, 9-13'], 'the new one in several parts')]
    #[TestWith([['Mark 1:1-8, 12', 'Mark 1:14-20'], 0, 'Mark 1:1-16'], 'the old one in several parts')]
    #[TestWith([['Mark 1:1-8', 'Mark'], 0, 'Mark 1:1-10'], 'the next a whole book')]
    #[TestWith([['Mark 1:1-8', 'Mark 1:9b–13'], 0, 'Mark 1:1-10'], 'part of a verse')]
    #[TestWith([['Mark 16:9-20', 'Luke 1:1-4'], 0, 'Mark 16:9-14'], 'the next in another book')]
    #[TestWith([self::MARK, 0, 'Luke 1:1-4'], 'moved to another book')]
    #[TestWith([['Mark 1:9-13', 'Mark 1:1-8'], 0, 'Mark 1:5-13'], 'planned backwards')]
    #[TestWith([['Mark 1:1-8', '', 'Mark 1:14-20'], 0, 'Mark 1:1-20'], 'no passage for the next')]
    #[TestWith([self::MARK, 0, ''], 'the passage taken away')]
    #[TestWith([['', 'Mark 1:9-13'], 0, 'Mark 1:1-13'], 'none before')]
    public function nothing_is_said_when_it_is_meant_or_not_certain(array $planned, int $edited, string $passage): void
    {
        $this->series($planned);

        $this->edit($edited, $passage)->assertSet('pendingEdit', null)->assertHasNoErrors();

        $this->assertSame(app(ScriptureReferenceResolver::class)->normalizeAll($passage), $this->morning($edited)->passage);
        $this->assertDatabaseCount('rota_operations', 0);
    }

    #[Test]
    public function only_the_series_counts_never_a_shared_name_or_the_evening(): void
    {
        $this->series(['Mark 1:1-8']);
        $this->morning(1)->update(['sermon_series' => 'Mark', 'sermon_title' => 'Alone', 'passage' => 'Mark 1:9-13']);
        $this->series(['Mark 1:9-13'], SermonService::Evening);

        $this->edit(0, 'Mark 1:1-13')->assertSet('pendingEdit', null);

        $this->assertPassages(['Mark 1:1-13', 'Mark 1:9-13']);
    }

    #[Test]
    public function one_with_no_date_can_be_covered_or_start_elsewhere(): void
    {
        $series = $this->series(['Mark 1:1-8']);
        RotaSeriesItem::factory()->create(['rota_series_id' => $series->id, 'title' => 'Waiting', 'passage' => 'Mark 1:9-13']);

        $this->mover($this->edit(0, 'Mark 1:1-10'))->assertSee('Change the next one to Mark 1:11-13')->call('save')->assertDispatched('rota-moved');
        $this->assertSame(['Part 1 · Mark 1:1-10', 'Waiting · Mark 1:11-13'], $this->labels($series));

        $this->mover($this->edit(0, 'Mark 1:1-13'))->assertSet('choices.sermon', 'mark_covered')->assertDontSee('with no date')->call('save')->assertDispatched('rota-moved');
        $this->assertSame(['Part 1 · Mark 1:1-13'], $this->labels($series));
        $this->assertSame('Waiting · Mark 1:11-13', RotaSeriesItem::query()->whereNotNull('removed_at')->sole()->label());

        Livewire::test(UndoMove::class, ['operation' => RotaOperation::query()->latest('id')->firstOrFail()->id])->call('save')->assertDispatched('rota-moved');
        $this->assertSame(['Part 1 · Mark 1:1-10', 'Waiting · Mark 1:11-13'], $this->labels($series));
    }

    #[Test]
    public function one_whose_service_is_held_elsewhere_is_mentioned_and_never_changed(): void
    {
        $this->series(self::MARK);
        $this->morning(1)->update(['not_held_here' => true]);

        $this->mover($this->edit(0, 'Mark 1:1-13'))
            ->assertSet('choices.sermon', 'leave')->assertSee('This sermon would now cover all of “Part 2')->assertDontSee('Mark it as covered')
            ->set('choices.sermon', 'mark_covered')->call('save');

        $this->assertPassages(['Mark 1:1-13', 'Mark 1:9-13', 'Mark 1:14-20']);
    }

    #[Test]
    public function speakers_move_with_what_comes_forward_only_when_the_date_is_free(): void
    {
        $this->series(self::MARK);
        $this->morning(2)->update(['preacher_name' => 'Pat Preacher']);
        $page = $this->mover($this->edit(0, 'Mark 1:1-13'))->set('withSpeakers.sermon', true)->assertSee('Pat Preacher, from 17 January 2027 to 10 January 2027');

        $this->morning(1)->update(['preacher_name' => 'Vic Visitor']);
        $page->call('$refresh')->assertSee('Pat Preacher can’t go to 10 January 2027, as Vic Visitor is down for it.')->assertDontSee('Save all of this');
    }

    #[Test]
    public function a_stale_preview_saves_nothing_and_shows_a_new_one(): void
    {
        $this->series(self::MARK);
        $page = $this->mover($this->edit(0, 'Mark 1:1-10'));
        $this->morning(1)->update(['passage' => 'Mark 1:9-15', 'version' => 9]);
        $rows = $this->rows();

        $page->call('save')->assertNotDispatched('rota-moved')->assertSee('The rota has changed since this preview')->assertSee('Change the next one to Mark 1:11-15');
        $this->assertSame($rows, $this->rows());
        $this->assertDatabaseCount('rota_operations', 0);

        $page->call('save')->assertDispatched('rota-moved');
        $this->assertPassages(['Mark 1:1-10', 'Mark 1:11-15', 'Mark 1:14-20']);
    }

    #[Test]
    public function a_change_between_the_check_and_the_lock_saves_nothing(): void
    {
        $this->series(self::MARK);
        $plan = $this->morning(0);
        $request = new RotaMoveRequest($plan->id, $plan->version, ['passage' => 'Mark 1:1-13']);
        $signature = $request->preview()->signature;
        RotaOperation::created(fn () => DB::table('rota_service_plans')->where('id', $this->morning(2)->id)->increment('version'));

        try {
            app(MoveRotaSeries::class)->execute($request, '0b7c5f3e-4b0c-4f0e-8a43-111111111111', $signature, $this->admin);
            $this->fail('The stale preview was saved.');
        } catch (RotaEntryChangedElsewhere) {
            $this->assertPassages(self::MARK);
            $this->assertSame(0, RotaSeriesItem::query()->whereNotNull('removed_at')->count());
        }
    }

    /** @param  list<string|null>  $passages  One a week, each “Part” and its number. A null leaves that Sunday out */
    private function series(array $passages, SermonService $service = SermonService::Morning): RotaSeries
    {
        $series = RotaSeries::factory()->sermons($service)->create(['name' => 'Mark']);

        foreach ($passages as $week => $passage) {
            if ($passage !== null) {
                $plan = RotaServicePlan::forService(self::SUNDAYS[$week], $service) ?? $this->fail('Not on the rota.');
                $plan->update(['sermon_series' => 'Mark', 'sermon_title' => 'Part '.($week + 1), 'passage' => $passage ?: null]);
                RotaSeriesItem::factory()->on($plan)->create(['rota_series_id' => $series->id]);
            }
        }

        return $series;
    }

    private function edit(int $week, string $passage): Testable
    {
        return Livewire::test(ManageRota::class)->call('editService', $this->morning($week)->id)->set('serviceForm.passage', $passage)->call('saveService');
    }

    /** The question the page asks, as the browser would open it. */
    private function mover(Testable $page): Testable
    {
        $page->assertHasNoErrors()->assertSeeLivewire(MoveSeries::class);

        return Livewire::test(MoveSeries::class, $page->get('pendingEdit'));
    }

    private function morning(int $week): RotaServicePlan
    {
        return RotaServicePlan::forService(self::SUNDAYS[$week], SermonService::Morning) ?? $this->fail('Not on the rota.');
    }

    /** @param  list<string|null>  $passages  From the first Sunday on */
    private function assertPassages(array $passages): void
    {
        $this->assertSame($passages, array_map(fn (int $week): ?string => $this->morning($week)->passage, array_keys($passages)));
    }

    /** @return list<string> */
    private function labels(RotaSeries $series): array
    {
        return array_values($series->items()->get()->map(fn (RotaSeriesItem $item): string => $item->label())->all());
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return RotaServicePlan::query()->orderBy('id')->get()->keyBy('id')->map->getAttributes()->all();
    }
}
