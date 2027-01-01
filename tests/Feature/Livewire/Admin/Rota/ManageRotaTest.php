<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\Rota;

use App\Data\RotaDateRange;
use App\Enums\PageArea;
use App\Enums\RotaRole;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\SearchSite;
use App\Models\ChurchService;
use App\Models\Page;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\Sermon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Sunday rota page (#1583).
 */
class ManageRotaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-30 12:00:00');
        $this->admin = User::factory()->crockenhillAdmin()->create(['name' => 'Ann Admin']);
        $this->actingAs($this->admin);
    }

    #[Test]
    public function an_admin_can_open_the_page(): void
    {
        $this->get(route('admin.rota.index'))->assertOk()->assertSeeLivewire(ManageRota::class);
    }

    #[Test]
    public function a_visitor_and_a_member_are_refused_the_page(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(route('admin.rota.index'))->assertForbidden();

        auth()->logout();
        $this->get(route('admin.rota.index'))->assertRedirect(route('login'));
    }

    #[Test]
    #[DataProvider('peopleWithoutAccess')]
    public function a_visitor_and_a_member_are_refused_when_saving(bool $signedIn): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'Before']);
        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.leader', 'After');

        $signedIn ? $this->actingAs(User::factory()->create()) : auth()->logout();

        $page->call('saveService')->assertForbidden();
        $this->assertSame('Before', $plan->refresh()->leader);
        $this->assertDatabaseCount('rota_changes', 0);
    }

    /** @return array<string, array{bool}> */
    public static function peopleWithoutAccess(): array
    {
        return ['signed out' => [false], 'member' => [true]];
    }

    #[Test]
    public function only_admins_see_a_link_to_the_page(): void
    {
        $this->get(route('members.home'))->assertSee(route('admin.rota.index'));

        $this->actingAs(User::factory()->create());
        $this->get(route('members.home'))->assertOk()->assertDontSee('/admin/rota');
    }

    #[Test]
    public function every_field_of_a_service_is_saved(): void
    {
        $preacher = Preacher::factory()->create();
        $plan = RotaServicePlan::factory()->create();

        Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->set('serviceForm.leader', ' Lee Leader ')
            ->set('serviceForm.preacherId', $preacher->id)
            ->set('serviceForm.passage', 'jn 3:16-21')
            ->set('serviceForm.reader', 'Rae Reader')
            ->set('serviceForm.childrensTalkSpeaker', 'Tam Talker')
            ->set('serviceForm.childrensTalkSeries', 'Parables')
            ->set('serviceForm.childrensTalkTitle', 'The lost sheep')
            ->set('serviceForm.sermonSeries', 'John')
            ->set('serviceForm.sermonTitle', 'God so loved')
            ->set('serviceForm.missionSpeaker', 'Mel Mission')
            ->set('serviceForm.missionPartner', 'A Mission')
            ->set('serviceForm.communion', true)
            ->set('serviceForm.communionLeader', 'Lou Table')
            ->set('serviceForm.communionPrayer', 'Perry Prayer')
            ->set('serviceForm.communionDistribution', 'Dee One, Dee Two')
            ->set('serviceForm.needsCover', ['communion_distribution', 'childrens_talk', 'leader'])
            ->call('saveService')
            ->assertHasNoErrors()
            ->assertSet('editingServiceId', null)
            ->assertDispatched('notify', type: 'success', message: 'Rota updated');

        $plan->refresh();
        $this->assertSame('Lee Leader', $plan->leader);
        $this->assertSame($preacher->id, $plan->preacher_id);
        $this->assertSame('John 3:16-21', $plan->passage);
        $this->assertSame('Rae Reader', $plan->reader);
        $this->assertSame('Tam Talker', $plan->childrens_talk_speaker);
        $this->assertSame('Tam Talker · Parables · The lost sheep', $plan->planned(RotaRole::ChildrensTalk));
        $this->assertSame('John · God so loved', $plan->sermon());
        $this->assertSame('Mel Mission · A Mission', $plan->planned(RotaRole::Mission));
        $this->assertTrue($plan->communion);
        $this->assertSame(['Lou Table', 'Perry Prayer', 'Dee One, Dee Two'], [$plan->communion_leader, $plan->communion_prayer, $plan->communion_distribution]);
        $this->assertSame(['leader', 'childrens_talk', 'communion_distribution'], $plan->needs_cover);
        $this->assertDatabaseCount('church_services', 0);
    }

    #[Test]
    public function an_evening_has_prayer_topics_and_no_childrens_talk_or_mission(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-03')->evening()->create();

        Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->assertSeeHtml('wire:model="serviceForm.prayerTopics"')
            ->assertDontSeeHtml('wire:model="serviceForm.childrensTalkSpeaker"')
            ->assertDontSeeHtml('wire:model="serviceForm.missionSpeaker"')
            ->set('serviceForm.prayerTopics', 'Schools work')
            ->set('serviceForm.childrensTalkSpeaker', 'Tam Talker')
            ->set('serviceForm.missionSpeaker', 'Mel Mission')
            ->set('serviceForm.needsCover', ['mission', 'reader'])
            ->call('saveService')
            ->assertHasNoErrors()
            ->assertSee('Schools work');

        $plan->refresh();
        $this->assertSame('Schools work', $plan->prayer_topics);
        $this->assertNull($plan->planned(RotaRole::ChildrensTalk));
        $this->assertNull($plan->planned(RotaRole::Mission));
        $this->assertSame(['reader'], $plan->needs_cover);
    }

    #[Test]
    public function a_morning_has_no_prayer_topics(): void
    {
        $plan = RotaServicePlan::factory()->create();

        Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->assertDontSeeHtml('wire:model="serviceForm.prayerTopics"')
            ->assertSeeHtml('wire:model="serviceForm.missionPartner"');
    }

    #[Test]
    public function taking_communion_off_a_service_clears_who_was_doing_it(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-03')->create(['communion' => true, 'communion_leader' => 'Lou Table', 'needs_cover' => ['communion_prayer']]);

        Livewire::test(ManageRota::class)
            ->assertSee('Lou Table')
            ->call('editService', $plan->id)
            ->set('serviceForm.communion', false)
            ->call('saveService');

        $this->assertNull($plan->refresh()->communion_leader);
        $this->assertSame([], $plan->needs_cover);
    }

    #[Test]
    public function a_service_can_be_marked_as_not_held_here(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-03')->create();

        $page = Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->set('serviceForm.notHeldHere', true)
            ->set('serviceForm.notHeldReason', '5 Churches')
            ->call('saveService')
            ->assertSee('No service at Crockenhill · 5 Churches');

        $page->call('editService', $plan->id)->set('serviceForm.notHeldHere', false)->call('saveService');
        $this->assertNull($plan->refresh()->not_held_reason);
    }

    #[Test]
    public function the_sundays_own_details_are_saved_and_shown(): void
    {
        $sunday = RotaSunday::factory()->create(['date' => '2027-03-28']);

        Livewire::test(ManageRota::class)
            ->call('editSunday', $sunday->id)
            ->set('sundayForm.notes', 'Easter Sunday')
            ->call('saveSunday')
            ->assertHasNoErrors()
            ->assertSee('Easter Sunday');

        $this->assertSame('Ann Admin', $sunday->refresh()->latestChange?->user_name);
    }

    #[Test]
    public function a_visitors_name_does_not_create_a_preacher_and_can_be_linked_later(): void
    {
        $plan = RotaServicePlan::factory()->create();
        $page = Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->set('serviceForm.visitingPreacher', 'Vic Visitor')
            ->call('saveService');

        $this->assertDatabaseCount('preachers', 0);
        $this->assertSame('Vic Visitor', $plan->refresh()->plannedPreacher());

        $preacher = Preacher::factory()->create(['name' => 'Vic Visitor']);
        $page->call('editService', $plan->id)
            ->assertSet('serviceForm.visitingPreacher', 'Vic Visitor')
            ->set('serviceForm.preacherId', $preacher->id)
            ->call('saveService');

        $this->assertSame($preacher->id, $plan->refresh()->preacher_id);
        $this->assertEquals([['field' => 'Preacher', 'from' => 'Vic Visitor (typed in)', 'to' => 'Vic Visitor']], RotaChange::query()->latest('id')->first()?->changes);
    }

    #[Test]
    public function removing_a_preacher_keeps_the_name_on_the_rota(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Pat Preacher']);
        $plan = RotaServicePlan::factory()->create();
        Livewire::test(ManageRota::class)->call('editService', $plan->id)
            ->set('serviceForm.preacherId', $preacher->id)->call('saveService');

        $preacher->delete();

        $this->assertNull($plan->refresh()->preacher_id);
        $this->assertSame('Pat Preacher', $plan->plannedPreacher());
    }

    #[Test]
    public function a_passage_must_be_a_bible_reference_or_blank(): void
    {
        $plan = RotaServicePlan::factory()->create(['passage' => 'John 1:1']);

        Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->set('serviceForm.passage', 'something nice')
            ->call('saveService')
            ->assertHasErrors('serviceForm.passage')
            ->set('serviceForm.passage', '')
            ->call('saveService')
            ->assertHasNoErrors();

        $this->assertNull($plan->refresh()->passage);
    }

    #[Test]
    public function a_change_made_by_someone_else_is_not_overwritten(): void
    {
        $plan = RotaServicePlan::factory()->create();
        $mine = Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.reader', 'My reader');

        $this->actingAs(User::factory()->crockenhillAdmin()->create(['name' => 'Bob Admin']));
        Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.leader', 'Their leader')->call('saveService');

        $this->actingAs($this->admin);
        $mine->call('saveService')
            ->assertSet('changedElsewhere', true)
            ->assertSee('Someone else has changed this since you opened it')
            ->assertSee('Bob Admin')
            ->assertSet('serviceForm.reader', 'My reader');
        $this->assertSame(['Their leader', null], [$plan->refresh()->leader, $plan->reader]);

        // Saving again is still refused, until their version has been seen.
        $mine->call('saveService');
        $this->assertNull($plan->refresh()->reader);
        $mine->call('reopen')->assertSet('serviceForm.leader', 'Their leader')
            ->set('serviceForm.reader', 'My reader')->call('saveService');
        $this->assertSame(['Their leader', 'My reader'], [$plan->refresh()->leader, $plan->reader]);
    }

    #[Test]
    public function a_change_to_the_sunday_by_someone_else_is_not_overwritten(): void
    {
        $sunday = RotaSunday::factory()->create();
        $mine = Livewire::test(ManageRota::class)->call('editSunday', $sunday->id)->set('sundayForm.notes', 'Mine');
        Livewire::test(ManageRota::class)->call('editSunday', $sunday->id)->set('sundayForm.notes', 'Theirs')->call('saveSunday');

        $mine->call('saveSunday')->assertSet('changedElsewhere', true);
        $this->assertSame('Theirs', $sunday->refresh()->notes);
    }

    #[Test]
    public function who_last_changed_a_service_is_shown_in_uk_time_and_every_change_is_kept(): void
    {
        $this->travelTo('2027-06-01 12:00:00');
        $plan = RotaServicePlan::factory()->on('2027-06-06')->create(['leader' => 'First']);
        $page = Livewire::test(ManageRota::class);
        $page->call('editService', $plan->id)->set('serviceForm.leader', 'Second')->call('saveService');
        $page->call('editService', $plan->id)->set('serviceForm.leader', '')->call('saveService');

        $page->assertSee('Ann Admin, 1 Jun 2027, 13:00')
            ->call('editService', $plan->id)
            ->assertSee('Leader: First (typed in) → Second (typed in)')
            ->assertSee('Leader: Second (typed in) → blank');
    }

    #[Test]
    public function saving_without_a_change_records_nothing(): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'Same', 'needs_cover' => ['leader', 'reader']]);

        Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->set('serviceForm.needsCover', ['reader', 'leader'])
            ->call('saveService')
            ->assertDispatched('notify', message: 'Nothing had changed');

        $this->assertDatabaseCount('rota_changes', 0);
        $this->assertSame(1, $plan->refresh()->version);
    }

    #[Test]
    public function the_page_runs_across_new_year_and_opens_a_whole_year_from_a_link(): void
    {
        foreach (['2026-01-04', '2026-12-20', '2026-12-27', '2027-01-03', '2027-06-27', '2027-07-04', '2027-12-26'] as $date) {
            RotaSunday::factory()->create(['date' => $date]);
        }

        $page = Livewire::test(ManageRota::class)->assertSee('27 December 2026 to 3 July 2027');
        $this->assertSame(['2026-12-27', '2027-01-03', '2027-06-27'], $this->shown($page));

        // The address used before other dates could be chosen.
        Livewire::withQueryParams(['year' => '2027', 'gaps' => 'true'])->test(ManageRota::class)
            ->assertRedirect(route('admin.rota.index', ['dates' => '2027', 'gaps' => 'true']));
        Livewire::withQueryParams(['year' => ['2027']])->test(ManageRota::class)->assertOk()->assertNoRedirect();
        $linked = Livewire::withQueryParams(['dates' => '2027'])->test(ManageRota::class)->assertSee('1 January to 31 December 2027');
        $this->assertSame(['2027-01-03', '2027-06-27', '2027-07-04', '2027-12-26'], $this->shown($linked));
        $year = Livewire::test(ManageRota::class)->set('chosenYear', '2026');
        $this->assertSame(['2026-01-04', '2026-12-20', '2026-12-27'], $this->shown($year));
    }

    #[Test]
    public function the_dates_move_on_and_back_and_return_to_this_sunday(): void
    {
        $page = Livewire::test(ManageRota::class)
            ->assertSet('dates', '')
            ->call('nextDates')
            ->assertSet('dates', '2027-07-04_2028-01-08')
            ->assertSet('chosenFrom', '2027-07-04')
            ->call('previousDates')
            // Back at the usual view, which goes on following the coming Sunday.
            ->assertSet('dates', '')
            ->call('previousDates')
            ->assertSet('chosenTo', '2026-12-26')
            ->call('thisSunday')
            ->assertSet('dates', '')
            ->set('chosenYear', '2027')->call('nextDates')
            ->assertSet('dates', '2028')->assertSet('chosenYear', '2028')
            ->assertSee('1 January to 31 December 2028');

        $this->travelTo('2027-01-04 12:00:00');
        $page->call('thisSunday')->assertSet('dates', '')->assertSee('3 January to 10 July 2027');
    }

    #[Test]
    public function chosen_dates_include_both_ends_and_are_refused_when_they_make_no_sense(): void
    {
        foreach (['2026-12-27', '2027-01-03', '2027-01-10', '2027-01-17'] as $date) {
            RotaSunday::factory()->create(['date' => $date]);
        }
        $page = Livewire::test(ManageRota::class)
            ->set('chosenFrom', '2026-12-27')->set('chosenTo', '2027-01-10')->call('showChosenDates')
            ->assertHasNoErrors();
        $this->assertSame(['2026-12-27', '2027-01-03', '2027-01-10'], $this->shown($page));

        $page->set('chosenTo', '2026-12-01')->call('showChosenDates')
            ->assertHasErrors('chosenTo')
            ->assertSee('The last date is before the first.')
            ->assertSet('dates', '2026-12-27_2027-01-10');
        $this->assertCount(3, $this->shown($page));

        // Choosing a year instead leaves the mistake behind.
        $page->set('chosenYear', '2027')->assertHasNoErrors()->assertSet('dates', '2027')->assertSet('chosenTo', '2027-12-31');

        $page->set('chosenFrom', '2027-01-04')->set('chosenTo', '2027-01-06')->call('showChosenDates')
            ->assertSee('There is no Sunday from 4 January to 6 January 2027.')
            ->assertDontSee('Add the missing');
    }

    #[Test]
    #[DataProvider('addressesThatCannotBeShown')]
    public function an_address_with_dates_that_make_no_sense_opens_the_usual_view(array $query): void
    {
        Livewire::withQueryParams($query)->test(ManageRota::class)
            ->assertSee('27 December 2026 to 3 July 2027')
            ->assertSet('dates', '');
        $this->assertDatabaseCount('rota_sundays', 0);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function addressesThatCannotBeShown(): array
    {
        return [
            'a year in words' => [['dates' => 'nonsense']],
            'a year far away' => [['dates' => '9999']],
            'the wrong way round' => [['dates' => '2027-02-01_2027-01-01']],
            'one date' => [['dates' => '2027-02-01']],
            'decades' => [['dates' => '2001-02-01_2027-01-01']],
        ];
    }

    #[Test]
    public function adding_a_year_fills_in_every_sunday_and_repeating_it_changes_nothing(): void
    {
        $kept = RotaServicePlan::factory()->on('2028-01-09')->create(['leader' => 'Already here']);

        $page = Livewire::test(ManageRota::class)->set('chosenYear', '2028')
            ->assertSee('Add the missing Sundays, 1 January to 31 December 2028')
            ->call('addSundays')
            ->assertDispatched('notify', message: 'Added 52 Sundays, 1 January to 31 December 2028')
            ->assertDontSee('Add the missing');

        $this->assertSame(RotaDateRange::year(2028)->sundays(), $this->shown($page));
        $this->assertDatabaseCount('rota_service_plans', 106);

        $page->call('addSundays')->assertDispatched('notify', message: 'Every service is on the rota, 1 January to 31 December 2028');
        $this->assertDatabaseCount('rota_sundays', 53);
        $this->assertDatabaseCount('rota_service_plans', 106);
        $this->assertSame(['Already here', 1], [$kept->refresh()->leader, $kept->version]);
    }

    #[Test]
    public function sundays_that_have_passed_are_never_filled_in(): void
    {
        $this->travelTo('2027-12-15 12:00:00');

        Livewire::test(ManageRota::class)->set('chosenYear', '2026')
            ->assertSee('Nothing on the rota, 1 January to 31 December 2026')
            ->assertDontSee('Add the missing')
            ->call('addSundays');
        $this->assertDatabaseCount('rota_sundays', 0);

        $page = Livewire::test(ManageRota::class)->set('chosenYear', '2027')
            ->assertSee('Add the missing Sundays, 15 December to 31 December 2027')
            ->call('addSundays');
        $this->assertSame(['2027-12-19', '2027-12-26'], $this->shown($page));
    }

    #[Test]
    #[DataProvider('peopleWithoutAccess')]
    public function a_visitor_and_a_member_are_refused_when_adding_sundays(bool $signedIn): void
    {
        $page = Livewire::test(ManageRota::class);

        $signedIn ? $this->actingAs(User::factory()->create()) : auth()->logout();

        $page->call('addSundays')->assertForbidden();
        $this->assertDatabaseCount('rota_sundays', 0);
    }

    #[Test]
    public function this_sunday_is_shown_even_when_only_gaps_are(): void
    {
        $covered = ['leader' => 'L', 'preacher_name' => 'P'];
        $coming = RotaServicePlan::factory()->on('2027-01-03')->create($covered);
        RotaServicePlan::factory()->on('2027-01-10')->create($covered);

        $page = Livewire::test(ManageRota::class)->set('gaps', true);
        $this->assertSame([], $this->shown($page));

        $page->call('thisSunday')->assertSet('gaps', true);
        $this->assertSame(['2027-01-03'], $this->shown($page));

        $page->call('nextDates')->assertSet('revealedSundays', []);
        $page->set('gaps', false)->call('previousDates')
            ->assertViewHas('comingId', $coming->rota_sunday_id);
    }

    #[Test]
    public function the_gaps_filter_shows_only_coming_sundays_that_need_somebody(): void
    {
        $this->travelTo('2027-02-10 12:00:00');
        $filled = ['leader' => 'L', 'preacher_name' => 'P'];
        RotaServicePlan::factory()->on('2027-02-07')->create();
        RotaServicePlan::factory()->on('2027-02-14')->create($filled);
        RotaServicePlan::factory()->on('2027-02-21')->create(['leader' => 'L']);
        RotaServicePlan::factory()->on('2027-02-28')->evening()->create([...$filled, 'needs_cover' => ['reader']]);
        RotaServicePlan::factory()->on('2027-03-07')->create(['not_held_here' => true]);

        Livewire::test(ManageRota::class)
            ->set('gaps', true)
            ->assertDontSee('7 February 2027')
            ->assertDontSee('14 February 2027')
            ->assertSee('21 February 2027')
            ->assertSee('28 February 2027')
            ->assertSee('Needs cover')
            ->assertDontSee('7 March 2027');
    }

    #[Test]
    public function a_year_with_nothing_on_the_rota_is_never_called_covered(): void
    {
        foreach ([false, true] as $gaps) {
            Livewire::test(ManageRota::class)
                ->set('gaps', $gaps)
                ->assertSee('Nothing on the rota, 27 December 2026 to 3 July 2027')
                ->assertDontSee('No gaps');
        }
    }

    #[Test]
    #[DataProvider('yearsWithNothingToCheck')]
    public function a_year_with_no_coming_services_held_here_is_never_called_covered(string $date, bool $notHeldHere): void
    {
        $this->travelTo('2027-12-20 12:00:00');
        $sunday = RotaServicePlan::factory()->on($date)->create(['not_held_here' => $notHeldHere])->sunday;
        RotaServicePlan::factory()->evening()->create(['rota_sunday_id' => $sunday->id, 'not_held_here' => $notHeldHere]);

        Livewire::test(ManageRota::class, ['dates' => '2027'])
            ->assertSee($sunday->date->format('j F Y'))
            ->set('gaps', true)
            ->assertSee('No coming services to check, 1 January to 31 December 2027')
            ->assertDontSee('No gaps')
            ->assertDontSee('has a leader and a preacher');
    }

    /** @return array<string, array{string, bool}> */
    public static function yearsWithNothingToCheck(): array
    {
        return ['all past' => ['2027-12-05', false], 'the only one to come is not held here' => ['2027-12-26', true]];
    }

    #[Test]
    public function services_missing_from_the_rota_are_counted_and_never_called_covered(): void
    {
        $this->travelTo('2027-12-15 12:00:00');
        $filled = ['leader' => 'L', 'preacher_name' => 'P'];
        // The evening of the 19th and all of the 26th are missing.
        $sunday = RotaServicePlan::factory()->on('2027-12-19')->create($filled)->sunday;

        $page = Livewire::test(ManageRota::class, ['dates' => '2027'])
            ->assertSee('Not on the rota yet')
            ->assertDontSee('3 coming services')
            ->set('gaps', true)
            ->assertSee('3 coming services are not on the rota yet')
            ->assertSee('No gaps in the services added so far')
            ->assertDontSee('No gaps, ');

        RotaServicePlan::factory()->on('2027-12-26')->create(['leader' => 'L']);
        $page->call('$refresh')
            ->assertSee('2 coming services are not on the rota yet')
            ->assertSee('26 December 2027')
            ->assertDontSee('No gaps');

        // Once every coming Sunday is there, what is offered is the services they lack.
        $page->assertSee('Add the missing services, 15 December to 31 December 2027')->call('addSundays')
            ->assertDontSee('not on the rota yet')
            ->assertDontSee('missing services');
        $this->assertCount(2, $sunday->refresh()->servicePlans);
    }

    #[Test]
    public function no_gaps_is_said_only_once_every_coming_service_is_covered(): void
    {
        $this->travelTo('2027-12-22 12:00:00');
        $filled = ['leader' => 'L', 'preacher_name' => 'P'];
        RotaServicePlan::factory()->on('2027-12-19')->create();
        $morning = RotaServicePlan::factory()->on('2027-12-26')->create($filled);
        $evening = RotaServicePlan::factory()->on('2027-12-26')->evening()->create(['leader' => 'Eve Leader']);

        // One service with a gap keeps the whole Sunday on the page.
        $page = Livewire::test(ManageRota::class, ['dates' => '2027'])->set('gaps', true)->assertDontSee('No gaps');
        $this->assertSame([$morning->rota_sunday_id], array_values($page->viewData('sundays')->modelKeys()));
        $page->assertSeeHtml("editService({$morning->id})")->assertSeeHtml("editService({$evening->id})");

        $evening->update(['preacher_name' => 'P']);
        $page->call('$refresh')
            ->assertSee('No gaps, 1 January to 31 December 2027')
            ->assertSee('Every coming service at Crockenhill has a leader and a preacher, and nobody needs cover.')
            ->assertViewHas('sundays', fn ($sundays): bool => $sundays->isEmpty());

        // The service that is not held here is left out, and the other still counts.
        $evening->update(['not_held_here' => true, 'preacher_name' => null]);
        $page->call('$refresh')->assertSee('No gaps, 1 January to 31 December 2027');

        $page->set('gaps', false)->assertDontSee('No gaps')->assertSee('26 December 2027');
    }

    #[Test]
    #[DataProvider('coverRoles')]
    public function every_role_marked_as_needing_cover_is_a_gap_and_is_nobody_settled(RotaRole $role, array $named): void
    {
        $people = ['leader' => 'L', 'preacher_name' => 'P', 'communion' => true];
        $plan = RotaServicePlan::factory()->create([...$people, ...$named]);
        $this->assertSame([], $plan->rolesToFill());
        $this->assertSame(array_values($named)[0], $plan->settledPerson($role));

        foreach ([$named, array_fill_keys(array_keys($named), null)] as $names) {
            $plan->update([...$people, ...$names, 'needs_cover' => [$role->value]]);
            $this->assertSame([$role], $plan->rolesToFill());
            $this->assertNull($plan->settledPerson($role));
        }

        $plan->update(['not_held_here' => true, 'needs_cover' => []]);
        $this->assertSame([], $plan->rolesToFill());
        $this->assertNull($plan->settledPerson(RotaRole::Reader));
    }

    /** @return array<string, array{RotaRole, array<string, string>}> */
    public static function coverRoles(): array
    {
        return [
            'leader' => [RotaRole::Leader, ['leader' => 'Nam Ed']],
            'preacher' => [RotaRole::Preacher, ['preacher_name' => 'Nam Ed']],
            'reader' => [RotaRole::Reader, ['reader' => 'Nam Ed']],
            'children’s talk' => [RotaRole::ChildrensTalk, ['childrens_talk_speaker' => 'Nam Ed']],
            'mission' => [RotaRole::Mission, ['mission_speaker' => 'Nam Ed']],
            'leading communion' => [RotaRole::CommunionLeader, ['communion_leader' => 'Nam Ed']],
            'praying at communion' => [RotaRole::CommunionPrayer, ['communion_prayer' => 'Nam Ed']],
            'distributing communion' => [RotaRole::CommunionDistribution, ['communion_distribution' => 'Nam Ed']],
        ];
    }

    #[Test]
    public function names_on_the_rota_stay_off_search_the_sitemap_and_members_pages(): void
    {
        config(['church.services.public_from' => '1980-01-01']);
        Page::factory()->create(['area' => PageArea::Church]);
        RotaServicePlan::factory()->on('2026-12-27')->create(['leader' => 'Zebedee Rotaname', 'preacher_name' => 'Zebedee Rotaname']);
        ChurchService::factory()->create(['date' => '2026-12-27', 'service' => 'morning']);

        Livewire::withQueryParams(['q' => 'Zebedee'])->test(SearchSite::class)->assertDontSee('Rotaname');
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('rota');

        $this->actingAs(User::factory()->create());
        foreach ([route('church.services.index'), route('church.services.show', ['2026-12-27', 'morning']), '/', route('calendar.index')] as $url) {
            $this->assertStringNotContainsString('Rotaname', (string) $this->get($url)->getContent(), $url);
        }
    }

    #[Test]
    public function the_leader_and_childrens_talk_speaker_can_be_chosen_from_the_preachers(): void
    {
        $leader = Preacher::factory()->create(['name' => 'Lee Listed']);
        $speaker = Preacher::factory()->create(['name' => 'Tam Listed']);
        $plan = RotaServicePlan::factory()->on('2027-01-03')->create(['leader' => 'Lee Listed']);

        $page = Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->assertSet('serviceForm.leader', 'Lee Listed')
            ->set('serviceForm.leaderId', $leader->id)
            ->set('serviceForm.childrensTalkSpeakerId', $speaker->id)
            ->call('saveService')
            ->assertHasNoErrors();

        $plan->refresh();
        $this->assertSame([$leader->id, 'Lee Listed'], [$plan->leader_preacher_id, $plan->leader]);
        $this->assertSame([$speaker->id, 'Tam Listed'], [$plan->childrens_talk_preacher_id, $plan->childrens_talk_speaker]);

        // A corrected name follows through, and the form keeps a chosen person who is no longer active.
        $leader->update(['name' => 'Lee Renamed', 'is_active' => false]);
        $page->call('$refresh')->assertSee('Lee Renamed')
            ->call('editService', $plan->id)
            ->assertSet('serviceForm.leaderId', $leader->id)
            ->assertSet('serviceForm.leader', null)
            ->assertSeeHtml('<option value="'.$leader->id.'"');

        $leader->delete();
        $this->assertSame([null, 'Lee Listed'], [$plan->refresh()->leader_preacher_id, $plan->plannedLeader()]);
    }

    #[Test]
    public function the_form_suggests_series_already_used_for_that_kind_of_talk(): void
    {
        Sermon::factory()->create(['series' => 'Romans']);
        $plan = RotaServicePlan::factory()->on('2027-01-10')->create(['childrens_talk_series' => 'Parables']);

        Livewire::test(ManageRota::class)
            ->call('editService', $plan->id)
            ->assertViewHas('sermonSeriesSuggestions', ['Romans'])
            ->assertViewHas('talkSeriesSuggestions', ['Parables']);
    }

    #[Test]
    public function a_phone_lists_the_slots_in_order_and_leaves_out_blank_ones_but_leader_and_preacher(): void
    {
        $sunday = RotaServicePlan::factory()->on('2027-01-03')->create([
            'reader' => 'Rae Reader', 'childrens_talk_speaker' => 'Tam Talker', 'needs_cover' => ['mission'],
            'sermon_title' => 'God so loved', 'passage' => 'John 3:16', 'communion' => true,
        ])->sunday;
        RotaServicePlan::factory()->evening()->create(['rota_sunday_id' => $sunday->id, 'prayer_topics' => 'Schools work']);
        RotaServicePlan::factory()->on('2027-01-10')->create();

        $cards = explode('data-rota-cards', Livewire::test(ManageRota::class)->html())[1];

        $this->assertSame(
            ['Leader', 'Children’s talk', 'Mission slot', 'Bible reader', 'Preacher', 'Sermon', 'Passage', 'Communion',
                'Leader', 'Prayer topics', 'Preacher',
                'Leader', 'Preacher'],
            preg_match_all('/<dt[^>]*>([^<]+)</', $cards, $labels) ? $labels[1] : [],
        );
    }

    #[Test]
    public function sundays_before_last_sunday_are_one_step_back(): void
    {
        foreach (['2027-01-31', '2027-02-07', '2027-02-14', '2027-02-21'] as $date) {
            RotaSunday::factory()->create(['date' => $date]);
        }

        // On a Sunday, last Sunday is the one a week ago.
        foreach (['2027-02-17 12:00:00', '2027-02-21 12:00:00'] as $now) {
            $this->travelTo($now);
            $page = Livewire::test(ManageRota::class);
            $this->assertSame(['2027-02-14', '2027-02-21'], $this->shown($page));

            $page->call('previousDates');
            $this->assertSame(['2027-01-31', '2027-02-07'], $this->shown($page));
        }
    }

    #[Test]
    public function a_year_is_shown_in_full_whether_or_not_it_is_over(): void
    {
        foreach (['2026-01-04', '2026-01-11', '2027-01-03', '2027-02-21'] as $date) {
            RotaSunday::factory()->create(['date' => $date]);
        }
        $this->travelTo('2027-02-17 12:00:00');

        $this->assertSame(['2026-01-04', '2026-01-11'], $this->shown(Livewire::test(ManageRota::class, ['dates' => '2026'])));
        $this->assertSame(['2027-01-03', '2027-02-21'], $this->shown(Livewire::test(ManageRota::class, ['dates' => '2027'])));
    }

    #[Test]
    public function the_printed_heading_says_which_dates_and_when_it_was_printed(): void
    {
        $this->travelTo('2027-06-01 23:30:00');
        RotaSunday::factory()->create(['date' => '2027-12-05']);
        RotaSunday::factory()->create(['date' => '2028-01-02']);

        $page = Livewire::test(ManageRota::class)->call('nextDates')
            ->assertSee('Sunday rota, 7 December 2027 to')
            ->assertSee('2 June 2027')
            ->assertDontSee('Only coming Sundays with a gap.')
            ->set('gaps', true)
            ->assertSee('Only coming Sundays with a gap.');
        $page->set('gaps', false)->call('thisSunday');
        // The year is on a date only where it changes, as the range is in the heading.
        $table = fn ($page): string => Str::between($page->html(), 'data-rota-table', 'data-rota-cards');
        $this->assertStringContainsString('>5 Dec<', $table($page));
        $page->set('chosenFrom', '2027-12-01')->set('chosenTo', '2028-01-31')->call('showChosenDates');
        $this->assertStringContainsString('>5 Dec<', $table($page));
        $this->assertStringContainsString('>2 Jan 2028<', $table($page));
    }

    #[Test]
    public function the_table_has_one_row_for_each_sunday_with_its_filled_in_details(): void
    {
        $sunday = RotaServicePlan::factory()->on('2027-01-03')->create(['leader' => 'Lee Leader', 'reader' => 'Rae Reader', 'needs_cover' => ['mission']])->sunday;
        RotaServicePlan::factory()->evening()->create(['rota_sunday_id' => $sunday->id, 'not_held_here' => true, 'not_held_reason' => '5 Churches']);
        RotaSunday::factory()->create(['date' => '2027-01-10']);

        $table = Str::between(Livewire::test(ManageRota::class)->html(), 'data-rota-table', 'data-rota-cards');

        $this->assertSame(2, substr_count($table, 'wire:key="rota-row-'));
        preg_match_all('/<dt[^>]*>([^<]+)</', $table, $labels);
        $this->assertSame(['Mission slot', 'Bible reader'], $labels[1]);
        $this->assertStringContainsString('Lee Leader', $table);
        $this->assertStringContainsString('No service at Crockenhill · 5 Churches', $table);
    }

    #[Test]
    public function a_service_nobody_has_filled_in_asks_for_details_and_others_offer_an_edit(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-17')->create(['communion' => true]);

        $page = Livewire::test(ManageRota::class)->assertSee('Add details');

        $page->call('editService', $plan->id)->set('serviceForm.reader', 'Rae Reader')->call('saveService')
            ->assertDontSee('Add details')
            ->assertSeeInOrder(['service on 17 January 2027', 'Edit']);
    }

    #[Test]
    public function a_new_year_has_communion_on_first_sunday_evenings_and_third_sunday_mornings(): void
    {
        Livewire::test(ManageRota::class)->set('chosenYear', '2027')->call('addSundays');

        $communion = RotaServicePlan::query()->with('sunday')->where('communion', true)->get()
            ->map(fn (RotaServicePlan $plan): string => $plan->sunday->date->toDateString().' '.$plan->service->value)->sort()->values();
        $this->assertCount(24, $communion);
        $this->assertSame(['2027-01-03 evening', '2027-01-17 morning', '2027-02-07 evening', '2027-02-21 morning'], $communion->take(4)->all());
    }

    /** @return list<string> The Sundays on the page */
    private function shown(Testable $page): array
    {
        return array_values($page->viewData('sundays')->map(fn (RotaSunday $sunday): string => $sunday->date->toDateString())->all());
    }
}
