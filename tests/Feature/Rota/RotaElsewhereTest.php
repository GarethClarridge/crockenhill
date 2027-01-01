<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Enums\PreacherSource;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Livewire\Admin\Sermons\EditSermon;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\RotaServicePlan;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Presenters\PlannedServicePresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The Sunday rota used on the service and sermon pages (#1584). */
class RotaElsewhereTest extends TestCase
{
    use RefreshDatabase;

    private const string DATE = '2024-05-12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->crockenhillAdmin()->create(['is_admin' => true]));
    }

    #[Test]
    public function the_service_page_shows_the_plan_beside_the_record_and_marks_what_differs(): void
    {
        $planned = Preacher::factory()->create(['name' => 'Pat Planned']);
        $this->plan([
            'leader' => 'Lee Leader', 'preacher_id' => $planned->id, 'passage' => 'John 3:16-21',
            'reader' => 'Robin Reader', 'childrens_talk_speaker' => 'Chris Child',
            'mission_speaker' => 'Mel Mission', 'mission_partner' => 'Example Mission', 'communion' => true, 'communion_prayer' => 'Perry Prayer',
        ]);
        $service = $this->service();
        $this->sermon(['preacher_id' => Preacher::factory()->create(['name' => 'Sam Stand-in'])->id, 'reference' => 'John 3']);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Planned on the rota', 'Lee Leader', 'Chris Child', 'Mel Mission · Example Mission', 'Robin Reader', 'Pat Planned', 'Sam Stand-in', 'Different', 'John 3:16-21', 'Yes · Praying at communion: Perry Prayer']);

        $rows = $this->rows($service);
        $this->assertSame(['Preacher'], array_keys(array_filter(array_column($rows, 'differs', 'label'))));
    }

    #[Test]
    public function a_service_the_rota_says_nothing_about_looks_as_it_did(): void
    {
        $service = $this->service();
        Livewire::test(ShowChurchService::class, ['churchService' => $service])->assertDontSee('Planned on the rota');

        $this->plan([]);
        Livewire::test(ShowChurchService::class, ['churchService' => $service])->assertDontSee('Planned on the rota');
    }

    #[Test]
    public function an_other_service_never_matches_the_rota(): void
    {
        $this->plan(['leader' => 'Lee Leader']);

        $this->assertSame([], $this->rows($this->service('other')));
    }

    #[Test]
    public function a_blank_or_unnamed_record_is_not_a_difference(): void
    {
        $this->plan(['preacher_name' => 'Vic Visitor', 'passage' => 'John 3:16']);
        $this->sermon(['preacher_id' => null, 'preacher' => 'Visiting Speaker', 'preacher_source' => PreacherSource::Default, 'reference' => null]);

        $rows = array_column($this->rows($this->service()), null, 'label');
        $this->assertNull($rows['Preacher']['recorded']);
        $this->assertFalse($rows['Preacher']['differs']);
        $this->assertFalse($rows['Passage']['differs']);
    }

    #[Test]
    public function the_same_person_under_a_title_is_not_a_difference_and_another_passage_is(): void
    {
        $this->plan(['preacher_name' => 'Rev. Vic Visitor', 'passage' => 'Romans 8']);
        $this->sermon(['preacher_id' => null, 'preacher' => 'Vic Visitor', 'preacher_source' => PreacherSource::Manual, 'reference' => 'John 3:16']);

        $rows = array_column($this->rows($this->service()), null, 'label');
        $this->assertFalse($rows['Preacher']['differs']);
        $this->assertTrue($rows['Passage']['differs']);
    }

    #[Test]
    public function the_childrens_talk_and_a_service_not_held_here_are_compared_with_the_recording(): void
    {
        $plan = $this->plan(['childrens_talk_speaker' => 'Chris Child', 'mission_speaker' => 'Mel Mission', 'mission_partner' => 'Example Mission']);
        $service = $this->service();
        $run = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => self::DATE]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Sam Stand-in', 'source' => 'manual', 'confidence' => null]],
            ],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'metadata' => [
                'talk_type' => ['reviewed' => ['value' => 'partner_update']],
                'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Mel Mission', 'source' => 'manual', 'confidence' => null]],
            ],
        ]);

        $rows = array_column(app(PlannedServicePresenter::class)->rows($service, $run->refresh()), null, 'label');
        $this->assertSame(['Mel Mission', false], [$rows['Mission slot']['recorded'], $rows['Mission slot']['differs']]);
        $this->assertSame('Sam Stand-in', $rows['Children’s talk']['recorded']);
        $this->assertTrue($rows['Children’s talk']['differs']);
        $this->assertArrayNotHasKey('Status', $rows);

        $plan->update(['not_held_here' => true, 'not_held_reason' => '5 Churches']);
        $rows = array_column(app(PlannedServicePresenter::class)->rows($service, $run), null, 'label');
        $this->assertTrue($rows['Status']['differs']);
        $this->assertFalse(array_column($this->rows($service), null, 'label')['Status']['differs']);
    }

    #[Test]
    #[DataProvider('namedOrNot')]
    public function a_role_needing_cover_is_marked_and_nobody_is_compared_for_it(bool $named): void
    {
        $name = fn (string $name): ?string => $named ? $name : null;
        $plan = $this->plan([
            'leader' => $name('Lee Leader'), 'reader' => $name('Robin Reader'),
            'preacher_name' => $name('Pat Planned'), 'sermon_series' => 'Romans', 'sermon_title' => 'No condemnation', 'passage' => 'Romans 8',
            'childrens_talk_speaker' => $name('Chris Child'), 'childrens_talk_series' => 'Parables', 'childrens_talk_subject' => 'The lost sheep',
            'mission_speaker' => $name('Mel Mission'), 'mission_partner' => 'Example Mission',
            'communion' => true, 'communion_leader' => 'Lou Table', 'communion_prayer' => $name('Perry Prayer'),
            'needs_cover' => ['leader', 'childrens_talk', 'mission', 'reader', 'preacher', 'communion_prayer'],
        ]);
        $service = $this->service();
        $run = $this->recordedTalks(['childrens_talk' => 'Sam Stand-in', 'partner_update' => 'Sid Stand-in']);
        $this->sermon(['preacher_id' => null, 'preacher' => 'Guest Preacher', 'preacher_source' => PreacherSource::Manual, 'reference' => 'John 3:16']);

        $rows = array_column(app(PlannedServicePresenter::class)->rows($service, $run), null, 'label');

        $this->assertSame(['Leader', 'Children’s talk', 'Mission slot', 'Bible reader', 'Preacher'], array_keys(array_filter(array_column($rows, 'needs_cover', 'label'))));
        $this->assertSame(['Passage'], array_keys(array_filter(array_column($rows, 'differs', 'label'))));
        $this->assertSame($name('Pat Planned'), $rows['Preacher']['planned']);
        $this->assertSame('Guest Preacher', $rows['Preacher']['recorded']);
        $this->assertSame(($named ? 'Chris Child · ' : '').'Parables · The lost sheep', $rows['Children’s talk']['planned']);
        $this->assertSame(($named ? 'Mel Mission · ' : '').'Example Mission', $rows['Mission slot']['planned']);
        $this->assertSame('Romans · No condemnation', $rows['Sermon']['planned']);
        $this->assertSame(
            'Yes · Leading communion: Lou Table · Praying at communion: '.($named ? 'Perry Prayer (needs cover)' : 'needs cover'),
            $rows['Communion']['planned'],
        );
        Livewire::test(ShowChurchService::class, ['churchService' => $service])->assertSeeInOrder(['Planned on the rota', 'Leader', 'Needs cover', 'Preacher', 'Needs cover']);
        $this->assertSame(1, $plan->refresh()->version);

        // Once somebody is settled, a different recorded speaker is a difference again.
        $plan->update(['needs_cover' => [], 'preacher_name' => 'Pat Planned', 'childrens_talk_speaker' => 'Chris Child', 'mission_speaker' => 'Mel Mission']);
        $rows = array_column(app(PlannedServicePresenter::class)->rows($service, $run), null, 'label');
        $this->assertSame(['Children’s talk', 'Mission slot', 'Preacher', 'Passage'], array_keys(array_filter(array_column($rows, 'differs', 'label'))));
    }

    /** @return array<string, array{bool}> */
    public static function namedOrNot(): array
    {
        return ['somebody named' => [true], 'nobody named' => [false]];
    }

    #[Test]
    public function a_service_not_held_here_shows_its_status_and_any_recording_but_nobody_planned(): void
    {
        $this->plan(['leader' => 'Lee Leader', 'preacher_name' => 'Pat Planned', 'passage' => 'Romans 8', 'communion' => true, 'needs_cover' => ['reader'], 'not_held_here' => true, 'not_held_reason' => '5 Churches']);
        $service = $this->service();
        $row = ['label' => 'Status', 'planned' => 'No service at Crockenhill · 5 Churches', 'recorded' => null, 'differs' => false, 'needs_cover' => false];
        $this->assertSame([$row], $this->rows($service));

        // A sermon added by hand has no processing run, but was still recorded that day.
        $this->sermon(['reference' => 'John 3:16']);
        $this->assertSame([[...$row, 'recorded' => 'There is a recording', 'differs' => true]], $this->rows($service));
    }

    #[Test]
    public function the_planned_passage_is_offered_and_kept_only_when_saved(): void
    {
        $this->plan(['passage' => 'John 3:16-21']);
        $sermon = $this->sermon(['reference' => null, 'reference_provenance' => null]);

        $page = Livewire::test(EditSermon::class, ['sermon' => $sermon])
            ->assertSee('The rota planned John 3:16-21.')
            ->call('usePlannedPassage')
            ->assertSet('form.reference', 'John 3:16-21')
            ->assertDontSee('The rota planned');
        $this->assertNull($sermon->refresh()->reference);

        $page->call('save')->assertHasNoErrors();
        $this->assertSame('John 3:16-21', $sermon->refresh()->reference);
    }

    #[Test]
    public function the_planned_passage_never_replaces_one_already_there(): void
    {
        $this->plan(['passage' => 'John 3:16-21']);
        $sermon = $this->sermon(['reference' => 'Romans 8:1']);

        Livewire::test(EditSermon::class, ['sermon' => $sermon])
            ->assertDontSee('The rota planned')
            ->call('usePlannedPassage')
            ->assertSet('form.reference', 'Romans 8:1');

        $blank = $this->sermon(['reference' => null, 'reference_provenance' => null]);
        Livewire::test(EditSermon::class, ['sermon' => $blank])
            ->set('form.reference', 'Psalm 23')
            ->call('usePlannedPassage')
            ->assertSet('form.reference', 'Psalm 23');
    }

    #[Test]
    public function the_planned_passage_follows_the_date_and_service_on_the_form(): void
    {
        $this->plan(['passage' => 'John 3:16-21']);
        RotaServicePlan::factory()->on(self::DATE)->evening()->create(['passage' => 'Romans 8:1']);
        $sermon = $this->sermon(['reference' => null, 'reference_provenance' => null]);

        Livewire::test(EditSermon::class, ['sermon' => $sermon])
            ->set('form.service', 'evening')
            ->assertSee('The rota planned Romans 8:1.')
            ->call('usePlannedPassage')
            ->assertSet('form.reference', 'Romans 8:1');

        Livewire::test(EditSermon::class, ['sermon' => $sermon])
            ->set('form.date', 'not a date')
            ->assertDontSee('The rota planned')
            ->set('form.date', '2024-05-19')
            ->assertDontSee('The rota planned')
            ->call('usePlannedPassage')
            ->assertSet('form.reference', null);
    }

    #[Test]
    public function no_passage_is_offered_for_a_talk_or_a_service_not_held_here(): void
    {
        $plan = $this->plan(['passage' => 'John 3:16-21']);
        $talk = $this->sermon(['reference' => null, 'reference_provenance' => null, 'content_type' => TalkType::ChildrensTalk]);
        Livewire::test(EditSermon::class, ['sermon' => $talk])->assertDontSee('The rota planned');

        $plan->update(['not_held_here' => true]);
        $sermon = $this->sermon(['reference' => null, 'reference_provenance' => null]);
        Livewire::test(EditSermon::class, ['sermon' => $sermon])->assertDontSee('The rota planned');
    }

    #[Test]
    public function nothing_from_the_rota_reaches_public_or_members_pages(): void
    {
        config(['church.services.public_from' => '2020-01-01']);
        $plan = $this->plan(['leader' => 'Lee Leader', 'reader' => 'Robin Reader', 'passage' => 'Habakkuk 2:4', 'mission_partner' => 'Example Mission', 'communion' => true, 'communion_leader' => 'Lou Table']);
        $plan->sunday->update(['notes' => 'Private note']);
        $this->service();
        $sermon = $this->sermon(['reference' => null]);
        $path = parse_url((string) $sermon->url, PHP_URL_PATH);

        foreach ([null, User::factory()->create(['is_admin' => false])] as $viewer) {
            $viewer === null ? auth()->logout() : $this->actingAs($viewer);
            foreach (['/', '/christ/sermons', '/church/services', '/church/services/'.self::DATE.'/morning', $path] as $page) {
                $response = $this->followingRedirects()->get((string) $page)->assertOk();
                foreach (['Lee Leader', 'Robin Reader', 'Habakkuk 2:4', 'Example Mission', 'Lou Table', 'Private note'] as $private) {
                    $response->assertDontSee($private);
                }
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    private function plan(array $attributes): RotaServicePlan
    {
        return RotaServicePlan::factory()->on(self::DATE)->create($attributes);
    }

    private function service(string $service = 'morning'): ChurchService
    {
        return ChurchService::factory()->create(['date' => self::DATE, 'service' => $service]);
    }

    /** @param array<string, string> $speakers By talk type */
    private function recordedTalks(array $speakers): MediaProcessingLog
    {
        $run = MediaProcessingLog::factory()->livestream()->create(['extracted_date' => self::DATE]);

        foreach ($speakers as $type => $name) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $run->id,
                'section_type' => ServiceSectionType::ShortTalk,
                'metadata' => [
                    'talk_type' => ['reviewed' => ['value' => $type]],
                    'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => $name, 'source' => 'manual', 'confidence' => null]],
                ],
            ]);
        }

        return $run->refresh();
    }

    /** @param array<string, mixed> $attributes */
    private function sermon(array $attributes): Sermon
    {
        return Sermon::factory()->create(['date' => self::DATE, 'service' => 'morning', 'content_type' => TalkType::Sermon, ...$attributes])->fresh();
    }

    /** @return list<array{label: string, planned: string|null, recorded: string|null, differs: bool, needs_cover: bool}> */
    private function rows(ChurchService $service): array
    {
        return app(PlannedServicePresenter::class)->rows($service, null);
    }
}
