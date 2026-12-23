<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\ChurchServices;

use App\Enums\SermonService;
use App\Livewire\Admin\ChurchServices\ListChurchServices;
use App\Models\ChurchService;
use App\Models\InboundEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\BuildsTestScenarios;

class ListChurchServicesTest extends TestCase
{
    use BuildsTestScenarios;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createVerifiedAdmin();
    }

    #[Test]
    public function admin_can_view_and_filter_services_in_list(): void
    {
        $this->actingAs($this->admin);

        $this->churchServiceScenario()
            ->openLp()
            ->state([
                'date' => '2026-01-12',
                'service' => SermonService::Morning,
                'original_filename' => '2026-01-12 AM.osz',
            ])
            ->create();

        $this->churchServiceScenario()
            ->openLp()
            ->needsReview()
            ->state([
                'date' => '2026-01-19',
                'service' => SermonService::Evening,
                'original_filename' => '2026-01-19 PM.osz',
            ])
            ->create();

        Livewire::test(ListChurchServices::class)
            ->assertSee('Services')
            ->set('serviceFilter', SermonService::Evening->value)
            ->assertSee('2026-01-19 PM.osz')
            ->assertDontSee('2026-01-12 AM.osz')
            ->set('serviceFilter', null)
            ->set('needsReviewFilter', true)
            ->assertSee('2026-01-19 PM.osz')
            ->assertDontSee('2026-01-12 AM.osz');
    }

    #[Test]
    public function list_resets_invalid_sort_input_to_safe_defaults(): void
    {
        $this->actingAs($this->admin);

        $this->churchServiceScenario()
            ->state([
                'date' => '2026-02-01',
                'original_filename' => '2026-02-01 AM.osz',
            ])
            ->create();

        Livewire::test(ListChurchServices::class)
            ->set('sortBy', 'invalid_column')
            ->set('sortDirection', 'sideways')
            ->assertSet('sortBy', 'date')
            ->assertSet('sortDirection', 'desc')
            ->assertSee('2026-02-01 AM.osz');
    }

    #[Test]
    public function it_uses_the_admin_list_shell_with_loading_states(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListChurchServices::class)
            ->assertSeeHtml('wire:loading.class.delay.200ms="opacity-50"');
    }

    #[Test]
    public function list_component_rolls_pending_merge_into_the_needs_review_chip(): void
    {
        $this->actingAs($this->admin);

        $this->churchServiceScenario()
            ->livestream()
            ->state([
                'date' => '2026-03-23',
                'service' => SermonService::Morning,
                'needs_review' => true,
                'pending_structure_merge_source' => 'UPLOAD',
                'import_metadata' => [
                    'pending_structure_merge' => [
                        'created_at' => now()->toIso8601String(),
                        'confidence' => ['current' => 'high', 'incoming' => 'high'],
                        'conflicts' => [],
                        'proposed_items' => [],
                        'classification' => ['auto_merge' => [], 'review_required' => [], 'unmatched_incoming' => []],
                    ],
                ],
            ])
            ->create();

        // needs_review flag + pending merge = 2 attention items rolled up
        Livewire::test(ListChurchServices::class)
            ->assertSee('Needs review (2)')
            ->assertSee('1 plan conflict to resolve · 1 service needs checking');
    }

    #[Test]
    public function hub_shows_rollup_status_chips_for_services_without_runs(): void
    {
        $this->actingAs($this->admin);

        ChurchService::factory()->create([
            'date' => now()->subDays(10)->toDateString(),
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        ChurchService::factory()->create([
            'date' => now()->addDays(10)->toDateString(),
            'service' => SermonService::Evening,
            'needs_review' => false,
        ]);

        Livewire::test(ListChurchServices::class)
            ->assertSee('Awaiting recording')
            ->assertSee('Plan only');
    }

    #[Test]
    public function hub_shows_an_all_caught_up_attention_strip_when_nothing_is_pending(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListChurchServices::class)
            ->assertSee('All caught up');
    }

    #[Test]
    public function hub_folds_attention_items_into_service_groups(): void
    {
        $this->actingAs($this->admin);

        InboundEmail::factory()->create();

        $this->churchServiceScenario()
            ->needsReview()
            ->state(['date' => '2026-01-19', 'service' => SermonService::Evening])
            ->create();

        Livewire::test(ListChurchServices::class)
            ->assertSee('Needs attention')
            ->assertSee('service needs checking')
            ->assertSeeHtml(route('admin.services.show', ChurchService::query()->whereDate('date', '2026-01-19')->firstOrFail()))
            ->assertDontSee('All caught up');
    }

    #[Test]
    public function hub_header_offers_a_single_add_button(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListChurchServices::class)
            ->assertSee('Add')
            ->assertSee('Song catalogue')
            ->assertSeeHtml(route('admin.services.add'));
    }

    #[Test]
    public function hub_hero_picks_the_service_closest_to_today(): void
    {
        $this->actingAs($this->admin);

        $near = ChurchService::factory()->create([
            'date' => now()->addDays(2)->toDateString(),
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        ChurchService::factory()->create([
            'date' => now()->addDays(6)->toDateString(),
            'service' => SermonService::Evening,
            'needs_review' => false,
        ]);

        Livewire::test(ListChurchServices::class)
            ->assertSee('This Sunday')
            ->assertSee($near->date->format('j M Y').' — Morning')
            ->assertSee('Open service');
    }

    #[Test]
    public function hub_hero_tie_breaks_equidistant_services_on_attention(): void
    {
        $this->actingAs($this->admin);

        $flaggedPast = ChurchService::factory()->create([
            'date' => now()->subDays(3)->toDateString(),
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);

        ChurchService::factory()->create([
            'date' => now()->addDays(3)->toDateString(),
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        Livewire::test(ListChurchServices::class)
            ->assertSee($flaggedPast->date->format('j M Y').' — Morning');
    }

    #[Test]
    public function hub_hero_falls_back_to_the_most_recent_past_service(): void
    {
        $this->actingAs($this->admin);

        $old = ChurchService::factory()->create([
            'date' => now()->subDays(30)->toDateString(),
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        ChurchService::factory()->create([
            'date' => now()->subDays(60)->toDateString(),
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        Livewire::test(ListChurchServices::class)
            ->assertSee('Most recent service')
            ->assertSee($old->date->format('j M Y').' — Morning');
    }

    #[Test]
    public function hub_returns_404_when_service_tracking_is_disabled(): void
    {
        config(['service-tracking.enabled' => false]);

        $this->actingAs($this->admin)
            ->get(route('admin.services.index'))
            ->assertNotFound();
    }

    #[Test]
    public function hub_service_type_chips_are_neutral(): void
    {
        $this->actingAs($this->admin);

        $this->churchServiceScenario()
            ->state(['date' => '2026-01-12', 'service' => SermonService::Morning])
            ->create();

        Livewire::test(ListChurchServices::class)
            ->assertSeeHtml('bg-gray-100 text-gray-700')
            ->assertDontSeeHtml('bg-green-100 text-green-800');
    }
}
