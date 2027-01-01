<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Data\RecordedPart;
use App\Data\RecordedParts;
use App\Data\ServiceSourceMap;
use App\Data\ServiceSourcePart;
use App\Enums\MediaType;
use App\Enums\ProcessingStep;
use App\Exceptions\RecordingPartsException;
use App\Models\MediaProcessingLog;
use App\Services\Media\ServiceSourceAssembler;
use App\Services\Media\SourceMediaCapabilityProbe;
use App\Services\Media\Video\RecordingConcatenator;
use App\Services\Media\Video\VideoSegmentationService;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\SermonProcessingStepTransitions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Joins the parts a service was uploaded in into the one recording the run processes, then starts the run.
 *
 * It uses the historic import's joins: packets copied where the parts share a format, encoded again where
 * they do not, and laid sample to sample for sound alone. The parts are only read. The joined recording is
 * written beside them, measured, and named on the run only when it is whole, so an interrupted join leaves
 * nothing a later step could mistake for the service, and a retry begins it again.
 */
#[FailOnTimeout]
class JoinRecordedParts extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    /** A worker restarted in the middle of a join tries once more. */
    public int $tries = 2;

    public int $timeout = 7200;

    /** Within the job's own limit, so that ffmpeg is stopped and the reason recorded before the worker is killed. */
    private const float JOIN_TIMEOUT_SECONDS = 6600.0;

    /** How far the joined recording's length may sit from its parts' lengths added up, for each part. */
    private const float LENGTH_TOLERANCE_SECONDS = 1.0;

    public function __construct(private MediaProcessingLog $processingLog) {}

    public function handle(
        RecordingConcatenator $concatenator,
        ServiceSourceAssembler $assembler,
        SourceMediaCapabilityProbe $probe,
        VideoSegmentationService $segmentation,
        VideoStorageService $storage,
        MediaProcessingRunTransitionService $transitions,
        SermonProcessingStepTransitions $steps,
        ProcessingRunOrchestrator $orchestrator,
    ): void {
        $run = $this->processingLog->fresh();

        if (! $run instanceof MediaProcessingLog || $run->isCancelled()) {
            return;
        }

        $this->processingLog = $run;
        $step = ProcessingStep::JoiningRecordedParts->value;
        $parts = $run->recordedParts();

        if ($parts === null) {
            throw new RecordingPartsException('This recording was not uploaded in parts.');
        }

        // An attempt that was cut short after the join has only the run left to start.
        if (! $parts->joined) {
            $transitions->markAsProcessing($run, $step);
            $steps->markAsStarted($run->processing_id, $step, sprintf('Joining %d parts.', count($parts->parts)));

            try {
                $this->join($run, $parts, $concatenator, $assembler, $probe, $segmentation, $storage);
            } catch (Throwable $exception) {
                $steps->markAsFailed($run->processing_id, $step, $exception->getMessage());
                Log::error('Could not join the parts of a service', ['processing_id' => $run->processing_id, 'error' => $exception->getMessage()]);

                if ($exception instanceof RecordingPartsException) {
                    // Trying again would find the same files.
                    $this->fail($exception);

                    return;
                }

                throw $exception;
            }

            $steps->markAsCompleted($run->processing_id, $step, 'The parts are one recording.');
        }

        $run = $run->fresh();

        if ($run instanceof MediaProcessingLog && ! $run->isCancelled()) {
            $orchestrator->start($run);
        }
    }

    private function join(
        MediaProcessingLog $run,
        RecordedParts $parts,
        RecordingConcatenator $concatenator,
        ServiceSourceAssembler $assembler,
        SourceMediaCapabilityProbe $probe,
        VideoSegmentationService $segmentation,
        VideoStorageService $storage,
    ): void {
        $disk = Storage::disk(config()->string('media-processing.storage.temp_disk', 'local'));

        foreach ($parts->parts as $part) {
            if (! $disk->exists($part->path) || $disk->size($part->path) !== $part->bytes) {
                throw new RecordingPartsException("“{$part->name}” is no longer whole on the website, so the parts cannot be joined. Upload them again.");
            }
        }

        if (! $storage->validateStorageSpace($parts->totalBytes())) {
            throw new RecordingPartsException('The website does not have enough free space to join these parts. Free some, then retry.');
        }

        $audioOnly = $run->processing_type === MediaType::Audio;
        $copied = ! $audioOnly && $parts->canBeCopied();
        $extension = match (true) {
            $audioOnly => 'flac',
            $copied => 'mkv',
            default => 'mp4',
        };
        $joinedPath = 'livestream/temp/'.Str::uuid()->toString().'.'.$extension;
        $fullPath = $disk->path($joinedPath);
        $files = array_map(static fn (RecordedPart $part): string => $disk->path($part->path), $parts->parts);
        $adopted = false;

        try {
            if ($audioOnly) {
                $map = $assembler->assemble($this->sourceParts($parts, $files), $fullPath)['map'];
            } else {
                $copied
                    ? $concatenator->copy($files, $fullPath, self::JOIN_TIMEOUT_SECONDS)
                    : $concatenator->reencode($files, $fullPath, self::JOIN_TIMEOUT_SECONDS);
                $map = $this->map($parts, $fullPath, $probe);
            }

            $capabilities = $audioOnly ? $probe->probe($fullPath) : null;
            $details = $segmentation->getVideoMetadata($fullPath);

            if ($run->fresh()?->isCancelled() !== false) {
                return;
            }

            // One save, on what the row holds now: the run has its joined recording and every fact about it, or none.
            $run->forceFill([
                'source_file_path' => $joinedPath,
                'file_size' => (int) $disk->size($joinedPath),
                'duration' => $map->durationSeconds(),
            ])->writeProcessingMetadata(static fn (array $metadata): array => [
                ...$metadata,
                ...($capabilities === null ? [] : ['source_capabilities' => $capabilities->toArray()]),
                'service_source' => $map->toArray(),
                'format_details' => ['duration' => $map->durationSeconds()] + $details,
                'mime_type' => $disk->mimeType($joinedPath) ?: null,
                'file_format' => $extension,
                MediaProcessingLog::RECORDED_PARTS_KEY => $parts->asJoined()->toArray(),
            ]);
            $adopted = true;
        } finally {
            if (! $adopted) {
                $disk->delete($joinedPath);
            }
        }

        Log::info('Joined the parts of a service', [
            'processing_id' => $run->processing_id,
            'parts' => count($parts->parts),
            'method' => $audioOnly ? 'samples' : ($copied ? 'copied' : 'encoded again'),
            'joins' => $map->joinSeconds(),
        ]);
    }

    /**
     * @param  list<string>  $files
     * @return list<ServiceSourcePart>
     */
    private function sourceParts(RecordedParts $parts, array $files): array
    {
        return array_map(static fn (RecordedPart $part, string $file, int $index): ServiceSourcePart => new ServiceSourcePart(
            ordinal: $index + 1,
            sourceKey: $part->name,
            absolutePath: $file,
            sha256: $part->sha256,
            bytes: $part->bytes,
        ), $parts->parts, $files, array_keys($files));
    }

    /**
     * Where each part sits on the joined recording. Both video joins put a part after the lengths of those
     * before it, so the places follow from the lengths once the whole is seen to be as long as they are.
     */
    private function map(RecordedParts $parts, string $joinedPath, SourceMediaCapabilityProbe $probe): ServiceSourceMap
    {
        $joined = $probe->probe($joinedPath);
        $expected = array_sum(array_map(static fn (RecordedPart $part): float => $part->durationSeconds, $parts->parts));

        if ($joined->durationSeconds === null || ! $joined->hasAudio
            || abs($joined->durationSeconds - $expected) > self::LENGTH_TOLERANCE_SECONDS * count($parts->parts)) {
            throw new RecordingPartsException(sprintf(
                'The joined recording is %s long and its parts are %s, so something was lost. Nothing has been processed.',
                gmdate('G:i:s', (int) $joined->durationSeconds),
                gmdate('G:i:s', (int) $expected),
            ));
        }

        $sampleRate = $joined->audioSampleRate ?? 48000;
        $total = (int) round($joined->durationSeconds * $sampleRate);
        $entries = [];
        $start = 0;
        $seconds = 0.0;

        foreach ($parts->parts as $index => $part) {
            $seconds += $part->durationSeconds;
            $end = $index === array_key_last($parts->parts) ? $total : (int) round($seconds * $sampleRate);
            $entries[] = [
                'ordinal' => $index + 1,
                'source_key' => $part->name,
                'sha256' => $part->sha256,
                'bytes' => $part->bytes,
                'decoded_samples' => $end - $start,
                'source_sample_rate' => null,
                'axis_start_sample' => $start,
                'axis_end_sample' => $end,
            ];
            $start = $end;
        }

        return new ServiceSourceMap($entries, $sampleRate, $joined->audioChannels ?? 1, $total, null, null);
    }
}
