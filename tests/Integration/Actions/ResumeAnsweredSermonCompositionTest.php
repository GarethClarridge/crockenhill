<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\ServiceReview\ConfirmServiceSection;
use App\Actions\ServiceReview\ResumeAnsweredSermonComposition;
use App\Actions\ServiceReview\SaveServiceSection;
use App\Actions\ServiceReview\SetOutputEdge;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SectionReviewQuestion;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\SermonAutoExtractionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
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
    public function saving_the_last_answer_rechecks_the_cut_only_with_a_retained_source(): void
    {
        $disk = Storage::fake(config('media-processing.storage.temp_disk', 'local'));
        $this->run->refresh()->update(['source_file_path' => 'service.mp3']);
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();
        $user = User::factory()->create();
        $save = fn () => app(SaveServiceSection::class)->execute(
            $this->sermon->fresh(), [$this->sermon->id => ['title' => 'Sermon']], [], $user->id, SectionReviewQuestion::SermonParts,
        );

        $save();
        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
        $disk->put('service.mp3', 'audio');
        $save();
        $this->assertSame(ProcessingStatus::Pending, $this->run->fresh()->status);
        $save();
    }

    #[Test]
    public function confirming_the_sermon_of_an_answered_composition_resumes_the_run(): void
    {
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();
        $user = User::factory()->create();

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), SectionReviewQuestion::SermonParts, $user->id);

        $run = $this->run->fresh();
        $this->assertSame(ProcessingStatus::Pending, $run->status);
        $this->assertSame('confirmed', $run->manualReviewMetadata()['status'] ?? null);
    }

    #[Test]
    public function a_composition_that_still_needs_review_keeps_the_run_held(): void
    {
        $this->composes(requiresReview: true);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), SectionReviewQuestion::SermonParts, User::factory()->create()->id);

        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    /**
     * Slice 2 (2026-12-10): any section can be what the cut waits on, so confirming a song rechecks the
     * plan too. It resumes nothing while the plan still needs review.
     */
    #[Test]
    public function confirming_a_song_while_the_plan_still_needs_review_resumes_nothing(): void
    {
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id, 'section_type' => 'song', 'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'high', 'review_flags' => ['some_other_flag']],
        ]);
        $this->composes(requiresReview: true);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($song->fresh(), SectionReviewQuestion::Placement, User::factory()->create()->id);

        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    /** The answer that settles a held cut is often on another section: the flagged reading the sermon cut selects. */
    #[Test]
    public function confirming_the_flagged_section_the_cut_waits_on_resumes_the_run_once(): void
    {
        $reading = $this->settledCompositionWaitingOnAFlaggedReading();
        $user = User::factory()->create();
        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), SectionReviewQuestion::SermonParts, $user->id);
        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();

        app(ConfirmServiceSection::class)->execute($reading->fresh(), SectionReviewQuestion::StartPoint, $user->id);
        app(ConfirmServiceSection::class)->execute($reading->fresh(), SectionReviewQuestion::EndPoint, $user->id);
        // Replaying the same answer neither dispatches a second extraction nor loses the confirmation.
        app(ConfirmServiceSection::class)->execute($reading->fresh(), SectionReviewQuestion::EndPoint, $user->id);

        $run = $this->run->fresh();
        $this->assertFalse($run->requiresManualSermonReview());
        $this->assertSame('confirmed', $run->manualReviewMetadata()['status'] ?? null);
        $this->assertFalse($reading->fresh()->needs_manual_review);
    }

    /** A sermon edge set by ear on a held run is an answer the plan reads, so it rechecks the run. */
    #[Test]
    public function setting_the_held_sermons_edge_rechecks_the_run(): void
    {
        $this->run->update(['duration' => 3600.0]);
        $this->sermon->update(['start_time' => 600.0, 'end_time' => 2400.0, 'duration' => 1800.0]);
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();
        $user = User::factory()->create();

        app(SetOutputEdge::class)->execute($this->sermon->fresh(), 'end', '2390', $user->id);
        app(SetOutputEdge::class)->execute($this->sermon->fresh(), 'end', '2390', $user->id);

        $this->assertFalse($this->run->fresh()->requiresManualSermonReview());
        $this->assertSame(2390.0, OutputEdgeAnswers::recordsOf($this->sermon->fresh())['end']['time'] ?? null);
    }

    /**
     * Service review backlog plan, December 10 journey 1: the answer confirms the hold before the chain
     * is queued. A queue that refuses the chain must leave the run held, or the saved answer can never
     * resume it again.
     */
    #[Test]
    public function a_chain_the_queue_refuses_leaves_the_run_held_for_the_same_answer(): void
    {
        $this->composes(requiresReview: false);
        Bus::shouldReceive('chain')->andThrow(new RuntimeException('Connection refused'));
        $user = User::factory()->create();

        try {
            app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), SectionReviewQuestion::SermonParts, $user->id);
            $this->fail('The refused dispatch should reach the operator.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Connection refused', $exception->getMessage());
        }

        $run = $this->run->fresh();
        $this->assertTrue($run->requiresManualSermonReview());
        $this->assertSame('sermon_composition_review', $run->manualReviewMetadata()['reason_code'] ?? null);
    }

    /** Two requests that both saw the hold: only one may confirm it and queue an extraction. */
    #[Test]
    public function two_answers_that_both_saw_the_hold_queue_one_extraction(): void
    {
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();
        $first = $this->run->fresh();
        $second = $this->run->fresh();
        $user = User::factory()->create();

        $this->assertTrue(app(ResumeAnsweredSermonComposition::class)->recheck($first, $user->id));
        $this->assertFalse(app(ResumeAnsweredSermonComposition::class)->recheck($second, $user->id));
    }

    #[Test]
    public function a_run_held_for_another_reason_is_left_to_that_reason(): void
    {
        app(MediaProcessingRunTransitionService::class)->markForManualReview($this->run->fresh(), 'service_structure_ensemble_review', 'Held');
        $this->composes(requiresReview: false);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), SectionReviewQuestion::SermonParts, User::factory()->create()->id);

        $this->assertTrue($this->run->fresh()->requiresManualSermonReview());
    }

    /**
     * Slice 2 (2026-12-09): a settled composition can still fail a later extraction check. Resuming it
     * re-ran extraction only to park again on the same check; the hold now names that check instead.
     */
    #[Test]
    public function a_settled_composition_whose_cut_still_fails_stays_held_and_names_the_blocker(): void
    {
        $reading = $this->settledCompositionWaitingOnAFlaggedReading();
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($this->sermon->fresh(), SectionReviewQuestion::SermonParts, User::factory()->create()->id);

        $run = $this->run->fresh();
        $this->assertFalse(app(SermonExtractionPlanResolver::class)->compose($run, persist: false)['requires_review']);
        $this->assertTrue($run->requiresManualSermonReview());
        $this->assertStringContainsString("Section {$reading->id} (bible reading) is flagged for review", $run->manualReviewMetadata()['reason_message']);
        $this->assertSame($reading->id, $run->manualReviewMetadata()['blockers'][0]['section_id'] ?? null);
    }

    /** A sermon whose composition selects a reading the ensemble disagrees on: the real resolver holds the cut on that reading. */
    private function settledCompositionWaitingOnAFlaggedReading(): ServiceSection
    {
        $this->run->update(['duration' => 3600.0]);
        $this->sermon->update(['start_time' => 600.0, 'end_time' => 2400.0, 'duration' => 1800.0]);

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id, 'section_type' => 'bible_reading', 'needs_manual_review' => true,
            'start_time' => 400.0, 'end_time' => 600.0, 'duration' => 200.0,
            'metadata' => ['confidence_level' => 'high', 'review_flags' => [ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES]],
        ]);
    }

    private function composes(bool $requiresReview): void
    {
        $this->mock(SermonExtractionPlanResolver::class)
            ->shouldReceive('resolve')
            ->andReturn(['mode' => 'single_span', 'source' => 'service_sections', 'segments' => [['start_time' => 0.0, 'end_time' => 60.0]],
                'metadata' => ['requires_review' => $requiresReview, 'reason' => $requiresReview ? 'sermon_composition_review' : null, 'risks' => []]]);
    }
}
