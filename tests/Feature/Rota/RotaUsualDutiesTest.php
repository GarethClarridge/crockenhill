<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Enums\RotaRole;
use App\Livewire\Admin\Rota\ManageRota;
use App\Models\ChurchService;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\User;
use App\Presenters\PlannedServicePresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Reading and communion duties that follow whoever is leading, unless somebody else is named (#1600). */
class RotaUsualDutiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-01 12:00:00');
        $this->actingAs(User::factory()->crockenhillAdmin()->create(['name' => 'Ann Admin']));
    }

    #[Test]
    public function the_leader_reads_unless_somebody_else_is_named(): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'David Typed']);
        $this->assertDuty($plan, RotaRole::Reader, 'David Typed (leading the service)', 'David Typed');

        $plan->update(['leader_preacher_id' => Preacher::factory()->create(['name' => 'Lin Linked'])->id]);
        $this->assertDuty($plan->refresh(), RotaRole::Reader, 'Lin Linked (leading the service)', 'Lin Linked');
        $this->assertTrue($plan->duty(RotaRole::Reader)->isInherited());

        $plan->update(['reader' => 'Lin Linked']);
        $this->assertDuty($plan, RotaRole::Reader, 'Lin Linked', 'Lin Linked');
        $this->assertFalse($plan->duty(RotaRole::Reader)->isInherited());
        $this->assertSame('Lin Linked', $plan->usualPerson(RotaRole::Reader));
    }

    /** @param array<string, mixed> $attributes */
    #[Test]
    #[DataProvider('unsettledLeaders')]
    public function a_leader_who_is_not_settled_reads_nothing_but_a_named_reader_stands(array $attributes, ?string $namedReader): void
    {
        $plan = RotaServicePlan::factory()->create($attributes);
        $this->assertDuty($plan, RotaRole::Reader, null, null);

        $plan->update(['reader' => 'Rae Reader']);
        $this->assertSame($namedReader, $plan->settledPerson(RotaRole::Reader));
    }

    /** @return array<string, array{array<string, mixed>, string|null}> */
    public static function unsettledLeaders(): array
    {
        return [
            'nobody leading' => [[], 'Rae Reader'],
            'leader needs cover' => [['leader' => 'David', 'needs_cover' => ['leader']], 'Rae Reader'],
            'no service here' => [['leader' => 'David', 'not_held_here' => true], null],
            'reading needs cover' => [['leader' => 'David', 'needs_cover' => ['reader']], null],
        ];
    }

    #[Test]
    public function whoever_leads_communion_also_prays_and_in_the_evening_distributes(): void
    {
        $people = ['leader' => 'David', 'preacher_name' => 'Pat', 'communion' => true, 'communion_leader' => 'Lou Table'];
        $morning = RotaServicePlan::factory()->on('2027-01-17')->create($people);
        $evening = RotaServicePlan::factory()->on('2027-01-17')->evening()->create($people);

        foreach ([$morning, $evening] as $plan) {
            $this->assertDuty($plan, RotaRole::CommunionPrayer, 'Lou Table (leading communion)', 'Lou Table');
        }
        $this->assertDuty($morning, RotaRole::CommunionDistribution, null, null);
        $this->assertDuty($evening, RotaRole::CommunionDistribution, 'Lou Table (leading communion)', 'Lou Table');

        // Never the service leader instead, nor somebody still being replaced, nor without communion.
        foreach ([['communion_leader' => null], ['needs_cover' => ['communion_leader']], ['communion' => false]] as $change) {
            $evening->update([...$people, 'needs_cover' => [], ...$change]);
            $this->assertDuty($evening, RotaRole::CommunionPrayer, null, null);
            $this->assertDuty($evening, RotaRole::CommunionDistribution, null, null);
        }
        $evening->update([...$people, 'communion_leader' => null, 'needs_cover' => []]);
        $this->assertDuty($evening, RotaRole::CommunionLeader, null, null);
        $this->assertSame([], $evening->rolesToFill());
    }

    #[Test]
    public function the_form_follows_the_leader_before_saving_and_never_saves_the_usual_person(): void
    {
        $linked = Preacher::factory()->create(['name' => 'Lin Linked']);
        $plan = RotaServicePlan::factory()->on('2027-01-03')->evening()->create(['leader' => 'David Typed', 'communion' => true]);

        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id)
            ->assertSee('David Typed (leading the service)')
            ->assertSee('Whoever is leading communion (nobody yet)')
            ->set('serviceForm.leaderId', $linked->id)
            ->assertSee('Lin Linked (leading the service)')
            ->assertDontSee('David Typed (leading the service)')
            ->set('serviceForm.communionLeader', 'Lou Table')
            ->assertSee('Lou Table (leading communion)')
            ->set('serviceForm.needsCover', ['leader'])
            ->assertSee('Whoever is leading the service (needs cover)')
            ->set('serviceForm.notHeldHere', true)
            ->assertSee('Nobody, as there is no service here')
            ->set('serviceForm.notHeldHere', false)
            ->set('serviceForm.needsCover', [])
            ->call('saveService')->assertHasNoErrors()
            // The table says who follows whom once, and leaves the names out of each row.
            ->assertSee('Where nobody else is named, the leader also reads the Bible')
            ->assertDontSee('Lin Linked (leading the service)')
            ->assertDontSee('Lou Table (leading communion)');

        $this->assertSame([null, null, null], $this->stored($plan));
        $page->call('editService', $plan->id)
            ->assertSee('Lin Linked (leading the service)')
            ->assertSee('Lou Table (leading communion)')
            ->call('saveService')
            ->assertDispatched('notify', message: 'Nothing had changed');
        $this->assertSame([null, null, null], $this->stored($plan));
        $this->assertSame(2, $plan->refresh()->version);
        $this->assertDatabaseCount('rota_changes', 1);
    }

    #[Test]
    public function somebody_named_stays_through_a_change_of_leader_until_cleared(): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'David', 'reader' => 'David']);

        $this->save($plan, ['leader' => 'Lee Leader']);
        $this->assertDuty($plan->refresh(), RotaRole::Reader, 'David', 'David');

        $this->save($plan, ['reader' => ' ']);
        $this->assertNull($plan->refresh()->reader);
        $this->assertDuty($plan, RotaRole::Reader, 'Lee Leader (leading the service)', 'Lee Leader');
    }

    #[Test]
    public function history_tells_a_named_person_from_going_back_to_the_usual_one(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-17')->create(['leader' => 'David', 'communion' => true, 'communion_distribution' => 'Dee']);

        $this->save($plan, ['reader' => 'David']);
        $this->save($plan, ['reader' => null, 'communionDistribution' => null]);

        $this->assertSame([
            [['field' => 'Bible reader', 'from' => 'whoever is leading the service', 'to' => 'David']],
            [
                ['field' => 'Bible reader', 'from' => 'David', 'to' => 'whoever is leading the service'],
                // Mornings have nobody who usually distributes communion.
                ['field' => 'Distributing communion', 'from' => 'Dee', 'to' => null],
            ],
        ], RotaChange::query()->orderBy('id')->get()->map(fn (RotaChange $change): array => $this->lines($change))->all());

        // Without communion nobody takes over the prayer, so the history doesn't say anybody does.
        $this->save($plan, ['communionPrayer' => 'Perry']);
        $this->save($plan, ['communion' => false]);
        $this->assertContains(
            ['field' => 'Praying at communion', 'from' => 'Perry', 'to' => null],
            $this->lines(RotaChange::query()->latest('id')->firstOrFail()),
        );
    }

    #[Test]
    public function going_back_to_the_usual_person_is_refused_after_somebody_elses_change(): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'David', 'reader' => 'Rae Reader']);
        $mine = Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.reader', null);
        $this->save($plan, ['leader' => 'Lee Leader']);

        $mine->call('saveService')->assertSet('changedElsewhere', true);
        $this->assertSame('Rae Reader', $plan->refresh()->reader);

        $mine->call('reopen')->assertSee('Lee Leader (leading the service)')->assertSet('serviceForm.reader', 'Rae Reader');
    }

    #[Test]
    public function a_member_cannot_change_who_reads(): void
    {
        $plan = RotaServicePlan::factory()->create(['leader' => 'David', 'reader' => 'Rae Reader']);
        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id)->set('serviceForm.reader', null);

        $this->actingAs(User::factory()->create());
        $page->call('saveService')->assertForbidden();
        $this->assertSame('Rae Reader', $plan->refresh()->reader);
    }

    #[Test]
    public function the_service_page_says_who_does_a_duty_as_usual(): void
    {
        RotaServicePlan::factory()->on('2027-01-03')->evening()->create([
            'leader' => 'David', 'communion' => true, 'communion_leader' => 'Lou Table', 'communion_prayer' => 'Perry Prayer',
        ]);
        $service = ChurchService::factory()->create(['date' => '2027-01-03', 'service' => 'evening']);

        $rows = array_column(app(PlannedServicePresenter::class)->rows($service, null), 'planned', 'label');

        $this->assertSame('David (leading the service)', $rows['Bible reader']);
        $this->assertSame(
            'Yes · Leading communion: Lou Table · Praying at communion: Perry Prayer · Distributing communion: Lou Table (leading communion)',
            $rows['Communion'],
        );
    }

    private function assertDuty(RotaServicePlan $plan, RotaRole $role, ?string $label, ?string $settled): void
    {
        $this->assertSame($label, $plan->duty($role)->label());
        $this->assertSame($settled, $plan->settledPerson($role));
    }

    /** @param array<string, mixed> $fields */
    private function save(RotaServicePlan $plan, array $fields): Testable
    {
        $page = Livewire::test(ManageRota::class)->call('editService', $plan->id);

        foreach ($fields as $field => $value) {
            $page->set("serviceForm.{$field}", $value);
        }

        return $page->call('saveService')->assertHasNoErrors();
    }

    /** @return list<string|null> */
    private function stored(RotaServicePlan $plan): array
    {
        $plan->refresh();

        return [$plan->reader, $plan->communion_prayer, $plan->communion_distribution];
    }

    /** @return list<array<string, string|null>> Keys in one order, as MySQL sorts them its own way */
    private function lines(RotaChange $change): array
    {
        return array_map(static fn (array $line): array => ['field' => $line['field'], 'from' => $line['from'], 'to' => $line['to']], $change->changes);
    }
}
