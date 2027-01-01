<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\SourceMediaCapabilities;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Jobs\AnalyzeSegments;
use App\Jobs\AssessSermonVideoQuality;
use App\Jobs\ClassifyServiceAudio;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\CreateSermonRecord;
use App\Jobs\CreateSermonTranscriptFromService;
use App\Jobs\DetectServiceStructure;
use App\Jobs\ExtendSongsOverOwnLyrics;
use App\Jobs\ExtractAudioFromVideo;
use App\Jobs\ExtractSermon;
use App\Jobs\GenerateThumbnail;
use App\Jobs\MarkPlayedRecordings;
use App\Jobs\MatchSongsFromTranscript;
use App\Jobs\MergeSongContinuations;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\ProcessTranscriptWithAI;
use App\Jobs\ProjectLivestreamServiceStructure;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\ProposeSectionTalkTypes;
use App\Jobs\PublishWeeklySermon;
use App\Jobs\SendCompletionNotification;
use App\Jobs\StoreSermonVideo;
use App\Jobs\SubmitToProcessing;
use App\Jobs\TranscribeAudio;
use App\Jobs\TranscribeFullService;
use App\Jobs\TranscribeOutputEdges;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\Processing\ProcessingPhaseRegistry;
use App\Services\Processing\ProcessingPipelineBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class ProcessingPhaseRegistryTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function it_exposes_audio_phases_in_pipeline_order(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $phases = $registry->phasesForPipeline('audio');

        $this->assertSame([
            'initiated_from_livestream',
            'audio_processing_initiated',
            'validating',
            'sermon_creation',
            'transcribing_audio',
            'analyzing_transcript',
            PublishWeeklySermon::STEP,
            'sending_notification',
            'notification_sent',
            'promoting_historic_assets',
            'cleanup',
        ], array_column($phases, 'step'));
    }

    #[Test]
    public function it_maps_manual_review_and_notification_steps_to_registry_progress(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $this->assertSame(
            $registry->progressForStep('manual_review_required'),
            $registry->progressForStep('manual_review_confirmed'),
        );
        $this->assertSame(
            $registry->progressForStep('livestream_processing_initiated'),
            $registry->progressForStep('initiated_from_livestream:abc123'),
        );
        $this->assertSame(
            $registry->progressForStep('livestream_processing_initiated'),
            $registry->progressForStep('restarting_from_beginning'),
        );
        $this->assertSame(
            $registry->progressForStep('sending_notification'),
            $registry->progressForStep('notification_sent'),
        );
    }

    #[Test]
    public function it_prefers_media_specific_progress_mappings_for_shared_step_names(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $videoThumbnail = collect($registry->phasesForPipeline('video'))->firstWhere('step', 'generating_thumbnail')['progress'];
        $livestreamThumbnail = collect($registry->phasesForPipeline('livestream'))->firstWhere('step', 'generating_thumbnail')['progress'];
        $videoQuality = collect($registry->phasesForPipeline('video'))->firstWhere('step', 'assessing_video_quality')['progress'];
        $livestreamQuality = collect($registry->phasesForPipeline('livestream'))->firstWhere('step', 'assessing_video_quality')['progress'];

        $this->assertSame($videoThumbnail, $registry->progressForStep('generating_thumbnail', MediaType::Video));
        $this->assertSame($livestreamThumbnail, $registry->progressForStep('generating_thumbnail', MediaType::Livestream));
        $this->assertSame($videoQuality, $registry->progressForStep('assessing_video_quality', MediaType::Video));
        $this->assertSame($livestreamQuality, $registry->progressForStep('assessing_video_quality', MediaType::Livestream));
    }

    #[Test]
    public function it_retries_livestream_runs_from_the_active_phase_cursor(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'status' => ProcessingStatus::Failed,
            'current_step' => 'transcribing_audio_failed',
        ]);

        $this->assertSame([
            'action' => 'dispatch_livestream_chain',
            'pipeline' => 'livestream',
            'job_offset' => 16,
            'reset_scope' => 'none',
        ], $registry->retryPlanFor($processingLog));
    }

    #[Test]
    public function it_maps_section_publication_preparation_to_a_retryable_livestream_phase(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $processingLog = MediaProcessingLog::factory()->livestream()->create([
            'status' => ProcessingStatus::Failed,
            'current_step' => 'preparing_section_publication_candidates',
        ]);

        $this->assertSame(
            collect($registry->phasesForPipeline('livestream'))->firstWhere('step', 'preparing_section_publication_candidates')['progress'],
            $registry->progressForStep('preparing_section_publication_candidates', MediaType::Livestream),
        );
        $this->assertSame([
            'action' => 'dispatch_livestream_chain',
            'pipeline' => 'livestream',
            'job_offset' => 20,
            'reset_scope' => 'none',
        ], $registry->retryPlanFor($processingLog));
    }

    #[Test]
    public function it_maps_auto_trim_video_runs_to_their_dedicated_pipeline_phases(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $processingLog = MediaProcessingLog::factory()->video()->create([
            'status' => ProcessingStatus::Failed,
            'current_step' => 'audio_enhancement_complete',
            'processing_metadata' => [
                'video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM,
                'trim_requested' => true,
            ],
        ]);

        $this->assertSame(
            collect($registry->phasesForPipeline('video_auto_trim'))->firstWhere('step', 'audio_enhancement')['progress'],
            $registry->progressForLog($processingLog),
        );
        $this->assertSame([
            'action' => 'dispatch_chain',
            'pipeline' => 'video_auto_trim',
            'job_offset' => 9,
            'reset_scope' => 'none',
        ], $registry->retryPlanFor($processingLog));

        foreach (['transcribe_full_service' => 3, 'classify_service_audio' => 4, 'detect_service_structure' => 5] as $step => $expectedOffset) {
            $processingLog->update(['current_step' => $step]);

            $this->assertSame($expectedOffset, $registry->retryPlanFor($processingLog->refresh())['job_offset']);
        }
    }

    #[Test]
    public function it_registry_job_offsets_match_the_actual_pipeline_arrays(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);
        $builder = app(ProcessingPipelineBuilder::class);

        $audioLog = MediaProcessingLog::factory()->audio()->pending()->create();
        $videoLog = MediaProcessingLog::factory()->video()->pending()->create();
        $autoTrimLog = MediaProcessingLog::factory()->video()->pending()->create([
            'processing_metadata' => [
                'video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM,
            ],
        ]);
        $livestreamLog = MediaProcessingLog::factory()->livestream()->pending()->create();

        // Map each pipeline to its job array and the expected first job class at key phase offsets.
        // Only phases with a meaningful retry offset are checked; initiation/validation phases
        // that share offset 0 are not individually asserted.
        $scenarios = [
            [
                'pipeline' => 'audio',
                'jobs' => $builder->buildAudioPipeline($audioLog),
                'expectations' => [
                    // offset => expected job class
                    2 => CreateSermonRecord::class,
                    4 => TranscribeAudio::class,
                    5 => ProcessTranscriptWithAI::class,
                    6 => PublishWeeklySermon::class,
                    7 => SendCompletionNotification::class,
                    8 => PromoteHistoricAssets::class,
                    9 => CleanupTemporaryFiles::class,
                ],
            ],
            [
                'pipeline' => 'video',
                'jobs' => $builder->buildDirectVideoPipeline($videoLog),
                'expectations' => [
                    1 => ExtractAudioFromVideo::class,
                    3 => CreateSermonRecord::class,
                    5 => TranscribeAudio::class,
                    6 => ProcessTranscriptWithAI::class,
                    7 => AssessSermonVideoQuality::class,
                    8 => GenerateThumbnail::class,
                    9 => PublishWeeklySermon::class,
                    10 => SendCompletionNotification::class,
                    11 => PromoteHistoricAssets::class,
                    12 => CleanupTemporaryFiles::class,
                ],
            ],
            [
                'pipeline' => 'video_auto_trim',
                'jobs' => $builder->buildAutoTrimVideoPipeline($autoTrimLog),
                'expectations' => [
                    7 => TranscribeOutputEdges::class,
                    2 => AnalyzeSegments::class,
                    3 => TranscribeFullService::class,
                    4 => ClassifyServiceAudio::class,
                    5 => DetectServiceStructure::class,
                    8 => ExtractSermon::class,
                    9 => CreateSermonRecord::class,
                    11 => CreateSermonTranscriptFromService::class,
                    12 => ProcessTranscriptWithAI::class,
                    13 => AssessSermonVideoQuality::class,
                    14 => GenerateThumbnail::class,
                    15 => PublishWeeklySermon::class,
                    16 => SendCompletionNotification::class,
                    17 => PromoteHistoricAssets::class,
                    18 => CleanupTemporaryFiles::class,
                ],
            ],
            [
                'pipeline' => 'livestream',
                'jobs' => $builder->buildLivestreamChainJobs($livestreamLog),
                'expectations' => [
                    11 => TranscribeOutputEdges::class,
                    0 => AnalyzeSegments::class,
                    1 => TranscribeFullService::class,
                    2 => ClassifyServiceAudio::class,
                    3 => DetectServiceStructure::class,
                    4 => ProjectLivestreamServiceStructure::class,
                    6 => MergeSongContinuations::class,
                    7 => ExtendSongsOverOwnLyrics::class,
                    8 => ProjectLivestreamServiceStructure::class,
                    9 => MarkPlayedRecordings::class,
                    12 => ExtractSermon::class,
                    13 => SubmitToProcessing::class,
                    14 => StoreSermonVideo::class,
                    16 => CreateSermonTranscriptFromService::class,
                    17 => ProcessTranscriptWithAI::class,
                    18 => AssessSermonVideoQuality::class,
                    19 => GenerateThumbnail::class,
                    20 => PrepareSectionPublicationCandidates::class,
                    21 => PublishWeeklySermon::class,
                    22 => SendCompletionNotification::class,
                    23 => PromoteHistoricAssets::class,
                    24 => CleanupTemporaryFiles::class,
                ],
            ],
        ];

        foreach ($scenarios as $scenario) {
            foreach ($scenario['expectations'] as $offset => $expectedClass) {
                $sliced = array_slice($scenario['jobs'], $offset);
                $this->assertNotEmpty($sliced, "No job at offset {$offset} in {$scenario['pipeline']} pipeline");
                $this->assertInstanceOf(
                    $expectedClass,
                    $sliced[0],
                    "Expected {$expectedClass} at offset {$offset} in {$scenario['pipeline']} pipeline, got ".get_class($sliced[0])
                );
            }
        }
    }

    /** #1504: a run whose video was never stored must not resume past the step that stores it. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_run_that_stopped_storing_its_video_resumes_before_that_step(bool $historic): void
    {
        $log = MediaProcessingLog::factory()->livestream()->failed()->create([
            'historic_import_operation_id' => $historic ? $this->createHistoricImportOperation()->id : null,
            'current_step' => 'sermon_submitted',
        ]);

        $plan = app(ProcessingPhaseRegistry::class)->retryPlanFor($log);
        $remaining = array_slice(app(ProcessingPipelineBuilder::class)->buildLivestreamChainJobs($log), $plan['job_offset']);

        $this->assertSame('dispatch_livestream_chain', $plan['action']);
        $this->assertSame(SubmitToProcessing::class, $remaining[0]::class);
        $this->assertSame(StoreSermonVideo::class, $remaining[1]::class);
    }

    /**
     * A service recorded as sound has its own chain: no video assessment or frame thumbnail.
     * Offsets must count over that chain, not the livestream one a blank log builds.
     */
    #[Test]
    public function a_service_cut_as_audio_retries_from_offsets_counted_over_its_own_chain(): void
    {
        $log = MediaProcessingLog::factory()->audio()->failed()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'current_step' => 'preparing_section_publication_candidates',
        ]);

        $this->assertSame('service_audio', $log->processingPipelineProfile());

        $plan = app(ProcessingPhaseRegistry::class)->retryPlanFor($log);
        $chain = app(ProcessingPipelineBuilder::class)->buildLivestreamChainJobs($log);

        $this->assertSame('dispatch_livestream_chain', $plan['action']);
        $this->assertSame('service_audio', $plan['pipeline']);
        $this->assertSame(PrepareSectionPublicationCandidates::class, $chain[$plan['job_offset']]::class);
    }

    #[Test]
    public function a_service_cut_as_audio_that_stopped_at_an_unknown_step_restarts_as_a_service(): void
    {
        $log = MediaProcessingLog::factory()->audio()->failed()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'current_step' => 'some_step_no_phase_names',
        ]);

        $this->assertSame(['action' => 'restart_livestream'], app(ProcessingPhaseRegistry::class)->retryPlanFor($log));
    }

    /** The chain, its progress and the place to retry from all come from one list (#1507). */
    #[Test]
    #[TestWith(['audio', false])]
    #[TestWith(['audio', true])]
    #[TestWith(['video', false])]
    #[TestWith(['video', true])]
    #[TestWith(['video_auto_trim', false])]
    #[TestWith(['video_auto_trim', true])]
    #[TestWith(['livestream', false])]
    #[TestWith(['livestream', true])]
    #[TestWith(['service_audio', false])]
    #[TestWith(['service_audio', true])]
    public function every_step_resumes_at_its_own_job_in_the_chain_the_run_is_given(string $pipeline, bool $historic): void
    {
        $factory = match ($pipeline) {
            'audio', 'service_audio' => MediaProcessingLog::factory()->audio(),
            'livestream' => MediaProcessingLog::factory()->livestream(),
            default => MediaProcessingLog::factory()->video(),
        };
        $log = $factory->failed()->create([
            'historic_import_operation_id' => $historic ? $this->createHistoricImportOperation()->id : null,
            'processing_intent' => $pipeline === 'service_audio' ? ProcessingIntent::WholeService : null,
            'processing_metadata' => $pipeline === 'video_auto_trim'
                ? ['video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM]
                : [],
        ]);
        $this->assertSame($pipeline, $log->processingPipelineProfile());

        $builder = app(ProcessingPipelineBuilder::class);
        $chain = match ($pipeline) {
            'audio' => $builder->buildAudioPipeline($log),
            'video' => $builder->buildDirectVideoPipeline($log),
            'video_auto_trim' => $builder->buildAutoTrimVideoPipeline($log),
            default => $builder->buildLivestreamChainJobs($log),
        };

        foreach ($builder->stepsFor($log) as $step) {
            foreach ([...array_keys($step->progress), ...$step->resumesAfter] as $name) {
                $log->current_step = $name;
                $plan = app(ProcessingPhaseRegistry::class)->retryPlanFor($log);

                if ($step->inChain) {
                    $this->assertSame($step->job::class, $chain[$plan['job_offset'] ?? -1]::class, $name);
                    $this->assertSame($step->resetScope, $plan['reset_scope'] ?? null, $name);
                } else {
                    $this->assertStringStartsWith('restart', $plan['action'], $name);
                }
            }
        }
    }

    /** Its offsets were counted over the chain of a service with a picture, three jobs longer. */
    #[Test]
    public function a_livestream_without_a_picture_resumes_at_the_job_it_stopped_at(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->failed()->create([
            'current_step' => 'preparing_section_publication_candidates',
            'processing_metadata' => ['source_capabilities' => (new SourceMediaCapabilities(true, 0, 'aac', 48000, 2, SourceMediaCapabilities::PICTURE_ABSENT, null, null, 3600.0))->toArray()],
        ]);

        $plan = app(ProcessingPhaseRegistry::class)->retryPlanFor($log);
        $chain = app(ProcessingPipelineBuilder::class)->buildLivestreamChainJobs($log);

        $this->assertSame(PrepareSectionPublicationCandidates::class, $chain[$plan['job_offset'] ?? -1]::class);
    }

    #[Test]
    public function the_progress_of_a_service_without_sound_can_still_be_shown(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->failed()->create([
            'current_step' => 'segmentation',
            'processing_metadata' => ['source_capabilities' => (new SourceMediaCapabilities(false, null, null, null, null, SourceMediaCapabilities::PICTURE_MOVING, 0, 'h264', 3600.0))->toArray()],
        ]);

        $this->assertSame(30, app(ProcessingPhaseRegistry::class)->progressForLog($log));
    }

    #[Test]
    public function livestream_retry_offsets_follow_the_chain(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);
        $builder = app(ProcessingPipelineBuilder::class);

        // Every retryable livestream phase must resume at the job it is
        // anchored to in the chain.
        $stepToJobClass = [
            'project_livestream_service_structure' => ProjectLivestreamServiceStructure::class,
            'match_songs_from_transcript' => MatchSongsFromTranscript::class,
            'extraction' => ExtractSermon::class,
            'cleanup' => CleanupTemporaryFiles::class,
        ];

        $chainClasses = array_map(
            static fn (object $job): string => $job::class,
            $builder->buildLivestreamChainJobs(MediaProcessingLog::factory()->livestream()->make())
        );

        foreach ($stepToJobClass as $step => $jobClass) {
            $log = MediaProcessingLog::factory()->livestream()->create([
                'status' => ProcessingStatus::Failed,
                'current_step' => $step,
            ]);

            $plan = $registry->retryPlanFor($log);

            $this->assertSame('dispatch_livestream_chain', $plan['action'], "step {$step}");
            $this->assertSame(
                array_search($jobClass, $chainClasses, true),
                $plan['job_offset'],
                "Retrying step {$step} must resume at {$jobClass}"
            );
        }
    }

    #[Test]
    public function llm_structure_steps_are_retryable_when_their_jobs_are_in_the_chain(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);

        $log = MediaProcessingLog::factory()->livestream()->create([
            'status' => ProcessingStatus::Failed,
            'current_step' => 'transcribe_full_service',
        ]);

        $plan = $registry->retryPlanFor($log);

        $this->assertSame('dispatch_livestream_chain', $plan['action']);
        $this->assertSame(1, $plan['job_offset']);

        $detectLog = MediaProcessingLog::factory()->livestream()->create([
            'status' => ProcessingStatus::Failed,
            'current_step' => 'detect_service_structure',
        ]);

        $this->assertSame(3, $registry->retryPlanFor($detectLog)['job_offset']);
    }

    #[Test]
    public function structure_detection_retries_from_transcription_when_its_stored_transcript_has_no_cues(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);
        $log = MediaProcessingLog::factory()->livestream()->failed()->create([
            'current_step' => 'detect_service_structure',
        ]);
        $log->putServiceTranscriptPath('service-transcripts/empty.json');

        Storage::disk((string) config('media-processing.storage.transcript_disk', 'local'))
            ->put('service-transcripts/empty.json', json_encode([
                'cues' => [],
                'duration' => 0.0,
                'source' => 'local_whisper',
            ], JSON_THROW_ON_ERROR));

        $plan = $registry->retryPlanFor($log->fresh());
        $transcribePhase = collect($registry->phasesForPipeline('livestream'))
            ->firstWhere('step', 'transcribe_full_service');

        $this->assertSame('dispatch_livestream_chain', $plan['action']);
        $this->assertSame($transcribePhase['job_offset'], $plan['job_offset']);
        $this->assertSame('invalid_service_transcript', $plan['reset_scope']);
    }

    #[Test]
    public function structure_validation_manual_review_retries_from_detection_only(): void
    {
        $registry = app(ProcessingPhaseRegistry::class);
        $log = MediaProcessingLog::factory()->livestream()->failed()->create([
            'current_step' => 'manual_review_required',
            'processing_metadata' => [
                'manual_review' => [
                    'status' => 'required',
                    'reason_code' => 'llm_structure_validation_failed',
                ],
            ],
        ]);

        $plan = $registry->retryPlanFor($log);
        $detectPhase = collect($registry->phasesForPipeline('livestream'))
            ->firstWhere('step', 'detect_service_structure');

        $this->assertSame('dispatch_livestream_chain', $plan['action']);
        $this->assertSame($detectPhase['job_offset'], $plan['job_offset']);
        $this->assertSame('service_structure_validation', $plan['reset_scope']);
    }

    #[Test]
    public function talk_type_retry_starts_at_the_proposal_job_without_upstream_reset(): void
    {
        $throughput = app(HistoricProcessingThroughput::class);
        $this->assertSame('llm', $throughput->stageForStep('propose_section_talk_types'));
        $this->assertSame(config('media-processing.historic_import.stages.llm.queue'), $throughput->queueFor(new ProposeSectionTalkTypes(MediaProcessingLog::factory()->livestream()->make())));
        foreach (['livestream', 'video_auto_trim'] as $profile) {
            $log = MediaProcessingLog::factory()->failed()->create(['processing_type' => $profile === 'livestream' ? 'livestream' : 'video', 'current_step' => 'propose_section_talk_types', 'processing_metadata' => $profile === 'livestream' ? [] : ['video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM]]);
            $plan = app(ProcessingPhaseRegistry::class)->retryPlanFor($log);
            $builder = app(ProcessingPipelineBuilder::class);
            $jobs = $profile === 'livestream' ? $builder->buildLivestreamChainJobs($log) : $builder->buildAutoTrimVideoPipeline($log);
            $this->assertSame(ProposeSectionTalkTypes::class, $jobs[$plan['job_offset']]::class);
            $this->assertSame('none', $plan['reset_scope']);
            $this->assertSame($profile === 'livestream' ? 'dispatch_livestream_chain' : 'dispatch_chain', $plan['action']);
        }
    }
}
