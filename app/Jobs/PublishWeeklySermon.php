<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Data\ServiceSermonAbsence;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Sermon\PublicSermonProtection;
use App\Services\Sermon\WeeklyPublicationGate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Register G18: the weekly chain's last sermon step, which publishes the run's sermon when no check
 * holds it and otherwise leaves it for the operator ({@see WeeklyPublicationGate}).
 *
 * It runs after every check and every media step, just before the completion notification, so the
 * notification can carry the public link. Only weekly chains include it; a historic chain keeps its
 * jobs and offsets unchanged. A failure here fails the run and leaves the sermon unpublished.
 */
class PublishWeeklySermon extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public const string STEP = 'publishing_sermon';

    public function __construct(
        private MediaProcessingLog $processingLog
    ) {}

    public function handle(WeeklyPublicationGate $gate, PublicSermonProtection $publicSermonProtection): void
    {
        $processingLog = $this->processingLog->fresh();

        if (! $processingLog instanceof MediaProcessingLog) {
            return;
        }

        $this->processingLog = $processingLog;
        $this->initializeStepLogging($processingLog->processing_id);

        if ($this->isCancelled()) {
            $publicSermonProtection->giveBack($processingLog);
            Log::info('PublishWeeklySermon job cancelled', ['processing_id' => $processingLog->processing_id]);

            return;
        }

        $sermon = $processingLog->sermon;

        // A retry can reach this step on a run whose service held no sermon; one an earlier pass of the
        // run created was never the service's, so it stays unpublished.
        if (! $sermon instanceof Sermon
            || $processingLog->historic_import_operation_id !== null
            || $processingLog->assertedSermonAbsence() instanceof ServiceSermonAbsence) {
            $this->logStepSkipped(self::STEP, 'The run has no weekly sermon to publish.');

            return;
        }

        $this->logStepStart(self::STEP, 'Publishing the sermon unless a check holds it');

        $state = $gate->settle($sermon);
        $publicSermonProtection->finishReplacement($processingLog);

        match ($state) {
            WeeklyPublicationGate::PUBLISHED => $this->logStepComplete(self::STEP, 'Sermon published'),
            WeeklyPublicationGate::HELD => $this->logStepComplete(self::STEP, 'Sermon left unpublished: a check holds it for review'),
            default => $this->logStepSkipped(self::STEP, 'The sermon was not withheld by the publish gate.'),
        };
    }
}
