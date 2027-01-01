<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\Processing\MediaProcessingIdentityResolver;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReconcileServiceSections extends ProcessingJob implements ShouldBeUnique, ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(
        public readonly MediaProcessingLog $processingLog,
        public readonly ChurchService $churchService,
    ) {}

    public function handle(
        MediaProcessingIdentityResolver $identityResolver,
        HistoricProcessingThroughput $historicProcessingThroughput,
    ): void {
        $processingLog = $this->processingLog->fresh();
        $churchService = $this->churchService->fresh();

        if (! $processingLog instanceof MediaProcessingLog || ! $churchService instanceof ChurchService) {
            return;
        }

        // Superseded while queued: the service now belongs to a later run.
        if (! $processingLog->isWholeServiceRun() || ! $processingLog->isComplete() || $processingLog->isRetired()) {
            return;
        }

        if (! $identityResolver->matchesService($processingLog, $churchService->date->toDateString(), $churchService->service)) {
            return;
        }

        if ($processingLog->church_service_id !== $churchService->id) {
            $processingLog->forceFill([
                'church_service_id' => $churchService->id,
            ])->saveQuietly();
            $processingLog->unsetRelation('churchService');
        }

        if (! $churchService->items()->exists()) {
            Log::info('Service section reconciliation deferred: church service has no items yet', [
                'processing_id' => $processingLog->processing_id,
                'church_service_id' => $churchService->id,
            ]);

            return;
        }

        if ($processingLog->hasStoredServiceTranscript()) {
            DetectServiceStructure::dispatch($processingLog, true)
                ->onQueue(
                    $historicProcessingThroughput->historicQueueFor(DetectServiceStructure::class)
                        ?? (string) config('media-processing.queues.livestream', 'livestream-processing')
                );

            Log::info('Service section reconciliation delegated to structure re-detection', [
                'processing_id' => $processingLog->processing_id,
                'church_service_id' => $churchService->id,
            ]);

            return;
        }

        Log::warning('Service section reconciliation skipped: stored transcript unavailable', [
            'processing_id' => $processingLog->processing_id,
            'church_service_id' => $churchService->id,
        ]);
    }

    public function uniqueId(): string
    {
        return $this->processingLog->getKey().'-'.$this->churchService->getKey();
    }

    public function processingLogId(): int
    {
        return $this->processingLog->getKey();
    }

    public function churchServiceId(): int
    {
        return $this->churchService->getKey();
    }
}
