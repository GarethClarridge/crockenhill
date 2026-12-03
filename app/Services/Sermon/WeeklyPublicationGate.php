<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Data\SermonCreationOptions;
use App\Enums\SermonPublicationState;
use App\Jobs\PublishWeeklySermon;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Support\MediaAssetPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Register G18: a weekly sermon is created unpublished and published at the end of its chain only
 * when no check holds it.
 *
 * Before this, creation published the sermon at once, ahead of transcription and analysis, so a
 * check that ran later (W19's wrong-recording holds) could only flag a sermon already public. The
 * sermon now starts in the quarantine state historic already uses, marked under
 * `recording_metadata.publication_gate` as awaiting this gate. {@see PublishWeeklySermon}
 * settles it as the chain's last sermon step: published when nothing holds it, otherwise left held
 * for the operator, who publishes it from the admin once reviewed. A run that fails or is cancelled
 * after creation never reaches the gate, so the sermon stays unpublished (fails closed).
 *
 * Only the run's own sermon is gated. A talk is created when its section is approved for
 * publication, which is already its gate; historic sermons are released by the release path; and a
 * sermon a run merely updates keeps the publication it had.
 */
class WeeklyPublicationGate
{
    public const string KEY = 'publication_gate';

    public const string AWAITING = 'awaiting';

    public const string HELD = 'held';

    public const string PUBLISHED = 'published';

    public function __construct(
        private readonly SuspectRecordingHold $suspectRecording,
    ) {}

    /**
     * Whether a sermon this run creates waits for the gate.
     */
    public function appliesToCreation(MediaProcessingLog $run, SermonCreationOptions $options): bool
    {
        return $run->historic_import_operation_id === null
            && MediaAssetPath::holdingDisk() === null
            && $options->publishingSection === null;
    }

    /**
     * The attributes a gated sermon is created with.
     *
     * @return array{publication_state: SermonPublicationState, recording_metadata: array<string, mixed>}
     */
    public function withholdingAttributes(MediaProcessingLog $run): array
    {
        return [
            'publication_state' => SermonPublicationState::Quarantined,
            'recording_metadata' => [self::KEY => [
                'state' => self::AWAITING,
                'processing_id' => $run->processing_id,
                'withheld_at' => now()->toIso8601String(),
            ]],
        ];
    }

    /**
     * Whether the sermon is unpublished because this gate holds it, rather than for any other reason.
     */
    public function awaits(Sermon $sermon): bool
    {
        return $sermon->publication_state === SermonPublicationState::Quarantined
            && in_array($sermon->recording_metadata[self::KEY]['state'] ?? null, [self::AWAITING, self::HELD], true);
    }

    public function heldForReview(Sermon $sermon): bool
    {
        return $sermon->publication_state === SermonPublicationState::Quarantined
            && ($sermon->recording_metadata[self::KEY]['state'] ?? null) === self::HELD;
    }

    /**
     * Every reason the sermon may not be published yet; an empty list is the only clearance.
     *
     * @return list<string>
     */
    public function holds(Sermon $sermon): array
    {
        $checks = $this->suspectRecording->unreviewedChecks($sermon);

        return $checks === []
            ? []
            : ['It may hold the wrong recording ('.implode(', ', $checks).') and has not been reviewed.'];
    }

    /**
     * The chain's decision: publish the sermon when nothing holds it, otherwise leave it held.
     *
     * @return string|null the gate's state afterwards, or null when the gate does not hold this sermon
     */
    public function settle(Sermon $sermon): ?string
    {
        return DB::transaction(function () use ($sermon): ?string {
            $locked = Sermon::query()->lockForUpdate()->find($sermon->id);

            if (! $locked instanceof Sermon || ! $this->awaits($locked)) {
                return null;
            }

            $holds = $this->holds($locked);

            if ($holds === []) {
                $this->publish($locked, ['published_by' => 'pipeline']);

                return self::PUBLISHED;
            }

            $this->record($locked, [
                'state' => self::HELD,
                'held_at' => now()->toIso8601String(),
                'holds' => $holds,
            ]);

            Log::warning('Weekly sermon left unpublished for the operator: a check holds it', [
                'sermon_id' => $locked->id,
                'holds' => $holds,
            ]);

            return self::HELD;
        });
    }

    /**
     * The operator's decision on a sermon the gate held.
     *
     * @return list<string> why it was refused; empty when the sermon was published
     */
    public function publishAfterReview(Sermon $sermon, int $userId): array
    {
        return DB::transaction(function () use ($sermon, $userId): array {
            $locked = Sermon::query()->lockForUpdate()->find($sermon->id);

            if (! $locked instanceof Sermon || ! $this->heldForReview($locked)) {
                return ['The weekly publish gate must hold this sermon for review before it can be published.'];
            }

            $holds = $this->holds($locked);

            if ($holds !== []) {
                return $holds;
            }

            $this->publish($locked, ['published_by' => 'operator', 'published_by_user_id' => $userId]);

            return [];
        });
    }

    /**
     * @param  array<string, mixed>  $by
     */
    private function publish(Sermon $sermon, array $by): void
    {
        $sermon->publication_state = SermonPublicationState::Published;
        $this->record($sermon, [
            'state' => self::PUBLISHED,
            'published_at' => now()->toIso8601String(),
            ...$by,
        ]);

        Log::info('Weekly sermon published by the publish gate', ['sermon_id' => $sermon->id, ...$by]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function record(Sermon $sermon, array $changes): void
    {
        $metadata = $sermon->recording_metadata ?? [];
        $metadata[self::KEY] = [...($metadata[self::KEY] ?? []), ...$changes];

        $sermon->forceFill(['recording_metadata' => $metadata])->save();
    }
}
