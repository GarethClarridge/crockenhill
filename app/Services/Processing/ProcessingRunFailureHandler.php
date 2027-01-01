<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Console\Commands\CleanupOrphanedTempFiles;
use App\Contracts\ProvidesSafeMessage;
use App\Enums\ProcessingStatus;
use App\Mail\LivestreamProcessingFailed;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\Sermon\PublicSermonProtection;
use App\Traits\SanitizesLogData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Terminal error handler for the media processing pipeline.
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
     * Handle a processing run failure by transitioning state and notifying the operator.
     *
     * Identifies the related MediaProcessingLog and dispatches the failure
     * logic appropriate for the given profile. If the run has already been
     * cancelled, failure handling is skipped to prevent state corruption.
     *
     * @param  string  $processingId  The unique identifier of the failed processing run
     * @param  \Throwable  $exception  The exception that triggered the failure
     * @param  string  $profile  The pipeline profile (audio, video, video_auto_trim, livestream)
     */
    public function handle(string $processingId, \Throwable $exception, string $profile): void
    {
        Log::error('Processing run failure', $this->sanitizeArrayForLog([
            'processing_id' => $processingId,
            'profile' => $profile,
            'error' => $exception->getMessage(),
            'trace' => $this->sanitizeStackTrace($exception->getTraceAsString()),
        ]));

        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->first();

        if (! $processingLog instanceof MediaProcessingLog) {
            return;
        }

        $processingLog = $processingLog->fresh() ?? $processingLog;

        if ($processingLog->isCancelled()) {
            app(PublicSermonProtection::class)->giveBack($processingLog);
            Log::info('Skipping failure handling for cancelled processing run', $this->sanitizeArrayForLog([
                'processing_id' => $processingId,
                'profile' => $profile,
            ]));

            return;
        }

        $message = $this->safeMessage($exception, $profile);

        match ($profile) {
            self::PROFILE_AUDIO => $this->markAudioFailure($processingLog, $message),
            self::PROFILE_VIDEO => $this->markVideoFailure($processingLog, $message),
            self::PROFILE_VIDEO_AUTO_TRIM => $this->markVideoAutoTrimFailure($processingLog, $message),
            self::PROFILE_LIVESTREAM => $this->markLivestreamFailure($processingLog, $exception, $message),
            default => null,
        };

        app(PublicSermonProtection::class)->giveBack($processingLog);
    }

    private function markAudioFailure(MediaProcessingLog $processingLog, string $message): void
    {
        $processingLog->update([
            'status' => ProcessingStatus::Failed,
            'error_message' => "Audio processing failed: {$message}",
            'dedup_key' => $processingLog->historicImportJobKey(),
        ]);
    }

    private function markVideoFailure(MediaProcessingLog $processingLog, string $message): void
    {
        $processingLog->update([
            'status' => ProcessingStatus::Failed,
            'error_message' => "Video processing failed: {$message}",
            'dedup_key' => $processingLog->historicImportJobKey(),
        ]);
    }

    private function markVideoAutoTrimFailure(MediaProcessingLog $processingLog, string $message): void
    {
        $this->processingRunTransitions->markAsFailed(
            $processingLog,
            "Video auto-trim processing failed: {$message}"
        );
    }

    private function markLivestreamFailure(MediaProcessingLog $processingLog, \Throwable $exception, string $message): void
    {
        $this->processingRunTransitions->markAsFailed($processingLog, $message);
        $this->notify(
            $processingLog,
            $exception,
            'failure',
            ['stage' => $processingLog->current_step, 'message' => $message],
            new LivestreamProcessingFailed($processingLog->processing_id, $exception),
        );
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
