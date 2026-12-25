<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\ChurchServices;

use App\Enums\SermonService;
use App\Livewire\Admin\ChurchServices\ListChurchServices;
use App\Livewire\Admin\ChurchServices\ListHeldSermonRuns;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Queries\ReviewInboxQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every run held for sermon review is reachable, oldest service first, without resolving newer
 * entries: the hub's inbox shows only the newest {@see ReviewInboxQuery::SOURCE_CAP} (plan slice 1).
 */
class ListHeldSermonRunsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['service-tracking.enabled' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]));
    }

    #[Test]
    public function every_held_run_is_reachable_beyond_the_inbox_cap(): void
    {
        $count = ReviewInboxQuery::SOURCE_CAP + 12;
        $runs = collect(range(1, $count))->map(fn (int $week): MediaProcessingLog => $this->heldRun(
            Carbon::parse('2019-01-06')->addWeeks($week)->toDateString(),
            'sermon_composition_review',
            "Composition question {$week}.",
        ));

        $component = Livewire::test(ListHeldSermonRuns::class)
            ->assertSee("{$count} held runs");

        $seen = [];
        foreach (range(1, (int) ceil($count / ListHeldSermonRuns::PER_PAGE)) as $page) {
            $component->call('gotoPage', $page);
            foreach ($runs as $run) {
                if (str_contains($component->html(), "Run {$run->id}<")) {
                    $seen[$run->id] = true;
                }
            }
        }

        $this->assertCount($count, $seen);
        $component->call('gotoPage', 1)
            ->assertSee('13 Jan 2019')
            ->assertSee('Composition question 1.')
            ->assertDontSee('Composition question '.$count.'.');
    }

    #[Test]
    public function a_hold_without_a_segment_choice_sends_the_reviewer_to_its_service(): void
    {
        $service = ChurchService::factory()->create(['date' => '2024-03-10', 'service' => SermonService::Evening]);
        $run = $this->heldRun('2024-03-10', 'sermon_section_content_held', 'The sermon section is under a content hold.', $service, SermonService::Evening);

        Livewire::test(ListHeldSermonRuns::class)
            ->assertSee('10 Mar 2024 — Evening')
            ->assertSee('Sermon section held')
            ->assertSee('The sermon section is under a content hold.')
            ->assertSee('Answer on the service page')
            ->assertSeeHtml(route('admin.services.show', $service))
            ->assertSee('Run details')
            ->assertDontSee('Choose the sermon segment');
    }

    #[Test]
    public function a_run_with_a_segment_choice_links_the_choice_and_its_service(): void
    {
        $service = ChurchService::factory()->create(['date' => '2024-03-17', 'service' => SermonService::Morning]);
        $run = $this->heldRun('2024-03-17', 'multiple_qualifying_speech_blocks', 'Several blocks.', $service);

        Livewire::test(ListHeldSermonRuns::class)
            ->assertSee('Choose the sermon segment')
            ->assertSeeHtml(route('admin.recordings.sermon-segment', $run->processing_id))
            ->assertSeeHtml(route('admin.services.show', $service))
            ->assertDontSee('Answer on the service page');
    }

    #[Test]
    public function only_the_shared_held_predicate_is_listed(): void
    {
        $this->heldRun('2024-01-07', 'sermon_composition_review', 'Held and listed.');
        $excluded = $this->heldRun('2024-01-14', 'sermon_composition_review', 'Excluded run.');
        $excluded->update(['processing_metadata' => [...$excluded->processing_metadata->toArray(), 'exclusion' => ['reason' => 'not_a_service']]]);
        $superseded = $this->heldRun('2024-01-21', 'sermon_composition_review', 'Superseded run.');
        $superseded->update(['superseded_at' => now()]);
        MediaProcessingLog::factory()->livestream()->completed()->create(['extracted_date' => '2024-01-28']);

        Livewire::test(ListHeldSermonRuns::class)
            ->assertSee('Held and listed.')
            ->assertDontSee('Excluded run.')
            ->assertDontSee('Superseded run.')
            ->assertSee('1 held run');
    }

    #[Test]
    public function the_reason_filter_narrows_the_list_and_keeps_the_counts(): void
    {
        $this->heldRun('2024-02-04', 'sermon_composition_review', 'A composition hold.');
        $this->heldRun('2024-02-11', 'service_structure_ensemble_review', 'An ensemble hold.');

        Livewire::test(ListHeldSermonRuns::class)
            ->assertSee('Sermon composition (1)')
            ->assertSee('Ensemble disagreement (1)')
            ->set('reasonFilter', 'service_structure_ensemble_review')
            ->assertSee('An ensemble hold.')
            ->assertDontSee('A composition hold.')
            ->call('resetFilters')
            ->assertSee('A composition hold.');
    }

    #[Test]
    public function the_hub_links_the_full_held_list_with_its_uncapped_count(): void
    {
        foreach (range(1, ReviewInboxQuery::SOURCE_CAP + 3) as $week) {
            $this->heldRun(Carbon::parse('2020-01-05')->addWeeks($week)->toDateString(), 'sermon_composition_review', 'Held.');
        }

        Livewire::test(ListChurchServices::class)
            ->assertSee('All '.(ReviewInboxQuery::SOURCE_CAP + 3).' runs held for sermon review')
            ->assertSeeHtml(route('admin.services.held'));
    }

    #[Test]
    public function a_held_run_whose_reason_is_only_in_its_error_text_is_still_listed(): void
    {
        $run = $this->heldRun('2025-03-09', 'no_qualifying_speech_block', 'unused');
        $run->update([
            'processing_metadata' => null,
            'error_message' => 'Manual Review Note: No speech block met the 20-minute sermon threshold.',
        ]);

        Livewire::test(ListHeldSermonRuns::class)
            ->assertSee("Run {$run->id}")
            ->assertSee('Held (older run)')
            ->assertSee('No speech block met the 20-minute sermon threshold.')
            ->assertDontSee('Choose the sermon segment');
    }

    #[Test]
    public function the_page_requires_an_admin(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'email_verified_at' => now()]));

        $this->get(route('admin.services.held'))->assertForbidden();
    }

    private function heldRun(string $date, string $reasonCode, string $message, ?ChurchService $service = null, SermonService $sermonService = SermonService::Morning): MediaProcessingLog
    {
        $run = MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create([
            'extracted_date' => $date,
            'extracted_service' => $sermonService->value,
            'church_service_id' => $service?->id,
        ]);
        $metadata = $run->processing_metadata?->toArray() ?? [];
        $metadata['manual_review'] = [...($metadata['manual_review'] ?? []), 'reason_code' => $reasonCode, 'reason_message' => $message];
        $run->update(['processing_metadata' => $metadata]);

        return $run->refresh();
    }
}
