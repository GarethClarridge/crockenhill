<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Actions\AddRotaSundays;
use App\Data\RotaDateRange;
use App\Enums\RotaRole;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Livewire\Admin\Rota\ManageRota;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\ServiceSection;
use App\Models\User;
use App\Presenters\PlannedServicePresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Mornings that go without a children's talk or mission slot (#1601). */
class RotaMorningSlotsTest extends TestCase
{
    use RefreshDatabase;

    private const array DETAILS = [
        'childrens_talk_speaker' => 'Tam Talker', 'childrens_talk_series' => 'Parables', 'childrens_talk_subject' => 'The lost sheep',
        'mission_speaker' => 'Mel Mission', 'mission_partner' => 'Example Mission',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-01 12:00:00');
        $this->admin = User::factory()->crockenhillAdmin()->create(['name' => 'Ann Admin']);
        $this->actingAs($this->admin);
    }

    #[Test]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function each_slot_is_switched_by_itself_and_one_that_is_off_is_used_nowhere(bool $talk, bool $mission): void
    {
        $plan = $this->plan(['leader' => 'L', 'preacher_name' => 'P', ...self::DETAILS, 'needs_cover' => ['childrens_talk', 'mission']]);

        $this->save($plan, ['hasChildrensTalk' => $talk, 'hasMissionSlot' => $mission]);

        $plan->refresh();
        $this->assertSame([$talk, $mission], [$plan->has_childrens_talk, $plan->has_mission_slot]);
        $this->assertSame(self::DETAILS, $plan->only(array_keys(self::DETAILS)));
        $cover = array_keys(array_filter(['childrens_talk' => $talk, 'mission' => $mission]));
        $this->assertSame($cover, $plan->needs_cover);
        $this->assertSame($cover, array_column($plan->rolesToFill(), 'value'));

        $plan->update(['needs_cover' => []]);
        foreach ([[RotaRole::ChildrensTalk, $talk, 'Tam Talker', 'Tam Talker · Parables · The lost sheep'], [RotaRole::Mission, $mission, 'Mel Mission', 'Mel Mission · Example Mission']] as [$role, $on, $person, $planned]) {
            $this->assertSame([$on, ! $on], [$plan->hasRole($role), $plan->omits($role)]);
            $this->assertSame($on ? [$planned, $person, $person] : [null, null, null], [$plan->planned($role), $plan->namedPerson($role), $plan->settledPerson($role)]);
        }

        $html = Livewire::test(ManageRota::class)->html();
        [$table, $cards] = [Str::between($html, 'data-rota-table', 'data-rota-cards'), Str::after($html, 'data-rota-cards')];
        foreach (['Tam Talker' => $talk, 'The lost sheep' => $talk, 'Mel Mission' => $mission, 'Example Mission' => $mission] as $detail => $on) {
            $this->assertSame([$on, $on], [str_contains($table, $detail), str_contains($cards, $detail)], $detail);
        }
        // The table, which is also what prints, says nothing about a slot that is off.
        $this->assertStringNotContainsString('None this morning', $table);
        $this->assertSame((int) ! $talk + (int) ! $mission, substr_count($cards, 'None this morning'));
    }

    #[Test]
    public function mornings_start_with_both_slots_and_evenings_have_neither(): void
    {
        app(AddRotaSundays::class)->execute(RotaDateRange::year(2027));
        $morning = RotaServicePlan::forService('2027-01-03', SermonService::Morning);
        $evening = RotaServicePlan::forService('2027-01-03', SermonService::Evening);

        foreach ([RotaRole::ChildrensTalk, RotaRole::Mission] as $role) {
            $this->assertSame([true, false], [$morning?->hasRole($role), $morning?->omits($role)]);
            $this->assertSame([false, false], [$evening?->hasRole($role), $evening?->omits($role)]);
        }
        $this->assertFalse($morning?->hasDetails());
        Livewire::test(ManageRota::class)->assertDontSee('None this morning')
            ->call('editService', $evening?->id)
            ->assertDontSee('Children’s talk this morning')
            ->set('serviceForm.hasMissionSlot', false)
            ->call('saveService')
            ->assertDispatched('notify', message: 'Nothing had changed');
        $this->assertTrue($evening?->refresh()->has_mission_slot);
    }

    #[Test]
    public function what_a_browser_sends_for_a_slot_that_is_off_is_neither_checked_nor_saved(): void
    {
        $linked = Preacher::factory()->create(['name' => 'Pru Listed']);
        $plan = $this->plan([...self::DETAILS, 'childrens_talk_preacher_id' => $linked->id, 'has_childrens_talk' => false, 'has_mission_slot' => false]);

        $this->save($plan, [
            'reader' => 'Rae Reader', 'childrensTalkSpeakerId' => 999, 'childrensTalkSpeaker' => 'Sly Swap', 'childrensTalkSeries' => str_repeat('x', 300),
            'childrensTalkTitle' => '', 'missionSpeaker' => 'Sly Swap', 'missionPartner' => str_repeat('x', 300), 'needsCover' => ['mission', 'childrens_talk'],
        ]);

        $plan->refresh();
        $this->assertSame([...self::DETAILS, 'childrens_talk_preacher_id' => $linked->id, 'reader' => 'Rae Reader', 'needs_cover' => []], $plan->only([...array_keys(self::DETAILS), 'childrens_talk_preacher_id', 'reader', 'needs_cover']));
    }

