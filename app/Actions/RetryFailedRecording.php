<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ProcessingResult;
use App\Models\MediaProcessingLog;
use App\Services\Import\ImportIngressGate;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Support\Facades\Log;

/**
 * The admin screens' retry button. It takes the same path as the API's retry, with the two checks the
 * screens need for themselves: the import window the API's route refuses in its middleware, and that the
 * run has still failed, since the page may have been open a while.
 */
class RetryFailedRecording
{
    public function __construct(
        private readonly UnifiedMediaProcessor $processor,
        private readonly ImportIngressGate $importIngress,
    ) {}

    public function execute(MediaProcessingLog $run, ?int $userId): ProcessingResult
    {
        if ($this->importIngress->isBlocked()) {
            return ProcessingResult::failure(
                $run->processing_id,
                'Nothing has been started: recordings are paused for a scheduled archive import. Try again once it has finished.',
                'IMPORT_INGRESS_BLOCKED',
            );
        }

        if (! $run->refresh()->canBeRetriedByAdmin()) {
            return ProcessingResult::failure(
                $run->processing_id,
                'Nothing has been started: this recording is no longer marked as failed.',
                'PROCESSING_NOT_FAILED',
            );
        }

        $result = $this->processor->retry($run->processing_id);

        Log::warning('Media processing retry asked for by admin', [
            'processing_id' => $run->processing_id,
            'user_id' => $userId,
            'started' => $result->success,
            'error_code' => $result->errorCode,
        ]);

        return $result;
    }
}
