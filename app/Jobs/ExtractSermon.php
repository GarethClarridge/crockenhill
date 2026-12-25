<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\AcceptSermonRecutShortening;
use App\Actions\FlagSermonAudioLengthMismatch;
use App\Actions\FlagSermonAudioLoudnessMissed;
use App\Actions\FlagSermonAudioPartUntreated;
use App\Actions\FlagSermonAudioSpeechNearNoise;
use App\Actions\FlagSermonRecutShortening;
use App\Actions\FlagSermonRunsIntoRecordingEnd;
use App\Actions\TrimSermonLeadingQuiet;
use App\Data\ServiceSectionMetadata;
use App\Data\ServiceSermonAbsence;
use App\Data\ServiceStructure;
use App\Enums\AudioProfile;
use App\Mail\ManualReviewRequired;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\AudioSpanPair;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Media\Audio\AudioTreatmentSettings;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\ProcessingNotificationRouter;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\RequiredMediaOutputs;
use App\Services\Processing\SermonMetadataIntegrationService;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Sermon\BetterSermonRecording;
use App\Services\Sermon\PublicSermonProtection;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Services\Sermon\SermonHoldBlockers;
use App\Support\ChurchServiceProcessingTimeline;
use App\Support\MediaProcessingVersion;
use App\Traits\DetectsStorageType;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExtractSermon extends ProcessingJob implements ShouldQueue
{
    use DetectsStorageType, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 3600;

    /**
     * How far a fresh probe may sit from the recorded stored duration before the
     * cut counts as changed. See {@see self::authoriseReplacementIfCutChanged()}.
     */
    private const StoredVideoToleranceSeconds = 0.5;

    public function __construct(
        private MediaProcessingLog $processingLog
    ) {}

    public function handle(
        VideoExtractionService $videoExtractor,
        VideoStorageService $storageService,
        StorageAdapterHelper $storageHelper,
        SermonExtractionPlanResolver $planResolver,
        ExtractedMediaDurationProbe $durationProbe,
    ): void {
        try {
            $processingLog = $this->processingLog->fresh();
            if (! $processingLog instanceof MediaProcessingLog) {
                throw new \Exception('Processing log not found in database');
            }

            $this->processingLog = $processingLog;
            $this->startProcessingJob($this->processingLog, $this->job ?? null, $this->attempts());

            if ($this->processingLog->isCancelled()) {
                $this->logStepSkipped(ChurchServiceProcessingTimeline::EXTRACT_SERMON, 'Processing cancelled');

                Log::info('ExtractSermon job skipped: processing cancelled', [
                    'processing_id' => $this->processingLog->processing_id,
                ]);

                return;
            }

            $this->logStepStart(ChurchServiceProcessingTimeline::EXTRACT_SERMON);

            // Update status to show sermon extraction is starting
            $this->markProcessingRunAsProcessing($this->processingLog, 'extraction');

            app(PrepareOutputEdgeEvidence::class)->renewJoinCheck($this->processingLog);
            $this->processingLog->refresh();

            // Recorded before the plan is made, so a run parked here shows the questions its composition asks.
            $planResolver->persistComposition($this->processingLog);
            $extractionPlan = $planResolver->resolve($this->processingLog);
            if (app(EnsembleReviewGate::class)->requiresReview($this->processingLog, $extractionPlan['segments'])) {
                $reason = 'Service structure ensemble evidence needs review before any sermon extraction or no-sermon conclusion.';
                $this->markProcessingRunForManualReview($this->processingLog, 'service_structure_ensemble_review', $reason);
                $this->processingLog->refresh();
                $this->notifyManualReviewRequired($reason, []);
                $this->keepSectionCandidatePreparation();
                $this->logStepSkipped(ChurchServiceProcessingTimeline::EXTRACT_SERMON, $reason);

                return;
            }

            if ($this->concludeWithoutSermon()) {
                return;
            }

            $extractionPlan = $this->guardAutoExtractionPolicy($extractionPlan);

            if ($extractionPlan === null) {
                $this->logStepSkipped(ChurchServiceProcessingTimeline::EXTRACT_SERMON, 'Awaiting manual sermon review');

                return;
            }

            // The video's spans before the late edge edits below, so the MP3's list can follow each one (J4b).
            $plannedSegments = $extractionPlan['segments'];

            // R1: a sermon running into digital padding is cut at its last sound, and its ending judged.
            $endsAtLastSound = app(FlagSermonRunsIntoRecordingEnd::class)($this->processingLog, $extractionPlan['segments']);

            if ($endsAtLastSound !== null) {
                $lastSpan = count($extractionPlan['segments']) - 1;
                $extractionPlan['segments'] = array_map(
                    static fn (array $span, int $index): array => $index === $lastSpan
                        ? ['start_time' => $span['start_time'], 'end_time' => $endsAtLastSound]
                        : $span,
                    $extractionPlan['segments'],
                    array_keys($extractionPlan['segments']),
                );
            }

            // A service with no moving picture is cut as its MP3 alone (decided from the
            // source's probed capabilities); a recording in parts is cut at its joins.
            $withVideo = app(RequiredMediaOutputs::class)->requiresMainVideo($this->processingLog);

            // A cut that opens on many near-silent seconds starts just ahead of the voice; on video a seam stays whole.
            foreach (app(TrimSermonLeadingQuiet::class)->forSpans($this->processingLog, $extractionPlan['segments'], keepTouchingStarts: $withVideo) as $index => $startsAtVoice) {
                $extractionPlan['segments'][$index] = ['start_time' => $startsAtVoice, 'end_time' => $extractionPlan['segments'][$index]['end_time']];
            }

            // J4b: a video run's MP3 may take out a long no-voice gap between parts the video keeps whole.
            $audioSegments = $this->audioSegmentsFor($extractionPlan, $plannedSegments);

            $firstSegment = $extractionPlan['segments'][0] ?? null;
            if (! is_array($firstSegment)) {
                throw new \Exception('Invalid sermon extraction plan: no extraction segments were resolved');
            }

            $plannedDuration = $this->totalPlannedDuration($extractionPlan['segments']);
            $this->recordExtractionPlanAudit($extractionPlan);

            if (app(PublicSermonProtection::class)->hold($this->processingLog)) {
                $this->chained = [];
                $this->logStepSkipped(ChurchServiceProcessingTimeline::EXTRACT_SERMON, 'Awaiting a choice: the service already has a sermon from another recording');

                return;
            }

            if ($this->concludeWithAdoptedSermon($plannedDuration)) {
                return;
            }

            Log::info('Starting sermon extraction', [
                'processing_id' => $this->processingLog->processing_id,
                'sermon_start_time' => $firstSegment['start_time'],
                'sermon_end_time' => $firstSegment['end_time'],
                'bounds_source' => $extractionPlan['source'],
                'mode' => $extractionPlan['mode'],
                'segment_count' => count($extractionPlan['segments']),
            ]);

            // Measured before anything is written: a re-cut must never be compared with itself.
            $incumbentRecording = app(FlagSermonRecutShortening::class)->measureIncumbent($this->processingLog);

            $tempDisk = (string) config('media-processing.storage.temp_disk', 'local');
            $isS3TempDisk = $this->isS3Disk($tempDisk);
            $sourceFilePath = $this->requireSourceFilePath();

            if ($isS3TempDisk) {
                if (! Storage::disk($tempDisk)->exists($sourceFilePath)) {
                    throw new \Exception('Original video file not found on S3: '.$sourceFilePath);
                }

                $videoPath = $storageHelper->downloadToTemp(
                    $sourceFilePath,
                    $tempDisk,
                    'local',
                    'temp/extraction'
                );
            } else {
                $videoPath = Storage::disk($tempDisk)->path($sourceFilePath);

                // Wait for file to be available (handles async upload/storage delays)
                $maxAttempts = 5;
                $attempt = 0;
                while (! file_exists($videoPath) && $attempt < $maxAttempts) {
                    $attempt++;
                    Log::warning('Video file not yet available, waiting...', [
                        'processing_id' => $this->processingLog->processing_id,
                        'attempt' => $attempt,
                        'expected_path' => $videoPath,
                    ]);
                    sleep(2);
                }

                if (! file_exists($videoPath)) {
                    throw new \Exception('Original video file not found after waiting: '.$videoPath);
                }
            }

            try {
                /**
                 * One encode makes both files: every part's sound normalised on its own
                 * (a quiet reading must not stay 20 LU under the sermon it joins), and
                 * the MP3 split from that same treated sound, never transcoded from the
                 * AAC. It is the video's whole audio track by construction: the MP3 used
                 * to be cut again, and 12 historic sermons lost their closing words.
                 */
                // Where the MP3's spans differ from the video's, the video is cut without its MP3 and the MP3 is
                // made in a second, audio-only call: the path audio-only runs already use.
                $splitMp3 = $withVideo && $audioSegments !== null;
                $media = $videoExtractor->extractMedia(
                    $videoPath,
                    $extractionPlan['mode'] === 'concat_spans'
                        ? $extractionPlan['segments']
                        : [['start_time' => (float) $firstSegment['start_time'], 'end_time' => (float) $firstSegment['end_time']]],
                    AudioProfile::Speech,
                    $this->processingLog->processing_id.'_sermon.mp4',
                    treatmentOverrides: AudioTreatmentSettings::overridesFor($this->processingLog, AudioProfile::Speech),
                    withPublicAudio: ! $splitMp3,
                    withVideo: $withVideo,
                    sourceMap: $this->processingLog->serviceSourceMap(),
                    speechRun: $this->processingLog,
                );
                $audioMedia = $splitMp3
                    ? $videoExtractor->extractMedia(
                        $videoPath,
                        $audioSegments,
                        AudioProfile::Speech,
                        $this->processingLog->processing_id.'_sermon.mp4',
                        treatmentOverrides: AudioTreatmentSettings::overridesFor($this->processingLog, AudioProfile::Speech),
                        withPublicAudio: true,
                        withVideo: false,
                        sourceMap: $this->processingLog->serviceSourceMap(),
                        speechRun: $this->processingLog,
                    )
                    : $media;

                if ($withVideo) {
                    $sermonVideoPath = $media->requireVideoPath();
                    $observedDuration = $durationProbe->durationOf(Storage::disk($tempDisk)->path($sermonVideoPath));
                } else {
                    $sermonVideoPath = null;
                    $observedDuration = $media->audioOnlySeconds();
                }

                $audioExtractionResult = $videoExtractor->storePublicAudio(
                    (string) $audioMedia->audioPath,
                    self::publicAudioFilename($this->processingLog->processing_id, $incumbentRecording),
                );

                $sermonAudioPath = $audioExtractionResult['audio_path'];
            } finally {
                // Clean up temporary S3 download file if we created one
                if ($isS3TempDisk) {
                    $storageHelper->cleanupTempFile($videoPath);
                }
            }

            // DEFENSIVE: Verify audio file actually exists before storing path in database
            $audioFullPath = $audioExtractionResult['full_path'];
            $audioFileExists = $this->verifyAudioFileExists($storageService, $sermonAudioPath, $audioFullPath);

            if (! $audioFileExists) {
                throw new \Exception("Audio extraction claimed success but file does not exist: {$audioFullPath}");
            }

            Log::info('Audio file existence verified before database update', [
                'processing_id' => $this->processingLog->processing_id,
                'audio_path' => $sermonAudioPath,
                'full_path' => $audioFullPath,
                'file_exists' => $audioFileExists,
                'verification_method' => $this->isS3Path($audioFullPath) ? 's3_storage' : 'local_filesystem',
            ]);

            $audioDuration = $this->measuredAudioDuration($durationProbe, $audioFullPath);
            // Each file against its own planned length: the MP3 is the video's less the gap J4b took out.
            $removedForMp3 = $audioSegments === null ? 0.0 : $plannedDuration - $this->totalPlannedDuration($audioSegments);
            (new FlagSermonAudioLengthMismatch)($this->processingLog, $observedDuration - $removedForMp3, $audioDuration);
            (new FlagSermonAudioPartUntreated)($this->processingLog, $audioMedia);
            (new FlagSermonAudioLoudnessMissed)($this->processingLog, $audioMedia);
            (new FlagSermonAudioSpeechNearNoise)($this->processingLog, $audioMedia);
            $shortening = app(FlagSermonRecutShortening::class)($this->processingLog, $audioDuration ?? $observedDuration, $incumbentRecording, $audioSegments ?? $extractionPlan['segments']);

            /**
             * Read before the update: the trim block about to be overwritten is
             * the only record of what the stored video was cut from on runs that
             * predate the stored_video signature.
             */
            $supersededVideoDuration = $this->processingLog->storedSermonVideoDuration();
            $supersededVideoSpans = $this->processingLog->storedSermonVideoSpans();

            $this->processingLog->update([
                'video_file_path' => $sermonVideoPath,
                'audio_file_path' => $sermonAudioPath,
                'current_step' => 'extraction_complete',
                // Merged into the stored row, not this job's copy: the speech checks banked while the cut was
                // made register through a model of their own, and an older copy written back would drop them.
                'processing_metadata' => array_merge(
                    MediaProcessingLog::query()->whereKey($this->processingLog->getKey())->first()?->processing_metadata?->toArray()
                        ?? $this->processingLog->processing_metadata?->toArray() ?? [],
                    [
                        'extracted_segment_path' => $sermonVideoPath,
                        'extracted_audio_path' => $sermonAudioPath,
                        'trim' => [
                            'original_duration' => $this->processingLog->duration,
                            'final_duration' => $plannedDuration,
                            'observed_duration' => $observedDuration,
                            'audio_duration' => $audioDuration,
                            'trim_start' => (float) $extractionPlan['segments'][0]['start_time'],
                            'trim_end' => (float) $extractionPlan['segments'][count($extractionPlan['segments']) - 1]['end_time'],
                            'segments' => $extractionPlan['segments'],
                            'audio_segments' => $audioSegments,
                            'source' => $extractionPlan['source'],
                            'strategy' => $extractionPlan['metadata']['strategy'] ?? null,
                            'mode' => $extractionPlan['mode'],
                        ],
                        'public_audio' => [
                            'size_mb' => round($audioExtractionResult['size'] / 1024 / 1024, 1),
                            'sample_rate' => (int) config('media-processing.audio_treatment.public_mp3.sample_rate'),
                            'bitrate_kbps' => (int) config('media-processing.audio_treatment.public_mp3.bitrate_kbps'),
                        ],
                        'audio_treatment' => $audioMedia->audio,
                    ]
                ),
            ]);

            $this->authoriseReplacementIfCutChanged(
                $supersededVideoDuration,
                $observedDuration,
                $supersededVideoSpans,
                $extractionPlan['segments'],
            );

            Log::info('Sermon extraction completed', [
                'processing_id' => $this->processingLog->processing_id,
                'video_path' => $sermonVideoPath,
                'audio_path' => $sermonAudioPath,
                'observed_duration' => $observedDuration,
                'audio_full_path' => $audioExtractionResult['full_path'],
                'audio_size_mb' => round($audioExtractionResult['size'] / 1024 / 1024, 1),
                'untreated_audio_parts' => $audioMedia->untreatedParts(),
                'loudness_misses' => $audioMedia->loudnessMisses(),
                'speech_near_noise' => $audioMedia->speechNearNoise(FlagSermonAudioSpeechNearNoise::MARGIN_DB),
                'file_exists_check' => $audioFileExists,
            ]);

            $this->logStepComplete(
                ChurchServiceProcessingTimeline::EXTRACT_SERMON,
                sprintf('Extracted sermon media using %s plan', $extractionPlan['mode'])
            );

            if (($shortening['held'] ?? false) === true) {
                $this->parkForRecutShortening($shortening);
            }

            // Job chain will automatically proceed to next job

        } catch (\Exception $e) {
            $this->initializeStepLogging($this->processingLog->processing_id);
            $this->logStepFailed(ChurchServiceProcessingTimeline::EXTRACT_SERMON, $e->getMessage());

            Log::error('Sermon extraction failed', [
                'processing_id' => $this->processingLog->processing_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->markProcessingRunAsFailed($this->processingLog, 'Sermon extraction failed: '.$e->getMessage());

            // Cleanup will be handled by the chain failure handler

            throw $e;
        }
    }

    /**
     * A cut that no longer matches the stored video is a replacement, whoever asked for it.
     *
     * The re-cut path already exists and works: {@see MediaProcessingLog::isReExtraction()}
     * carries a run past the "already completed" store guard, past
     * {@see SermonMetadataIntegrationService::organizeVideoFile()}'s
     * overwrite refusal, and on into promotion's own guard. What was missing is
     * that only an operator calling `reExtract()` or structure re-detection ever
     * raised the flag. An ordinary retry that resumes at extraction produces a
     * new cut just as decisively, and produced 44 sermons whose stored video is
     * not the video their own run says it extracted.
     *
     * So extraction raises it itself, on two pieces of evidence: the source spans
     * it just cut against the spans the stored video was cut from, and the
     * duration of the video it just produced against the duration of the video
     * already on disk. Either differing is a new cut. Duration alone misses a
     * span that moved without changing length, which is exactly what correcting
     * a boundary written one minute late produces. Missing or older processing
     * provenance independently requires replacement under the current media version.
     *
     * The tolerance absorbs container rounding — a stored duration and a fresh
     * probe of the same cut differ in the third decimal — without absorbing any
     * real span change; the smallest genuine divergence measured across the
     * corpus was 1.0 s.
     *
     * @param  list<array{start: float, end: float}>|null  $supersededSpans
     * @param  list<array{start_time: float, end_time: float}>  $plannedSegments
     */
    private function authoriseReplacementIfCutChanged(
        ?float $supersededDuration,
        ?float $observedDuration,
        ?array $supersededSpans,
        array $plannedSegments,
    ): void {
        $spansChanged = $supersededSpans !== null && $this->spansDiffer($supersededSpans, $plannedSegments);
        $durationChanged = $supersededDuration !== null
            && $observedDuration !== null
            && abs($observedDuration - $supersededDuration) > self::StoredVideoToleranceSeconds;

        $storedVideo = data_get($this->processingLog->processing_metadata?->toArray(), 'stored_video');
        $versionChanged = ! MediaProcessingVersion::matches($storedVideo['media_processing'] ?? null)
            || ($storedVideo['audio_overrides'] ?? []) != AudioTreatmentSettings::overridesFor($this->processingLog, AudioProfile::Speech);

        if (! $spansChanged && ! $durationChanged && ! $versionChanged) {
            return;
        }

        // A corpus re-cut stays one, on a new generation: the flag alone would overwrite the media it keeps.
        $this->processingLog->markAsReExtraction($this->processingLog->isCorpusRerunExtraction());

        Log::info('Extraction superseded the stored sermon video; authorising its replacement', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_id' => $this->processingLog->sermon_id,
            'stored_duration' => $supersededDuration,
            'extracted_duration' => $observedDuration,
            'stored_spans' => $supersededSpans,
            'extracted_segments' => $plannedSegments,
        ]);
    }

    /**
     * @param  list<array{start: float, end: float}>  $supersededSpans
     * @param  list<array{start_time: float, end_time: float}>  $plannedSegments
     */
    private function spansDiffer(array $supersededSpans, array $plannedSegments): bool
    {

        if (count($supersededSpans) !== count($plannedSegments)) {
            return true;
        }

        foreach ($supersededSpans as $index => $span) {
            if (abs($span['start'] - (float) $plannedSegments[$index]['start_time']) > self::StoredVideoToleranceSeconds
                || abs($span['end'] - (float) $plannedSegments[$index]['end_time']) > self::StoredVideoToleranceSeconds) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stop before extraction when the accepted structure says this service held
     * no sermon, handing the run to the tail that cuts its clips and completes it.
     *
     * Absence is a content fact and the projection is the instrument that reads
     * content; the confidence service reads RMS speech duration, which cannot
     * tell "no sermon happened" from "one long block of speech". Left to it, the
     * 2024-02-11 mission-presentation evening failed on
     * `candidate_exceeds_maximum_duration` — a right answer reached through the
     * wrong instrument, and reported as a defect (D1, 2026-09-03).
     *
     * The structure has already passed the deterministic gate by the time this
     * runs, and {@see ServiceStructure::fromSections()} drops any
     * assertion that sits beside a detected sermon section, so an assertion
     * reaching here is one nothing in the run contradicts.
     */
    private function concludeWithoutSermon(): bool
    {
        $absence = $this->processingLog->assertedSermonAbsence();

        if (! $absence instanceof ServiceSermonAbsence) {
            return false;
        }

        $this->logStepSkipped(
            ChurchServiceProcessingTimeline::EXTRACT_SERMON,
            'The service held no sermon: '.$absence->explanation,
        );

        Log::info('Sermon extraction skipped: the detected structure asserts this service held no sermon', [
            'processing_id' => $this->processingLog->processing_id,
            'occasion' => $absence->occasion?->value,
            'explanation' => $absence->explanation,
        ]);

        // Most of the remaining chained jobs are sermon-shaped; the orchestrator
        // dispatches the ones that still apply in their place.
        $this->chained = [];

        app(ProcessingRunOrchestrator::class)->concludeWithoutOwnSermon($this->processingLog);

        return true;
    }

    /**
     * Stand down when a better recording of this service already holds the sermon
     * ({@see BetterSermonRecording}; 894 behind 1126, operator 2026-10-15). Nothing is cut
     * and the run keeps no sermon of its own, so no later step can write this recording's
     * transcript, title or video onto the better one's sermon; its song clips still go on.
     */
    private function concludeWithAdoptedSermon(float $plannedDuration): bool
    {
        $recordings = app(BetterSermonRecording::class);
        $adopted = $recordings->holderFor($this->processingLog, $plannedDuration);

        if ($adopted === null) {
            return false;
        }

        $recordings->adopt($this->processingLog, $adopted);

        $reason = sprintf('Sermon %d, from the better recording %s, is kept; this recording cuts none.',
            $adopted['sermon']->id, $adopted['holder']->processing_id);
        $this->logStepSkipped(ChurchServiceProcessingTimeline::EXTRACT_SERMON, $reason);
        Log::info('Sermon extraction skipped: a better recording of the service holds the sermon', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_id' => $adopted['sermon']->id,
            'holder_processing_id' => $adopted['holder']->processing_id,
        ]);

        $this->chained = [];
        app(ProcessingRunOrchestrator::class)->concludeWithoutOwnSermon($this->processingLog);

        return true;
    }

    protected function onJobFailure(\Throwable $exception): void
    {
        $this->initializeStepLogging($this->processingLog->processing_id);
        $this->logStepFailed(
            ChurchServiceProcessingTimeline::EXTRACT_SERMON,
            'Sermon extraction failed after '.$this->tries.' attempts: '.$exception->getMessage()
        );

        $this->markProcessingRunAsFailed(
            $this->processingLog,
            'Sermon extraction failed after '.$this->tries.' attempts: '.$exception->getMessage()
        );
    }

    /**
     * Verify audio file exists using appropriate method for storage type
     */
    private function verifyAudioFileExists(VideoStorageService $storageService, string $audioPath, string $fullPath): bool
    {
        // For S3 URLs, use Storage disk to verify existence
        if ($this->isS3Path($fullPath)) {
            $diskName = config('media-processing.storage.sermon_disk', 'public');

            return Storage::disk($diskName)->exists($audioPath);
        }

        // For local paths, use file_exists
        return file_exists($fullPath);
    }

    private function requireSourceFilePath(): string
    {
        $sourceFilePath = $this->processingLog->source_file_path;
        if (! is_string($sourceFilePath) || $sourceFilePath === '') {
            throw new \Exception('No source video path found in processing log');
        }

        return $sourceFilePath;
    }

    /**
     * The MP3's spans when they differ from the video's (J4b), after the same late edits the video's list took.
     *
     * Every MP3 edge that was the video's edge as planned follows that edge wherever R1 or the quiet trim moved it; an
     * edge J4 split stays where it was placed. Copying only the two outer edges left a moved inner start behind
     * (review finding 5, 2026-11-23). A pair that is not the video's list less gaps between parts that meet is refused.
     *
     * @param  array{segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null}  $extractionPlan
     * @param  list<array{start_time: float, end_time: float}>  $plannedSegments  the video's spans before the late edits
     * @return list<array{start_time: float, end_time: float}>|null
     *
     * @throws \InvalidArgumentException
     */
    private function audioSegmentsFor(array $extractionPlan, array $plannedSegments): ?array
    {
        $audio = $extractionPlan['audio_segments'] ?? null;
        if ($audio === null || $audio === []) {
            return null;
        }
        $video = $extractionPlan['segments'];
        $follow = static fn (float $edge, string $key, int $index): float => isset($plannedSegments[$index], $video[$index])
            && abs($edge - (float) $plannedSegments[$index][$key]) < 0.001 ? (float) $video[$index][$key] : $edge;
        $audio = array_map(static fn (array $span, int $index): array => [
            'start_time' => $follow((float) $span['start_time'], 'start_time', $index),
            'end_time' => $follow((float) $span['end_time'], 'end_time', $index),
        ], $audio, array_keys($audio));

        $audio = AudioSpanPair::guarded($video, $audio);

        return AudioSpanPair::differs($video, $audio) ? $audio : null;
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $segments
     */
    private function totalPlannedDuration(array $segments): float
    {
        $duration = 0.0;

        foreach ($segments as $segment) {
            $duration += max(0.0, (float) $segment['end_time'] - (float) $segment['start_time']);
        }

        if ($duration <= 0.0) {
            throw new \Exception('Invalid extraction plan duration');
        }

        return $duration;
    }

    /**
     * @param  array{
     *     mode: 'single_span'|'concat_spans',
     *     source: 'service_sections',
     *     segments: list<array{start_time: float, end_time: float}>,
     *     audio_segments?: list<array{start_time: float, end_time: float}>|null,
     *     metadata: array<string, mixed>
     * }  $extractionPlan
     * @return array{
     *     mode: 'single_span'|'concat_spans',
     *     source: 'service_sections',
     *     segments: list<array{start_time: float, end_time: float}>,
     *     audio_segments?: list<array{start_time: float, end_time: float}>|null,
     *     metadata: array<string, mixed>
     * }|null
     */
    private function guardAutoExtractionPolicy(
        array $extractionPlan
    ): ?array {
        $this->recordSermonBoundaryEvidence($extractionPlan);

        if (($extractionPlan['metadata']['reason'] ?? null) === 'edge_word_timings_missing') {
            $reason = $extractionPlan['metadata']['edge_word_timings_error'];
            $this->markProcessingRunForManualReview($this->processingLog, 'edge_word_timings_missing', $reason);
            $this->logStepSkipped(ChurchServiceProcessingTimeline::EXTRACT_SERMON, $reason);
            $this->keepSectionCandidatePreparation();

            return null;
        }
        if (($extractionPlan['metadata']['reason'] ?? null) === 'sermon_section_content_held') {
            $this->parkForHeldSermon($extractionPlan['metadata']['held_sermon_section_ids'] ?? []);

            return null;
        }

        if (($extractionPlan['metadata']['requires_review'] ?? false) === true || $extractionPlan['segments'] === []) {
            // Named, so the operator is sent to the check that failed: most of these holds have a
            // settled composition and an unresolved cut edge (slice 2, 2026-12-09).
            ['message' => $reason, 'blockers' => $blockers] = SermonHoldBlockers::fromPlan($extractionPlan['metadata'], count($extractionPlan['segments']));
            $this->processingRunTransitions()->markForManualReview($this->processingLog, 'sermon_composition_review', $reason, blockers: $blockers);
            $this->processingLog->refresh();
            $this->notifyManualReviewRequired($reason, []);
            $this->keepSectionCandidatePreparation();

            return null;
        }

        return $extractionPlan;
    }

    /**
     * Record the resolved sermon-boundary evidence on the sermon section, and
     * mark it for review when that evidence names a material risk.
     *
     * @param  array{metadata: array<string, mixed>, mode: string, source: string, segments: list<array{start_time: float, end_time: float}>}  $extractionPlan
     */
    private function recordSermonBoundaryEvidence(array $extractionPlan): void
    {
        $evidence = $extractionPlan['metadata']['sermon_boundary'] ?? null;

        if (! is_array($evidence)) {
            return;
        }

        $section = $this->sermonSectionById($evidence['sermon_section_id'] ?? null);

        if (! $section instanceof ServiceSection) {
            return;
        }

        $requiresReview = ($evidence['requires_review'] ?? false) === true;
        $metadata = $section->metadata?->toArray() ?? [];
        $metadata['sermon_boundary'] = $evidence;

        if ($requiresReview) {
            $reviewFlags = is_array($metadata['review_flags'] ?? null)
                ? array_values(array_filter($metadata['review_flags'], 'is_string'))
                : [];

            if (! in_array(ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK, $reviewFlags, true)) {
                $reviewFlags[] = ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK;
            }

            $metadata['review_flags'] = $reviewFlags;
            $section->needs_manual_review = true;
        }

        $section->metadata = ServiceSectionMetadata::fromArray($metadata);

        if ($section->isDirty()) {
            $section->save();
        }

        if (! $requiresReview) {
            return;
        }

        Log::warning('Sermon composition evidence requires review before extraction', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_section_id' => $section->id,
            'risks' => $evidence['risks'] ?? [],
        ]);
    }

    /**
     * The length of the MP3 just written, or null when it cannot be measured.
     *
     * Unmeasured is not a mismatch: an audio path the probe cannot reach makes no
     * claim about the MP3, so {@see FlagSermonAudioLengthMismatch} leaves the hold
     * as it was rather than raising or withdrawing it on no evidence.
     */
    private function measuredAudioDuration(ExtractedMediaDurationProbe $durationProbe, string $audioFullPath): ?float
    {
        try {
            return $durationProbe->durationOf($audioFullPath);
        } catch (\RuntimeException $exception) {
            Log::warning('Sermon MP3 length could not be measured against its video', [
                'processing_id' => $this->processingLog->processing_id,
                'audio_full_path' => $audioFullPath,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function sermonSectionById(mixed $sectionId): ?ServiceSection
    {
        if (! is_numeric($sectionId)) {
            return null;
        }

        return ServiceSection::query()
            ->where('media_processing_log_id', $this->processingLog->id)
            ->whereKey((int) $sectionId)
            ->where('section_type', 'sermon')
            ->first();
    }

    /**
     * Where the cut's public MP3 is written.
     *
     * With a published recording in place the cut is staged at a key of its own, named for the
     * incumbent's bytes so a retry of the same comparison rewrites the same staged file: the
     * published key keeps serving the original until submission switches the sermon to the cut.
     *
     * @param  array{sermon_id: int, audio_file_path: string, duration_seconds: float|null, basis: string, sha256: string|null}|null  $incumbentRecording
     */
    public static function publicAudioFilename(string $processingId, ?array $incumbentRecording): string
    {
        $default = $processingId.'_sermon.mp3';

        if ($incumbentRecording === null) {
            return $default;
        }

        $staged = $processingId.'_sermon_'.substr($incumbentRecording['sha256'] ?? hash('sha256', $incumbentRecording['audio_file_path']), 0, 12).'.mp3';

        return $staged === basename($incumbentRecording['audio_file_path'])
            ? $processingId.'_sermon_'.Str::lower(Str::random(12)).'.mp3'
            : $staged;
    }

    /**
     * Stop before submission while a re-cut much shorter than the published recording awaits the
     * operator: the cut is staged, the sermon keeps its file, and only song candidates go on.
     *
     * Confirming the sermon section accepts this comparison ({@see AcceptSermonRecutShortening})
     * and resumes the run, whose re-extraction then passes the check and submits the cut.
     *
     * @param  array<string, mixed>  $shortening
     */
    private function parkForRecutShortening(array $shortening): void
    {
        $reasonMessage = $shortening['old_duration_seconds'] === null
            ? 'The published recording could not be measured, so the re-cut is held before it replaces it. Compare the two, then confirm the sermon section to publish the re-cut.'
            : sprintf(
                'The re-cut is %.0f s shorter than the published recording (%.0f s), so it is held before it replaces it. Compare the two, then confirm the sermon section to publish the re-cut.',
                (float) $shortening['lost_seconds'],
                (float) $shortening['old_duration_seconds'],
            );

        $this->markProcessingRunForManualReview($this->processingLog, FlagSermonRecutShortening::FLAG, $reasonMessage);
        $this->processingLog->refresh();
        $this->notifyManualReviewRequired($reasonMessage, []);
        $this->keepSectionCandidatePreparation();
    }

    private function keepSectionCandidatePreparation(): void
    {
        // A parked sermon does not park unrelated clips or run sermon-only jobs without media.
        $this->chained = array_values(array_filter($this->chained,
            static fn (string $job): bool => str_contains($job, PrepareSectionPublicationCandidates::class)));
    }

    /**
     * Stop before cutting anything when the sermon is under a content hold.
     *
     * A clear dominant speech block is no evidence here: the operator has already
     * said the automated account of this sermon is wrong, and a full re-run of run
     * 1314 cut a testimony, a prayer and a reading as its sermon. No speech blocks
     * are offered for confirmation, since confirming one would be that same guess.
     * The repair is a re-cut of the named section once its span is checked.
     */
    private function parkForHeldSermon(mixed $heldSectionIds): void
    {
        $sectionIds = is_array($heldSectionIds) ? array_values(array_filter($heldSectionIds, 'is_int')) : [];
        $suggestion = implode(' or ', array_map(static fn (int $id): string => "--held-section={$id}", $sectionIds));
        $reasonMessage = "The sermon section is under a content hold, so no span was cut. Once its span is checked, re-cut it with `sermons:re-extract {$this->processingLog->processing_id} {$suggestion}`; the hold stays.";

        $this->markProcessingRunForManualReview($this->processingLog, 'sermon_section_content_held', $reasonMessage);
        $this->processingLog->refresh();
        $this->notifyManualReviewRequired($reasonMessage, []);
        $this->keepSectionCandidatePreparation();

        Log::warning('Sermon extraction halted: the sermon section is under a content hold', [
            'processing_id' => $this->processingLog->processing_id,
            'held_sermon_section_ids' => $sectionIds,
        ]);
    }

    /**
     * @param  array<int, array{segment_id: int, start_time: float, end_time: float, duration: float}>  $speechSegments
     */
    private function notifyManualReviewRequired(string $reason, array $speechSegments): void
    {
        if (app(ProcessingNotificationRouter::class)->suppressIfHistoric(
            $this->processingLog,
            'manual_review_extraction',
            'warning',
            ['reason' => $reason, 'speech_segments' => $speechSegments],
        )) {
            return;
        }

        try {
            Mail::to(config('media-processing.email.admin_email'))
                ->queue(new ManualReviewRequired($this->processingLog->processing_id, $reason, $speechSegments));
        } catch (\Exception $exception) {
            Log::warning('Failed to queue manual review required email, continuing', [
                'processing_id' => $this->processingLog->processing_id,
                'reason' => $reason,
                'email_error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Keep a durable record of which bounds the clip was actually cut from.
     * The "Starting sermon extraction" log line carries the same facts but
     * does not survive log rotation; this metadata is what lets an operator
     * later inspect the selected sections, bounds and processing version.
     *
     * The run-level sermon bounds follow the selected source window because
     * SubmitToProcessing/SermonMetadataIntegration persist these fields on the sermon.
     *
     * The bounds stay the true source window — first span start to last span
     * end — so segment_end_time remains a real livestream timestamp (it is
     * surfaced as one by SermonMetadataIntegrationService::getLivestreamInfo).
     * A concat plan joins several spans across a gap, so end minus start would
     * overstate the requested media duration. The planned sum remains available
     * through MediaProcessingLog::extractedSermonMediaDuration(); the emitted
     * video's FFprobe result is stored separately as observed duration.
     *
     * @param  array{mode: string, source: string, segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null, metadata: array<string, mixed>}  $extractionPlan
     */
    private function recordExtractionPlanAudit(array $extractionPlan): void
    {
        $metadata = $this->processingLog->processing_metadata?->toArray() ?? [];
        $metadata['sermon_extraction_plan'] = [
            'source' => $extractionPlan['source'],
            'mode' => $extractionPlan['mode'],
            'strategy' => $extractionPlan['metadata']['strategy'] ?? null,
            'reason' => $extractionPlan['metadata']['reason'] ?? null,
            'sermon_boundary' => $extractionPlan['metadata']['sermon_boundary'] ?? null,
            'segments' => $extractionPlan['segments'],
            'audio_segments' => $extractionPlan['audio_segments'] ?? null,
            'cue_edge_widening' => $extractionPlan['metadata']['cue_edge_widening'] ?? [],
            'selected_section_ids' => $extractionPlan['metadata']['selected_section_ids'] ?? [],
            'media_processing' => MediaProcessingVersion::signature(),
            'resolved_at' => now()->toIso8601String(),
        ];

        $segments = $extractionPlan['segments'];
        $lastSegment = $segments[count($segments) - 1];

        $this->processingLog->forceFill([
            'sermon_start_time' => (float) $segments[0]['start_time'],
            'sermon_end_time' => (float) $lastSegment['end_time'],
            'processing_metadata' => $metadata,
        ])->save();
    }
}