    #[Test]
    public function switching_a_slot_off_and_on_is_in_the_history_and_brings_its_details_back_without_the_cover(): void
    {
        $plan = $this->plan([...self::DETAILS, 'needs_cover' => ['childrens_talk']]);

        $this->save($plan, ['hasChildrensTalk' => false]);
        Livewire::test(ManageRota::class)->call('editService', $plan->id)
            ->assertSet('serviceForm.childrensTalkSpeaker', 'Tam Talker')
            ->assertSet('serviceForm.needsCover', [])
            ->set('serviceForm.hasChildrensTalk', true)
            ->call('saveService')
            ->assertHasNoErrors()
            ->call('editService', $plan->id)
            ->assertSee('Children’s talk slot: on → off')
            ->assertSee('Children’s talk slot: off → on');

        $plan->refresh();
        $this->assertSame([3, 'Tam Talker', []], [$plan->version, $plan->settledPerson(RotaRole::ChildrensTalk), $plan->needs_cover]);
        $this->assertSame(
            [['Children’s talk slot', 'Needs cover'], ['Children’s talk slot']],
            RotaChange::query()->orderBy('id')->get()->map(fn (RotaChange $change): array => array_column($change->changes, 'field'))->all(),
        );
    }

    #[Test]
    public function a_form_opened_before_a_slot_went_off_cannot_bring_it_back(): void
    {
        $plan = $this->plan(self::DETAILS);
        $stale = Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.missionSpeaker', 'Old Copy');

        $this->save($plan, ['hasMissionSlot' => false]);

        $stale->call('saveService')->assertSet('changedElsewhere', true)->assertSee('Mission slot: on → off');
        $this->assertSame([false, 'Mel Mission'], [$plan->refresh()->has_mission_slot, $plan->mission_speaker]);
        $stale->call('reopen')->assertSet('serviceForm.hasMissionSlot', false);
    }

    #[Test]
    public function a_member_cannot_switch_a_slot_off(): void
    {
        $plan = $this->plan([]);
        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.hasMissionSlot', false);

        $this->actingAs(User::factory()->create());
        $page->call('saveService')->assertForbidden();

        $this->assertTrue($plan->refresh()->has_mission_slot);
    }

    #[Test]
    public function the_partner_organisation_is_called_that_everywhere_and_older_history_still_reads(): void
    {
        $plan = $this->plan([]);
        RotaChange::query()->create([...$plan->changeKeys(), 'user_name' => 'Bob', 'changes' => [['field' => 'Mission partner', 'from' => null, 'to' => 'Older Mission']]]);

        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id)
            ->assertSee('Partner organisation')
            ->assertSee('Mission partner: blank → Older Mission')
            ->set('serviceForm.missionPartner', str_repeat('x', 300))
            ->call('saveService')
            ->assertSee('The partner organisation field must not be greater than 255 characters.');

        $page->set('serviceForm.missionPartner', 'Example Mission')->call('saveService')->call('editService', $plan->id)
            ->assertSee('Partner organisation: blank → Example Mission');
    }

    #[Test]
    public function the_service_page_says_a_slot_was_off_and_still_shows_a_talk_that_was_recorded(): void
    {
        $this->plan([...self::DETAILS, 'has_childrens_talk' => false, 'has_mission_slot' => false]);
        $service = ChurchService::factory()->create(['date' => '2027-01-03', 'service' => 'morning']);
        $rows = fn (?MediaProcessingLog $run): array => array_map(
            static fn (array $row): array => [$row['planned'], $row['recorded'], $row['differs']],
            array_column(app(PlannedServicePresenter::class)->rows($service, $run), null, 'label'),
        );
        $none = ['None this morning', null, false];
        $this->assertSame(['Children’s talk' => $none, 'Mission slot' => $none], $rows(null));

        $run = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => '2027-01-03']);
        $talk = ['media_processing_log_id' => $run->id, 'section_type' => ServiceSectionType::ShortTalk];
        ServiceSection::factory()->create([...$talk, 'metadata' => [
            'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
            'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Tam Talker', 'source' => 'manual', 'confidence' => null]],
        ]]);
        ServiceSection::factory()->create([...$talk, 'metadata' => ['talk_type' => ['reviewed' => ['value' => 'partner_update']]]]);

        $this->assertSame([
            'Children’s talk' => ['None this morning', 'Tam Talker', true],
            'Mission slot' => ['None this morning', 'There is a recording', true],
        ], $rows($run->refresh()));
    }

    /** @param array<string, mixed> $attributes */
    private function plan(array $attributes): RotaServicePlan
    {
        return RotaServicePlan::factory()->on('2027-01-03')->create($attributes);
    }

    /** @param array<string, mixed> $fields */
    private function save(RotaServicePlan $plan, array $fields): Testable
    {
        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id);

        foreach ($fields as $field => $value) {
            $page->set("serviceForm.{$field}", $value);
        }

        return $page->call('saveService')->assertHasNoErrors()->assertSet('editingServiceId', null);
    }
}
