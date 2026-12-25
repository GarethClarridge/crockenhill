<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Enums\SermonPublicationState;
use App\Enums\TalkType;
use App\Mail\ManualReviewRequired;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\ChurchService\ProcessingRunSupersessionService;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * A second recording of a service replaces its public sermon only when a person chooses that (#1514).
 *
 * {@see UnifiedMediaProcessor} marks each new upload with {@see self::KEY}. A marked run whose service
 * already has a sermon from another recording is held before any work is done, with its recording kept,
 * until someone chooses on the run's review page. A run with no mark was started some other way and is
 * never held here.
 */
class PublicSermonProtection
{
    /** `processing_metadata` key. Present: ask first. `replace` holds the answer, and `sermon_id` which sermon. */
    public const string KEY = 'sermon_replacement';

    public function __construct(
        private readonly SermonCreationService $sermons,
        private readonly MediaProcessingRunTransitionService $transitions,
    ) {}

    /**
     * The sermons the run would replace without anybody having chosen that. Empty when it may go on.
     *
     * @return Collection<int, Sermon>
     */
    public function awaitingChoice(MediaProcessingLog $run): Collection
    {
        $choice = self::choice($run);

        if ($choice === null) {
            return new Collection;
        }

        $sermons = $this->protectedSermons($run);

        if (($choice['replace'] ?? null) !== true) {
            return $sermons;
        }

        // Choosing to replace without saying which is an answer only while there is one to replace.
        $answered = isset($choice['sermon_id'])
            ? $sermons->contains('id', $choice['sermon_id']) || $sermons->isEmpty()
            : $sermons->count() < 2;

        return $answered ? new Collection : $sermons;
    }

    /**
     * Whether the run may not speak for its service: its question is open, or the answer was to keep the sermon.
     */
    public function standsAside(MediaProcessingLog $run): bool
    {
        return (self::choice($run)['replace'] ?? null) === false || $this->awaitingChoice($run)->isNotEmpty();
    }

    public static function choseToReplace(MediaProcessingLog $run): bool
    {
        return (self::choice($run)['replace'] ?? null) === true;
    }

    public static function isHeldForChoice(MediaProcessingLog $run): bool
    {
        return $run->isFailed()
            && $run->current_step === 'manual_review_required'
            && ($run->manualReviewMetadata()['reason_code'] ?? null) === MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT;
    }

    /**
     * Hold the run for a person when it would replace a sermon nobody chose to replace.
     */
    public function hold(MediaProcessingLog $run): bool
    {
        $sermons = $this->awaitingChoice($run);

        if ($sermons->isEmpty()) {
            return false;
        }

        $titles = $sermons->map(fn (Sermon $sermon): string => "“{$sermon->title}”")->implode(' and ');
        $reason = $sermons->count() === 1
            ? "This service already has a sermon, {$titles}, from another recording. Nothing on the website has changed, and this recording has been kept. Choose whether it replaces that sermon."
            : "This service already has {$sermons->count()} sermons: {$titles}. Nothing on the website has changed, and this recording has been kept. Choose which sermon it replaces, if any.";

        if (! $this->transitions->markForManualReview($run, MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT, $reason)) {
            return true;
        }

        Log::info('Run held: it would replace a sermon nobody chose to replace', [
            'processing_id' => $run->processing_id,
            'sermon_ids' => $sermons->modelKeys(),
        ]);

        // A run held part-way may already have given the service its songs.
        if ($run->churchService instanceof ChurchService) {
            app(ProcessingRunSupersessionService::class)->reconcile($run->churchService);
            $run->refresh();
        }

        try {
            Mail::to(config('media-processing.email.admin_email'))
                ->queue(new ManualReviewRequired($run->processing_id, $reason, []));
        } catch (\Exception $exception) {
            Log::warning('Failed to queue manual review required email, continuing', [
                'processing_id' => $run->processing_id,
                'email_error' => $exception->getMessage(),
            ]);
        }

        return true;
    }

    /**
     * A person asking for the run to be processed again is asking for its result.
     */
    public function allowOnRequest(MediaProcessingLog $run): void
    {
        if (self::choice($run) === null || self::choseToReplace($run)) {
            return;
        }

        $keptBefore = (self::choice($run)['replace'] ?? null) === false;
        $run->writeProcessingMetadata(static function (array $metadata): array {
            $metadata[self::KEY] = ['replace' => true, 'chosen_at' => now()->toIso8601String()];

            return $metadata;
        });

        if ($keptBefore) {
            $this->returnToService($run);
        }
    }

    /**
     * @throws InvalidArgumentException when the run is no longer waiting, or cannot replace that sermon
     */
    public function replace(MediaProcessingLog $run, int $sermonId, int $userId): void
    {
        DB::transaction(function () use ($run, $sermonId, $userId): void {
            $sermon = $this->lockQuestion($run)->find($sermonId);

            if (! $sermon instanceof Sermon) {
                throw new InvalidArgumentException('That sermon is no longer one this recording can replace. Reload the page.');
            }

            if (! $this->sermons->canReplaceRecording($sermon, $run)) {
                throw new InvalidArgumentException('This recording holds less than the one the sermon already has, so it cannot replace it.');
            }

            $this->answer($run, ['replace' => true, 'sermon_id' => $sermon->id], $userId);
            $this->transitions->confirmManualReview($run, $userId);
            $this->returnToService($run);
        });

        app(ProcessingRunOrchestrator::class)->restartHeldRun($run);
    }

    /**
     * @throws InvalidArgumentException when the run is no longer waiting
     */
    public function keepCurrent(MediaProcessingLog $run, int $userId): void
    {
        DB::transaction(function () use ($run, $userId): void {
            $holder = $this->lockQuestion($run)->first()?->livestream_processing_id;

            $this->answer($run, ['replace' => false], $userId);
            $this->transitions->markAsCancelled($run, 'The service kept the sermon it already had.');
            // The service's page and songs stay with the recording the sermon came from.
            $run->forceFill([
                'superseded_at' => now(),
                'superseded_by_processing_log_id' => $holder === null
                    ? $run->superseded_by_processing_log_id
                    : MediaProcessingLog::query()->where('processing_id', $holder)->value('id'),
            ])->save();
        });
    }

    /** The run competes for the service again; the next projection decides whose songs and other parts are used. */
    private function returnToService(MediaProcessingLog $run): void
    {
        $run->forceFill(['superseded_at' => null, 'superseded_by_processing_log_id' => null])->save();
    }

    /**
     * @return Collection<int, Sermon>
     */
    private function lockQuestion(MediaProcessingLog $run): Collection
    {
        MediaProcessingLog::query()->whereKey($run->getKey())->lockForUpdate()->first();
        $run->refresh();

        if (! self::isHeldForChoice($run)) {
            throw new InvalidArgumentException('This recording is no longer waiting for a choice.');
        }

        return $this->protectedSermons($run);
    }

    /**
     * @param  array{replace: bool, sermon_id?: int}  $choice
     */
    private function answer(MediaProcessingLog $run, array $choice, int $userId): void
    {
        $run->writeProcessingMetadata(static function (array $metadata) use ($choice, $userId): array {
            $metadata[self::KEY] = [...$choice, 'chosen_by_user_id' => $userId, 'chosen_at' => now()->toIso8601String()];

            return $metadata;
        });
    }

    /**
     * The service's sermons that have a recording and are public, or about to be: a sermon still being
     * checked by a run in progress could be published while this one works. A run that has already made
     * its sermon replaces only its own.
     *
     * @return Collection<int, Sermon>
     */
    public function protectedSermons(MediaProcessingLog $run): Collection
    {
        if ($run->sermon_id !== null || Sermon::query()->where('livestream_processing_id', $run->processing_id)->exists()) {
            return new Collection;
        }

        return Sermon::query()
            ->where('date', $this->sermons->extractDate($run, $run->original_filename))
            ->where('service', $this->sermons->extractServiceType($run, $run->original_filename))
            ->where('content_type', TalkType::Sermon)
            ->orderBy('id')
            ->get()
            ->filter(fn (Sermon $sermon): bool => (filled($sermon->audio_file_path) || filled($sermon->video_file_path))
                && ($sermon->publication_state === SermonPublicationState::Published || $this->isBeingFinished($sermon)))
            ->values();
    }

    private function isBeingFinished(Sermon $sermon): bool
    {
        $gate = $sermon->recording_metadata[WeeklyPublicationGate::KEY] ?? null;

        return is_array($gate)
            && ($gate['state'] ?? null) === WeeklyPublicationGate::AWAITING
            && MediaProcessingLog::query()->where('processing_id', $gate['processing_id'] ?? null)->first()?->status->isInProgress() === true;
    }

    /**
     * @return array<string, mixed>|null null when the run was started without the question
     */
    private static function choice(MediaProcessingLog $run): ?array
    {
        $choice = $run->processing_metadata?->toArray()[self::KEY] ?? null;

        return is_array($choice) ? $choice : null;
    }
}
