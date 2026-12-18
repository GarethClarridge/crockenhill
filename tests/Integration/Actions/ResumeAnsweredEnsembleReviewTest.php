<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\ServiceReview\ResumeAnsweredEnsembleReview;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A run held for its ensemble questions (plan §4.8, F3): once the answers leave none open and
 * nothing is cut, the run carries on; a cut run waits for `sermons:re-extract --apply-answers`.
 */
class ResumeAnsweredEnsembleReviewTest extends TestCase
{
    use RefreshDatabase;

    private MediaProcessingLog $run;

    protected function setUp(): void
    {
        parent::setUp();

        $this->run = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
        ]);
        app(MediaProcessingRunTransitionService::class)->markForManualReview(
            $this->run,
            ResumeAnsweredEnsembleReview::REASON,
            'Service structure ensemble evidence needs review.',
        );
    }

    #[Test]
    public function answers_that_leave_nothing_to_review_release_the_run(): void
    {
        $this->gate(projectionRefusal: null, requiresReview: false);
        $this->planResolves();
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();

        $this->assertTrue(app(ResumeAnsweredEnsembleReview::class)->execute($this->run, User::factory()->create()->id));

        $run = $this->run->fresh();
        $this->assertSame(ProcessingStatus::Pending, $run->status);
        $this->assertSame('confirmed', $run->manualReviewMetadata()['status'] ?? null);
    }

    #[Test]
    public function a_question_still_open_keeps_the_run_held(): void
    {
        $this->gate(projectionRefusal: null, requiresReview: true);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 600.0,
            'end_time' => 2200.0,
        ]);
        $before = $this->run->fresh()->getAttributes();
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        $this->assertFalse(app(ResumeAnsweredEnsembleReview::class)->execute($this->run, User::factory()->create()->id));
        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
        $this->assertSame($before, $this->run->fresh()->getAttributes());
    }

    #[Test]
    public function sections_that_do_not_yet_carry_the_answers_keep_the_run_held(): void
    {
        $this->gate(projectionRefusal: 'Banked composition/answers are not reflected in projected sections.', requiresReview: false);
        $this->planResolves();
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        $this->assertFalse(app(ResumeAnsweredEnsembleReview::class)->execute($this->run, User::factory()->create()->id));
    }

    #[Test]
    public function a_run_with_cut_media_is_never_released_here(): void
    {
        ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id,
            'section_type' => 'song',
            'extracted_video_path' => 'staging/song.mp4',
        ]);
        $this->gate(projectionRefusal: null, requiresReview: false);
        $this->planResolves();
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        $this->assertFalse(app(ResumeAnsweredEnsembleReview::class)->execute($this->run, User::factory()->create()->id));
        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    #[Test]
    public function a_run_held_for_another_reason_is_left_to_that_reason(): void
    {
        app(MediaProcessingRunTransitionService::class)->markForManualReview($this->run->fresh(), 'sermon_composition_review', 'Held');
        $this->gate(projectionRefusal: null, requiresReview: false);
        $this->planResolves();
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        $this->assertFalse(app(ResumeAnsweredEnsembleReview::class)->execute($this->run, User::factory()->create()->id));
    }

    private function gate(?string $projectionRefusal, bool $requiresReview): void
    {
        $this->mock(EnsembleReviewGate::class, function (MockInterface $gate) use ($projectionRefusal, $requiresReview): void {
            $gate->shouldReceive('projectionRefusal')->andReturn($projectionRefusal);
            $gate->shouldReceive('requiresReview')->andReturn($requiresReview);
        });
    }

    private function planResolves(): void
    {
        $this->mock(SermonExtractionPlanResolver::class)
            ->shouldReceive('resolve')
            ->andReturn(['segments' => [['start_time' => 600.0, 'end_time' => 2200.0]]]);
    }
}
