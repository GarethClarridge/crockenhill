<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\ProcessingStep;
use App\Enums\TalkType;
use App\Jobs\CreateSermonRecord;
use App\Jobs\CreateSermonTranscriptFromService;
use App\Jobs\EnhanceAudio;
use App\Jobs\ExtractAudioFromVideo;
use App\Jobs\ExtractSermon;
use App\Jobs\GenerateRmsLog;
use App\Jobs\IdentifySpeaker;
use App\Jobs\PublishWeeklySermon;
use App\Jobs\SubmitToProcessing;
use App\Jobs\TranscribeFullService;
use App\Jobs\ValidateAudioFile;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingPhaseRegistry;
use App\Services\Processing\ProcessingPhaseResetService;
use App\Services\Processing\ProcessingPipelineBuilder;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * At 14 steps a retry only marked the run for review, while the API answered that it had started; at
 * four more it did a whole service again from the beginning (#1506).
 */
class RetryFromEveryStepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['video'])]
    #[TestWith(['video_auto_trim'])]
    #[TestWith(['livestream'])]
    #[TestWith(['service_audio'])]
    public function a_retry_queues_work_from_every_step_a_run_can_stop_at(string $profile): void
    {
        $steps = [
            ...array_column(ProcessingStep::cases(), 'value'),
            PublishWeeklySermon::STEP,
            'assessing_video_quality',
            'a_step_no_job_writes_any_more',
            null,
        ];

        foreach ($steps as $step) {
            $run = $this->runStoppedAt($profile, $step);
            $before = count(Queue::pushedJobs(), COUNT_RECURSIVE);

            $result = app(UnifiedMediaProcessor::class)->retry($run->processing_id);

            $label = "{$profile} stopped at ".($step ?? 'no step');
            $this->assertTrue($result->success, "{$label}: {$result->message}");
            $this->assertGreaterThan($before, count(Queue::pushedJobs(), COUNT_RECURSIVE), "{$label}: nothing was queued");
            $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status, $label);
        }
    }

    /** @return iterable<string, array{string, string, class-string}> */
    public static function resumePoints(): iterable
    {
        $points = [
            'audio' => [
                'audio_validation_complete' => EnhanceAudio::class,
                'audio_enhancement_complete' => CreateSermonRecord::class,
                'audio_enhancement_skipped' => CreateSermonRecord::class,
                'creating_sermon_record_failed' => CreateSermonRecord::class,
                'cancelled' => ValidateAudioFile::class,
            ],
            'video' => [
                'video_validation_complete' => ExtractAudioFromVideo::class,
                'audio_extraction_complete' => EnhanceAudio::class,
                'audio_enhancement_complete' => CreateSermonRecord::class,
                'audio_enhancement_skipped' => CreateSermonRecord::class,
                'creating_sermon_record_failed' => CreateSermonRecord::class,
            ],
            'video_auto_trim' => [
                'video_validation_complete' => GenerateRmsLog::class,
                'segmenting' => TranscribeFullService::class,
                'extraction_complete' => ExtractSermon::class,
                'creating_sermon_record_failed' => CreateSermonRecord::class,
                'creating_sermon_transcript' => CreateSermonTranscriptFromService::class,
            ],
            'livestream' => [
                'segmenting' => TranscribeFullService::class,
                'extraction_complete' => ExtractSermon::class,
                'sermon_creation' => SubmitToProcessing::class,
                'transcription' => IdentifySpeaker::class,
                'creating_sermon_transcript' => CreateSermonTranscriptFromService::class,
            ],
        ];
        $points['service_audio'] = $points['livestream'];

        foreach ($points as $profile => $steps) {
            foreach ($steps as $step => $job) {
                yield "{$profile} at {$step}" => [$profile, $step, $job];
            }
        }
    }

    /** @param class-string $job */
    #[Test]
    #[DataProvider('resumePoints')]
    public function a_retry_goes_on_from_the_work_the_run_still_owes(string $profile, string $step, string $job): void
    {
        $this->assertTrue(app(UnifiedMediaProcessor::class)->retry($this->runStoppedAt($profile, $step)->processing_id)->success);

        Queue::assertPushed($job, 1);
        $this->assertCount(1, Queue::pushedJobs());
    }

    /** A step a job writes but the enum does not name would be missed by the test above. */
    #[Test]
    public function every_step_a_job_writes_is_named_by_the_enum(): void
    {
        $written = [];

        foreach (glob(app_path('Jobs').'/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all("/'current_step' => '([a-z_]+)'/", $source, $columns);
            preg_match_all("/(?:markAsProcessing|markProcessingRunAsProcessing|updateStep|updateProcessingRunStep|markAsFailed|markProcessingRunAsFailed|markAttemptAsFailed)\([^;]*,\s*'([a-z_]+)',?\s*\)/", $source, $calls);
            $written = [...$written, ...$columns[1], ...$calls[1]];
        }

        $this->assertContains('creating_sermon_transcript', $written);
        $this->assertSame([], array_values(array_filter(
            array_unique($written),
            static fn (string $step): bool => ProcessingStep::tryFrom($step) === null,
        )));
    }

    #[Test]
    public function a_run_cancelled_while_its_retry_is_prepared_is_not_reported_as_started(): void
    {
        $run = $this->runStoppedAt('audio', 'transcribing_audio');
        MediaProcessingLog::updated(static function (MediaProcessingLog $updated): void {
            if ($updated->status === ProcessingStatus::Pending) {
                MediaProcessingLog::query()->whereKey($updated->id)->toBase()->update(['status' => ProcessingStatus::Cancelled->value]);
            }
        });

        $result = app(ProcessingRunOrchestrator::class)->retry($run);

        $this->assertFalse($result->success);
        $this->assertSame('RETRY_NOT_STARTED', $result->errorCode);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_second_retry_made_at_the_same_moment_starts_nothing(): void
    {
        $run = $this->runStoppedAt('audio', 'transcribing_audio');
        $seenByTheSecondRequest = $run->fresh();
        $lock = Cache::lock('processing-retry:'.$run->processing_id, 120);
        $lock->get();

        $this->assertSame('RETRY_IN_PROGRESS', app(ProcessingRunOrchestrator::class)->retry($run)->errorCode);
        Queue::assertNothingPushed();

        $lock->release();
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run)->success);
        $this->assertSame('PROCESSING_NOT_FAILED', app(ProcessingRunOrchestrator::class)->retry($seenByTheSecondRequest)->errorCode);
    }

    #[Test]
    public function a_restart_held_for_a_choice_of_sermon_is_not_reported_as_started(): void
    {
        $run = $this->runStoppedAt('livestream', 'livestream_processing_initiated');
        $orchestrator = Mockery::mock(ProcessingRunOrchestrator::class, [
            app(ProcessingPipelineBuilder::class),
            app(ProcessingPhaseRegistry::class),
            app(ProcessingPhaseResetService::class),
            app(MediaProcessingRunTransitionService::class),
            app(HistoricProcessingThroughput::class),
            app(HistoricStagingContextRegistry::class),
        ])->makePartial();
        $orchestrator->shouldReceive('start')->once()->andReturnUsing(function (MediaProcessingLog $log): bool {
            $log->update([
                'status' => ProcessingStatus::Failed,
                'current_step' => 'manual_review_required',
                'processing_metadata' => ['manual_review' => ['status' => 'required', 'reason_code' => MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT]],
            ]);

            return false;
        });

        $result = $orchestrator->restartHeldRun($run);

        $this->assertFalse($result->success);
        $this->assertSame('SERMON_CHOICE_REQUIRED', $result->errorCode);
    }

    private function runStoppedAt(string $profile, ?string $step): MediaProcessingLog
    {
        $factory = match ($profile) {
            'audio', 'service_audio' => MediaProcessingLog::factory()->audio(),
            'livestream' => MediaProcessingLog::factory()->livestream(),
            default => MediaProcessingLog::factory()->video(),
        };

        $run = $factory->failed()->create([
            'current_step' => $step,
            'processing_intent' => $profile === 'service_audio' ? ProcessingIntent::WholeService : null,
            'sermon_id' => Sermon::factory()->create(['content_type' => TalkType::Sermon])->id,
            'processing_metadata' => $profile === 'video_auto_trim'
                ? ['video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM]
                : [],
        ]);
        $this->assertSame($profile, $run->processingPipelineProfile());

        return $run;
    }
}
