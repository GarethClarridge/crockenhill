<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Console\Commands\CleanupOrphanedTempFiles;
use App\Contracts\ProvidesSafeMessage;
use App\Enums\ProcessingStatus;
use App\Exceptions\ProcessingRunSuperseded;
use App\Mail\LivestreamProcessingFailed;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\Sermon\PublicSermonProtection;
use App\Traits\SanitizesLogData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The one place that decides a started media processing run has failed.
 *
 * This service makes the state transitions required when a background media
 * processing run fails, and notifies administrators of critical failures via
 * email. It deletes nothing: the run's recording is what a retry starts from, and
 * {@see CleanupOrphanedTempFiles} removes it once it has been kept long enough.
 */
class ProcessingRunFailureHandler
{
    use SanitizesLogData;

    /** Failure profile for standard audio processing runs. */
    public const PROFILE_AUDIO = 'audio';

    /** Failure profile for standard video processing runs. */
    public const PROFILE_VIDEO = 'video';

    /** Failure profile for video auto-trim runs (segmentation-based). */
    public const PROFILE_VIDEO_AUTO_TRIM = 'video_auto_trim';

    /** Failure profile for livestream processing runs (segmentation-based + email alerts). */
    public const PROFILE_LIVESTREAM = 'livestream';

    public function __construct(
        private readonly MediaProcessingRunTransitionService $processingRunTransitions,
    ) {}

    /**
     * Fail a run whose step has used up its attempts, and tell the operator once.
     *
     * Nothing else decides that a started run has failed: a step records what went wrong with it and
     * throws, because its next attempt may succeed (#1431). Its chain or batch calls this when none is
     * left. So does a job that works on a run outside its chain, naming the step a retry starts from.
     *
     * A cancelled run stays cancelled, a run held for the operator stays held, and a callback that
     * arrives twice for one attempt does nothing the second time.
     */
    public function handle(string $processingId, \Throwable $exception, string $profile, ?string $step = null): void
    {
        Log::error('Processing run failure', $this->sanitizeArrayForLog([
            'processing_id' => $processingId,
            'profile' => $profile,
            'error' => $exception->getMessage(),
            'trace' => $this->sanitizeStackTrace($exception->getTraceAsString()),
        ]));

        try {
            ProcessingRunAttempt::assertCurrent();
        } catch (ProcessingRunSuperseded) {
            return;
        }

        $message = $this->safeMessage($exception, $profile);
        $report = false;
        $processingLog = DB::transaction(function () use ($processingId, $exception, $profile, $step, $message, &$report): ?MediaProcessingLog {
            $processingLog = MediaProcessingLog::query()->where('processing_id', $processingId)->lockForUpdate()->first();
            $report = $processingLog instanceof MediaProcessingLog
                && ! $processingLog->isCancelled()
                && ($step !== null || ! $this->hasFailedThisAttempt($processingLog));

            if ($report && ! $processingLog->requiresManualSermonReview()) {
                $this->processingRunTransitions->markAsFailed($processingLog, $this->runMessage($profile, $message), $step, $exception);
            }

            return $processingLog;
        });

        if (! $processingLog instanceof MediaProcessingLog) {
            return;
        }

        if ($report) {
            $this->notify(
                $processingLog,
                $exception,
                'failure',
                ['stage' => $processingLog->current_step, 'message' => $message],
                new LivestreamProcessingFailed($processingLog->processing_id, $exception, $processingLog->current_step ?? 'unknown'),
            );
        } else {
            Log::info('Processing run was already cancelled or reported as failed', $this->sanitizeArrayForLog([
                'processing_id' => $processingId,
                'profile' => $profile,
            ]));
        }

        app(PublicSermonProtection::class)->giveBack($processingLog);
    }

    /** The profile of a run's {@see MediaProcessingLog::processingPipelineProfile()}. */
    public static function profileForPipeline(string $pipeline): string
    {
        return match ($pipeline) {
            'video' => self::PROFILE_VIDEO,
            'video_auto_trim' => self::PROFILE_VIDEO_AUTO_TRIM,
            'livestream', 'service_audio' => self::PROFILE_LIVESTREAM,
            default => self::PROFILE_AUDIO,
        };
    }

    private function hasFailedThisAttempt(MediaProcessingLog $processingLog): bool
    {
        $failure = $processingLog->processing_metadata?->toArray()['failure'] ?? null;

        return $processingLog->status === ProcessingStatus::Failed
            && is_array($failure)
            && ($failure['attempt'] ?? null) === $processingLog->chain_attempt;
    }

    private function runMessage(string $profile, string $message): string
    {
        return match ($profile) {
            self::PROFILE_AUDIO => "Audio processing failed: {$message}",
            self::PROFILE_VIDEO => "Video processing failed: {$message}",
            self::PROFILE_VIDEO_AUTO_TRIM => "Video auto-trim processing failed: {$message}",
            default => $message,
        };
    }

    /**
     * Tell the operator that a run's song or talk could not be published. The run itself goes on.
     */
    public function reportUnpublishedSection(ServiceSection $section, \Throwable $exception): void
    {
        if ($section->processingLog->isCancelled()) {
            return;
        }

        $this->notify(
            $section->processingLog,
            $exception,
            'section_publication_failure',
            ['service_section_id' => $section->id, 'message' => 'A song or talk could not be published.'],
            new LivestreamProcessingFailed($section->processingLog->processing_id, $exception, unpublishedSectionId: $section->id),
        );
    }

    /**
     * An import run records a private alert instead of an email. That record may carry the real
     * exception message, where `message` is the text that is safe to send outside. The fingerprint
     * tells two alerts apart, so it stays as it is.
     *
     * @param  array<string, mixed>  $facts
     */
    private function notify(MediaProcessingLog $processingLog, \Throwable $exception, string $kind, array $facts, LivestreamProcessingFailed $email): void
    {
        if (app(ProcessingNotificationRouter::class)->suppressIfHistoric($processingLog, $kind, 'error', [
            ...$facts,
            'internal_message' => $exception->getMessage(),
            'exception_class' => $exception::class,
            'exception_fingerprint' => hash('sha256', $exception->getMessage()),
        ])) {
            return;
        }

        if (! config('media-processing.email.send_failure_notifications')) {
            return;
        }

        try {
            Mail::to(config('media-processing.email.admin_email'))->queue($email);
        } catch (\Throwable $mailException) {
            Log::warning('Failed to queue processing failure email, continuing', $this->sanitizeArrayForLog([
                'processing_id' => $processingLog->processing_id,
                'original_error' => $exception->getMessage(),
                'email_error' => $mailException->getMessage(),
            ]));
        }
    }

    private function safeMessage(\Throwable $exception, string $profile): string
    {
        if ($exception instanceof ProvidesSafeMessage) {
            return $exception->getSafeMessage();
        }

        return match ($profile) {
            self::PROFILE_AUDIO => 'An internal error occurred during audio processing.',
            self::PROFILE_VIDEO => 'An internal error occurred during video processing.',
            self::PROFILE_VIDEO_AUTO_TRIM => 'An internal error occurred during sermon video auto-trim processing.',
            self::PROFILE_LIVESTREAM => 'An internal error occurred during livestream processing.',
            default => 'An internal error occurred during processing.',
        };
    }
}
