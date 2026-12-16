<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\FlagSermonRecutShortening;
use App\Actions\ServiceReview\ConfirmServiceSection;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SectionReviewQuestion;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Queries\ServiceReviewDashboardQuery;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AcceptSermonRecutShorteningTest extends TestCase
{
    use RefreshDatabase;

    private MediaProcessingLog $run;

    private ServiceSection $section;

    protected function setUp(): void
    {
        parent::setUp();

        // A held run is one extraction parked; the factory's random status could be Cancelled, which is never held.
        $this->run = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'processing_metadata' => ['recut_shortening' => [
                'incumbent_sermon_id' => 7,
                'incumbent_sha256' => str_repeat('c', 64),
                'old_duration_seconds' => 2800.0,
                'new_duration_seconds' => 2400.0,
                'held' => true,
            ]],
        ]);
        app(MediaProcessingRunTransitionService::class)->markForManualReview($this->run, FlagSermonRecutShortening::FLAG, 'Held');
        $this->section = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id, 'section_type' => 'sermon', 'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'high', 'review_flags' => [FlagSermonRecutShortening::FLAG]],
        ]);
    }

    #[Test]
    public function confirming_the_sermon_records_the_acceptance_and_resumes_the_run(): void
    {
        $user = User::factory()->create();
        $this->mock(ProcessingRunOrchestrator::class)->shouldReceive('resumeAfterManualReview')->once();

        app(ConfirmServiceSection::class)->execute($this->section->fresh(), SectionReviewQuestion::SermonParts, $user->id);

        $run = $this->run->fresh();
        $acceptance = $run->processing_metadata->toArray()[FlagSermonRecutShortening::ACCEPTANCE_KEY];
        $this->assertSame(str_repeat('c', 64), $acceptance['incumbent_sha256']);
        $this->assertEquals(2400.0, $acceptance['new_duration_seconds']);
        $this->assertSame($user->id, $acceptance['accepted_by_user_id']);
        $this->assertSame(ProcessingStatus::Pending, $run->status);
        $this->assertSame('confirmed', $run->manualReviewMetadata()['status'] ?? null);
    }

    #[Test]
    public function confirming_a_section_without_the_hold_resumes_nothing(): void
    {
        $this->section->update(['metadata' => ['confidence_level' => 'high', 'review_flags' => ['some_other_flag']]]);
        $this->mock(ProcessingRunOrchestrator::class)->shouldNotReceive('resumeAfterManualReview');

        app(ConfirmServiceSection::class)->execute($this->section->fresh(), SectionReviewQuestion::SermonParts, User::factory()->create()->id);

        $this->assertArrayNotHasKey(FlagSermonRecutShortening::ACCEPTANCE_KEY, $this->run->fresh()->processing_metadata->toArray());
    }

    #[Test]
    public function confirm_all_leaves_a_held_recut_for_its_own_comparison(): void
    {
        $this->assertSame('recut comparison required', app(ServiceReviewDashboardQuery::class)->confirmationSkipReason($this->section->fresh()));
    }
}
