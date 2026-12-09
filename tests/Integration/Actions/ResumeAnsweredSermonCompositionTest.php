<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\ServiceReview\ConfirmServiceSection;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\SermonAutoExtractionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A run held because its sermon composition needed a person (plan §4.8, F3): once the operator has
 * answered the composition and confirms the sermon, the run carries on instead of staying held.
 */
class ResumeAnsweredSermonCompositionTest extends TestCase
{
    use RefreshDatabase;

    private MediaProcessingLog $run;

    private ServiceSection $sermon;

    protected function setUp(): void
    {
        parent::setUp();

        // A held run is one extraction parked; the factory's random status could be Cancelled, which is never held.
        $this->run = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
        ]);
        app(MediaProcessingRunTransitionService::class)->markForManualReview(
            $this->run,
            'sermon_composition_review',
            'Resolve the identified sermon sections and uncovered speech before extraction.',
        );
        $this->sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id, 'section_type' => 'sermon', 'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'high', 'review_flags' => [SermonAutoExtractionPolicy::COMPOSITION_REVIEW_FLAG]],
        ]);
    }

    #[Test]
    public function confirming_the_sermon_of_an_answered_composition_resumes_the_run(): void
    {
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();
        $user = User::factory()->create();

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), $user->id);

        $run = $this->run->fresh();
        $this->assertSame(ProcessingStatus::Pending, $run->status);
        $this->assertSame('confirmed', $run->manualReviewMetadata()['status'] ?? null);
    }

    #[Test]
    public function a_composition_that_still_needs_review_keeps_the_run_held(): void
    {
        $this->composes(requiresReview: true);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), User::factory()->create()->id);

        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    #[Test]
    public function confirming_a_song_resumes_nothing(): void
    {
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id, 'section_type' => 'song', 'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'high', 'review_flags' => ['some_other_flag']],
        ]);
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($song->fresh(), User::factory()->create()->id);

        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    #[Test]
    public function a_run_held_for_another_reason_is_left_to_that_reason(): void
    {
        app(MediaProcessingRunTransitionService::class)->markForManualReview($this->run->fresh(), 'service_structure_ensemble_review', 'Held');
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), User::factory()->create()->id);

        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    private function composes(bool $requiresReview): void
    {
        $this->mock(SermonExtractionPlanResolver::class)
            ->shouldReceive('compose')
            ->andReturn(['requires_review' => $requiresReview]);
    }
}
