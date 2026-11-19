<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\SpeakerIdentificationInterface;
use App\Data\SpeakerMatchResult;
use App\Enums\MediaType;
use App\Enums\PreacherSource;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\SpeakerProfile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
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

    public function handle(SpeakerIdentificationInterface $speakerService): void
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

            // Gate 5: Need at least one active speaker profile to compare against
            $provider = (string) config('media-processing.speaker_identification.provider', 'null');
            $modelVersion = (string) config('media-processing.speaker_identification.model_version', '');

            $profilesQuery = SpeakerProfile::query()->active()->with('preacher');

            if ($provider !== '' && $provider !== 'null') {
                $profilesQuery->where('provider', $provider);

                if ($modelVersion !== '') {
                    $profilesQuery->where('model_version', $modelVersion);
                }
            }

            /** @var Collection<int, SpeakerProfile> $profiles */
            $profiles = $profilesQuery->get();

            if ($profiles->isEmpty()) {
                $reason = 'No active speaker profiles';
                if ($provider !== '' && $provider !== 'null') {
                    $reason = "No active speaker profiles for provider '{$provider}'";
                    if ($modelVersion !== '') {
                        $reason .= " and model version '{$modelVersion}'";
                    }
                }

                $this->storeDecision('skipped_no_profiles', $reason);
                $this->logStepComplete('identifying_speaker', 'Skipped: no active profiles');

                return;
            }

            // Resolve the audio file path
            $audioPath = $this->resolveAudioPath();

            // Run identification. A sermon whose assets have been promoted holds
            // its audio on its own asset disk, not the configured sermon disk, so
            // a replay after promotion must read from there or find nothing.
            $assetDisk = is_string($sermon->asset_disk) && $sermon->asset_disk !== ''
                ? $sermon->asset_disk
                : null;

            $result = $speakerService->identify($audioPath, $profiles, $assetDisk);

            $mode = config('media-processing.speaker_identification.mode', 'shadow');
            $enforced = $mode === 'enforce';

            if ($result->errored) {
                $this->storeDecision('error', $result->reason ?? 'Speaker identification failed', $result->toLogArray());

                Log::error('IdentifySpeaker: provider error', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermon->id,
                    'reason' => $result->reason,
                ]);
            } elseif ($result->matched && $enforced && ! $this->applyMatch($sermon, $result)) {
                $this->storeDecision('stale', 'Preacher confirmed while identification ran; match not applied', $result->toLogArray());
            } elseif ($result->matched && $enforced) {
                $this->storeDecision('matched', 'Preacher identified and assigned', $result->toLogArray());

                Log::info('IdentifySpeaker: preacher assigned', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermon->id,
                    'preacher_id' => $result->matchedPreacherId,
                    'preacher_name' => $result->matchedPreacherName,
                    'top_score' => $result->topScore,
                ]);
            } elseif ($result->matched) {
                // Any mode but enforce only proposes: the result is evidence on the run and
                // the sermon is not written, so its name, confidence and questions stand.
                $this->storeDecision('shadow_match', 'Match found (shadow mode, not applied)', $result->toLogArray());

                Log::info('IdentifySpeaker: shadow match (not applied)', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermon->id,
                    'would_assign_preacher_id' => $result->matchedPreacherId,
                    'top_score' => $result->topScore,
                ]);
            } else {
                if ($enforced) {
                    $this->recordUnresolvedSpeaker($sermon, $result);
                }

                $this->storeDecision('no_match', $result->reason ?? 'Below threshold', $result->toLogArray());

                Log::info('IdentifySpeaker: no match', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermon->id,
                    'reason' => $result->reason,
                    'top_score' => $result->topScore,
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
     * Assign the match unless the name was confirmed while identification ran.
     *
     * Identification takes minutes, and a name confirmed in that window must not be
     * overwritten by a result computed before it existed, so the source is re-read under a
     * row lock rather than trusted from the copy loaded before identification.
     *
     * @return bool Whether the match was applied
     */
    private function applyMatch(Sermon $sermon, SpeakerMatchResult $result): bool
    {
        return $this->updateUnconfirmed($sermon, [
            'preacher_id' => $result->matchedPreacherId,
            'preacher' => $result->matchedPreacherName,
            'preacher_source' => PreacherSource::SpeakerModel->value,
            'preacher_confidence' => $result->topScore,
            'needs_preacher_review' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updateUnconfirmed(Sermon $sermon, array $attributes): bool
    {
        return DB::transaction(function () use ($sermon, $attributes): bool {
            $current = Sermon::query()
                ->whereKey($sermon->id)
                ->whereNotIn('preacher_source', [PreacherSource::Id3->value, PreacherSource::Manual->value])
                ->lockForUpdate()
                ->first();

            if (! $current instanceof Sermon) {
                return false;
            }

            $current->update($attributes);

            return true;
        });
    }

    /**
     * Record that the speaker is unknown, without inventing an answer.
     *
     * This previously assigned a "Visiting Speaker" fallback whenever `enforce` mode failed
     * to match. That was wrong in both directions: it overwrote whatever the pipeline had
     * already established, and it stamped a specific, plausible-looking preacher onto a
     * recording nobody had identified — so a declined match became indistinguishable from a
     * genuine visiting preacher. The cost was not hypothetical: 53 sermons carried
     * `preacher_source=default` with that name, and because the fallback is the model's own
     * output, none of them could serve as ground truth for measuring whether the model
     * worked. That is why a year of running produced no accuracy figure.
     *
     * Unknown is now recorded as unknown: the confidence is kept for calibration, the
     * sermon is flagged for a person, and the preacher fields are left exactly as they were.
     * The ranked shortlist is already stored in `processing_metadata` by the caller, so the
     * reviewer still gets the model's opinion — as a proposal rather than as a fact.
     */
    private function recordUnresolvedSpeaker(Sermon $sermon, SpeakerMatchResult $result): void
    {
        $this->updateUnconfirmed($sermon, [
            'preacher_confidence' => $result->topScore,
            'needs_preacher_review' => true,
        ]);
    }

    private function resolveAudioPath(): string
    {
        // A plain audio upload is the sermon itself; every other run, a whole service recorded
        // as sound included, embeds the sermon it cut, never the songs and readings around it.
        $path = match (true) {
            $this->processingLog->processing_type === MediaType::Audio && ! $this->processingLog->isWholeServiceRun() => $this->processingLog->source_file_path,
            default => $this->processingLog->audio_file_path,
        };

        if (empty($path)) {
            throw new \Exception('No audio file path found in processing log');
        }

        return $path;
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
