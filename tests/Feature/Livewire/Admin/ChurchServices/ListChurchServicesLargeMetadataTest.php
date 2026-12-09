<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\ChurchServices;

use App\Enums\SermonService;
use App\Livewire\Admin\ChurchServices\ListChurchServices;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A historic import can leave `import_metadata` larger than MySQL's default
 * 256 KB sort buffer. The services hub must not sort rows carrying that column,
 * or MySQL fails with error 1038 "Out of sort memory".
 */
class ListChurchServicesLargeMetadataTest extends TestCase
{
    use RefreshDatabase;

    /** Larger than MySQL's default `sort_buffer_size` of 262,144 bytes. */
    private const OVERSIZED_PADDING_BYTES = 300_000;

    protected function setUp(): void
    {
        parent::setUp();

        config(['service-tracking.enabled' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]));
    }

    #[Test]
    public function the_hub_renders_when_the_latest_past_service_has_oversized_import_metadata(): void
    {
        $this->createServiceWithOversizedMetadata(now()->subMonths(2)->startOfWeek()->toDateString(), 'hero-run');

        Livewire::test(ListChurchServices::class)
            ->assertOk()
            ->assertViewHas('heroService', fn (?ChurchService $hero): bool => $hero !== null);
    }

    #[Test]
    public function the_hub_sorts_by_source_when_a_service_has_oversized_import_metadata(): void
    {
        $this->createServiceWithOversizedMetadata(now()->subMonths(2)->toDateString(), 'sorted-run');

        Livewire::test(ListChurchServices::class)
            ->call('sort', 'source')
            ->assertOk()
            ->assertSet('sortBy', 'source');
    }

    #[Test]
    public function rows_still_match_runs_through_the_import_metadata_projection(): void
    {
        $service = $this->createServiceWithOversizedMetadata(now()->subMonths(2)->toDateString(), 'projection-run');

        MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => 'projection-run',
            'extracted_date' => '1990-01-01',
            'extracted_service' => SermonService::Evening->value,
        ]);

        Livewire::test(ListChurchServices::class)
            ->assertViewHas('rollups', fn (array $rollups): bool => ($rollups[$service->id]['run_count'] ?? null) === 1);
    }

    #[Test]
    public function the_review_inbox_renders_a_held_run_with_oversized_processing_metadata(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create();
        $run->forceFill([
            'processing_metadata' => [
                ...($run->processing_metadata?->toArray() ?? []),
                'padding' => str_repeat('x', self::OVERSIZED_PADDING_BYTES),
            ],
        ])->save();

        Livewire::test(ListChurchServices::class)
            ->assertOk()
            ->assertViewHas('attentionShown', fn (int $shown): bool => $shown >= 1);
    }

    private function createServiceWithOversizedMetadata(string $date, string $projectionProcessingId): ChurchService
    {
        return ChurchService::factory()->create([
            'date' => $date,
            'service' => SermonService::Morning,
            'source' => 'openlp',
            'import_metadata' => [
                'livestream_projection' => ['processing_id' => $projectionProcessingId],
                'padding' => str_repeat('x', self::OVERSIZED_PADDING_BYTES),
            ],
        ]);
    }
}
