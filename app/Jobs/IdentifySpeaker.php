<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\ApplySpeakerNaming;
use App\Actions\EmbedSermonVoice;
use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Preacher\SpeakerNaming;
use App\Services\Preacher\SpeakerVoiceLibrary;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use OpenAI\Exceptions\ErrorException as OpenAIErrorException;
use OpenAI\Exceptions\TransporterException;

class IdentifySpeaker extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Transient infrastructure failures (network, 5xx) will be retried up to 3 times.
     * Deterministic no-match outcomes are caught internally and do not consume retries.
     */
    public int $tries = 3;

    /**
     * Allow up to 5 minutes for embedding extraction.
     */
    public int $timeout = 300;

    public function __construct(
        private MediaProcessingLog $processingLog
    ) {
        $this->onQueue(config('media-processing.speaker_identification.queue', 'speaker-identification'));
    }

    public function handle(EmbedSermonVoice $embedder, SpeakerNaming $naming, ApplySpeakerNaming $applier, SpeakerVoiceLibrary $library): void
    {
        $refreshed = $this->processingLog->fresh();
        if (! $refreshed) {
            Log::warning('IdentifySpeaker: processing log not found', [
                'processing_id' => $this->processingLog->processing_id,
            ]);

            return;
        }

        $this->processingLog = $refreshed;
        $this->initializeStepLogging($this->processingLog->processing_id);

        if ($this->isCancelled()) {
            Log::info('IdentifySpeaker job cancelled', [
                'processing_id' => $this->processingLog->processing_id,
            ]);

            return;
        }

        try {
            $this->logStepStart('identifying_speaker', 'Starting speaker identification');

            // Gate 1: Feature flag
            if (! config('media-processing.speaker_identification.enabled', false)) {
                $this->storeDecision('skipped', 'Speaker identification disabled');
                $this->logStepComplete('identifying_speaker', 'Skipped: feature disabled');

                return;
            }

            // Gate 2: Sermon must exist
            if (! $this->processingLog->sermon_id) {
                $this->storeDecision('skipped', 'No sermon record yet');
                $this->logStepComplete('identifying_speaker', 'Skipped: no sermon record');

                return;
            }

            $sermon = Sermon::query()->find($this->processingLog->sermon_id);

            if (! $sermon) {
                $this->storeDecision('skipped', 'Sermon record not found');
                $this->logStepComplete('identifying_speaker', 'Skipped: sermon not found');

                return;
            }

            // Gate 3: a confirmed name is never re-identified, so never overwritten.
            if ($sermon->preacher_source === PreacherSource::Id3) {
                $this->storeDecision('skipped_id3', 'Preacher assigned from ID3 tag');
                $this->logStepComplete('identifying_speaker', 'Skipped: ID3 preacher present');

                return;
            }

            if ($sermon->preacher_source === PreacherSource::Manual) {
                $this->storeDecision('skipped_confirmed', 'Preacher confirmed by hand');
                $this->logStepComplete('identifying_speaker', 'Skipped: confirmed preacher present');

                return;
            }

            // Gate 4: Audio must be long enough for reliable identification
            $minDuration = (int) config('media-processing.speaker_identification.min_duration', 30);

            if ($sermon->duration !== null && $sermon->duration < $minDuration) {
                $this->storeDecision('skipped_short', "Audio too short ({$sermon->duration}s < {$minDuration}s)");
                $this->logStepComplete('identifying_speaker', 'Skipped: audio too short');

                return;
            }

            // Embed this recording's own audio, then ask the naming rule (register P9): written
            // evidence names, the voice confirms, and a common speaker's voice alone may name.
            $located = $embedder->locate($sermon);

            if ($located === null) {
                $this->storeDecision('skipped_no_audio', 'The sermon has no audio to embed');
                $this->logStepComplete('identifying_speaker', 'Skipped: no audio');

                return;
            }

            // Gate 5: with no confirmed voice at all (a library not yet built) nothing can be
            // named, and judging that as "not named" would flag every new sermon.
            if ($library->isEmpty()) {
                $this->storeDecision('skipped_no_library', 'The voice library holds no confirmed recording');
                $this->logStepComplete('identifying_speaker', 'Skipped: empty voice library');

                return;
            }

            $embedder->embed($sermon, $located, $embedder->hash($located['disk'], $located['path']));

            $verdict = $naming->verdictForSermon($sermon);
            $details = ['naming' => $verdict->toArray()];
            $enforced = config('media-processing.speaker_identification.mode', 'shadow') === 'enforce';
            $mode = $enforced ? 'enforce' : 'shadow';

            if ($verdict->outcome === SpeakerNamingVerdict::NAMED && $enforced) {
                if ($applier->name($sermon, $verdict) === null) {
                    $this->storeDecision('stale', 'Preacher confirmed while identification ran; name not applied', $details);
                } else {
                    $this->storeDecision('matched', 'Preacher named by the naming rule', $details);

                    Log::info('IdentifySpeaker: preacher named', [
                        'processing_id' => $this->processingLog->processing_id,
                        'sermon_id' => $sermon->id,
                        'preacher_id' => $verdict->preacherId,
                        'basis' => $verdict->basis,
                        'voice_similarity' => $verdict->voiceSimilarity,
                    ]);
                }
            } elseif ($verdict->outcome === SpeakerNamingVerdict::NAMED) {
                // Any mode but enforce only proposes: the verdict is evidence on the run and the
                // sermon is not written, so its name, confidence and questions stand.
                $this->storeDecision('shadow_match', 'Named by the naming rule (shadow mode, not applied)', $details);
            } else {
                if ($enforced) {
                    $applier->flagForReview($sermon, $verdict->voiceSimilarity);
                }

                $this->storeDecision('no_match', $verdict->reason, $details);

                Log::info('IdentifySpeaker: not named', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermon->id,
                    'outcome' => $verdict->outcome,
                    'reason' => $verdict->reason,
                ]);
            }

            $this->logStepComplete('identifying_speaker', "Speaker identification completed: {$mode}");

        } catch (\Throwable $e) {
            if ($this->isTransientException($e)) {
                // Re-throw so the queue retries the job up to $tries times
                Log::warning('IdentifySpeaker job transient failure — will retry', [
                    'processing_id' => $this->processingLog->processing_id,
                    'error' => $e->getMessage(),
                    'attempts_remaining' => $this->tries - $this->attempts(),
                ]);

                throw $e;
            }

            // Deterministic failure: log and continue so the pipeline chain is not blocked
            Log::error('IdentifySpeaker job failed (non-blocking)', [
                'processing_id' => $this->processingLog->processing_id,
                'error' => $e->getMessage(),
            ]);

            $this->storeDecision('error', $e->getMessage());
            $this->logStepFailed('identifying_speaker', $e->getMessage());
        }
    }

    /**
     * Non-blocking: we do not mark the processing log as failed so the pipeline chain continues.
     */
    protected function onJobFailure(\Throwable $exception): void
    {
        $this->initializeStepLogging($this->processingLog->processing_id);
        $this->storeDecision('failed', 'All retries exhausted: '.$exception->getMessage());
        $this->logStepFailed('identifying_speaker', $exception->getMessage());
    }

    /**
     * Transient infrastructure failures should be retried by the queue.
     * These are distinct from deterministic no-match outcomes which must not retry.
     */
    private function isTransientException(\Throwable $e): bool
    {
        if ($e instanceof TransporterException) {
            return true;
        }

        if ($e instanceof ConnectionException) {
            return true;
        }

        if ($e instanceof OpenAIErrorException && $e->getStatusCode() >= 500) {
            return true;
        }

        return false;
    }

    /**
     * Store speaker identification decision in processing_metadata.
     *
     * @param  array<string, mixed>  $details
     */
    private function storeDecision(string $outcome, ?string $reason = null, array $details = []): void
    {
        $current = $this->processingLog->processing_metadata?->toArray() ?? [];

        $current['speaker_identification'] = array_merge(
            [
                'outcome' => $outcome,
                'reason' => $reason,
                'decided_at' => now()->toISOString(),
            ],
            $details
        );

        $this->processingLog->update(['processing_metadata' => $current]);
    }
}
