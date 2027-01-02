<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Enums\ProcessingStatus;
use App\Enums\ProcessingStep;
use App\Enums\SermonPublicationState;
use App\Enums\TalkType;
use App\Mail\ManualReviewRequired;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\ChurchService\ProcessingRunSupersessionService;
use App\Services\Media\Audio\TranscriptStorageService;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

/**
 * The one rule for which recording a service's sermon uses: a second recording takes its place only when a
 * person chooses that, whether or not the sermon is public (#1514).
 *
 * {@see UnifiedMediaProcessor} marks each new upload with {@see self::KEY}. A marked run whose service
 * already has a sermon or a recording from another run is held before any work is done, with its recording
 * kept, until someone chooses on the run's review page. A run with no mark was started some other way: it is
 * never held here, and {@see BetterSermonRecording} decides for it.
 */
class PublicSermonProtection
{
    /** `processing_metadata` key. Present: ask first. `replace` holds the answer, and `sermon_id` which sermon. */
    public const string KEY = 'sermon_replacement';

    private const array WORKING = [ProcessingStatus::Pending, ProcessingStatus::Started, ProcessingStatus::Processing];

    public function __construct(
        private readonly SermonCreationService $sermons,
        private readonly MediaProcessingRunTransitionService $transitions,
        private readonly TranscriptStorageService $transcripts,
        private readonly SermonFilenameParser $filenames,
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

        if (($choice['replace'] ?? null) !== true || $sermons->isEmpty() || $this->anotherRunWasChosenSince($run)) {
            return $sermons;
        }

        // Choosing to replace without saying which is an answer only while there is one to replace.
        $chosen = isset($choice['sermon_id'])
            ? $sermons->firstWhere('id', $choice['sermon_id'])
            : ($sermons->count() === 1 ? $sermons->first() : null);

        return $chosen instanceof Sermon && $this->refusal($chosen, $run) === null ? new Collection : $sermons;
    }

    /**
     * Whether the run has to stop for a person before it starts. Once it is working, only a sermon stops it.
     */
    public function mustAskBeforeWork(MediaProcessingLog $run): bool
    {
        $choice = self::choice($run);

        return $choice !== null
            && ($this->awaitingChoice($run)->isNotEmpty()
                || $this->otherRecordings($run)->contains(fn (MediaProcessingLog $other): bool => ($choice['replace'] ?? null) !== true
                    || self::wasChosenAfter($other, $run)));
    }

    /**
     * Why the run's recording cannot take the sermon's place, for the person choosing; null when it can.
     */
    public function refusal(Sermon $sermon, MediaProcessingLog $run): ?string
    {
        return match (true) {
            $sermon->asset_disk !== null && $sermon->asset_disk !== config('media-processing.storage.sermon_disk', 'public') => 'This sermon is part of the archive import and has not been released, so the new recording cannot replace it.',
            $this->isBeingFinishedElsewhere($sermon, $run) => 'This sermon is still being processed. Wait until that has finished, or cancel it, then choose.',
            ! $this->sermons->canReplaceRecording($sermon, $run) => 'The new recording has no video and this sermon has, so it cannot replace it.',
            default => null,
        };
    }

    /**
     * Whether the run may not speak for its service: it is held, it would replace a public sermon nobody chose
     * to replace, or the answer was to keep the sermon.
     */
    public function standsAside(MediaProcessingLog $run): bool
    {
        return (self::choice($run)['replace'] ?? null) === false
            || self::isHeldForChoice($run)
            || $this->awaitingChoice($run)->contains('publication_state', SermonPublicationState::Published);
    }

    /** Whether a person decides about this run's sermon, so that no other rule may. */
    public static function asksAPerson(MediaProcessingLog $run): bool
    {
        return self::choice($run) !== null;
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
     * Hold the run for a person when it would replace a sermon nobody chose to replace, or, before any work
     * is done, when its service already has another recording.
     */
    public function hold(MediaProcessingLog $run, bool $beforeWork = false): bool
    {
        $sermons = $this->awaitingChoice($run);

        if ($sermons->isEmpty() && ! ($beforeWork && $this->mustAskBeforeWork($run))) {
            $this->nameOnlySermon($run);

            return false;
        }

        $titles = $sermons->map(fn (Sermon $sermon): string => "“{$sermon->title}”")->implode(' and ');
        $reason = match ($sermons->count()) {
            0 => 'This service already has another recording. Nothing on the website has changed, and this recording has been kept. Choose whether to use it.',
            1 => "This service already has a sermon, {$titles}, from another recording. Nothing on the website has changed, and this recording has been kept. Choose whether it replaces that sermon.",
            default => "This service already has {$sermons->count()} sermons: {$titles}. Nothing on the website has changed, and this recording has been kept. Choose which sermon it replaces, if any.",
        };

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

    /** An answer that did not say which sermon is about the only one there is, and no other. */
    private function nameOnlySermon(MediaProcessingLog $run): void
    {
        if (! self::choseToReplace($run) || isset(self::choice($run)['sermon_id'])) {
            return;
        }

        $sermon = $this->protectedSermons($run)->first();

        if ($sermon instanceof Sermon) {
            $run->writeProcessingMetadata(static function (array $metadata) use ($sermon): array {
                $metadata[self::KEY]['sermon_id'] = $sermon->id;

                return $metadata;
            });
        }
    }

    /**
     * A person at the server, or a historic pass, asking for the run's sermon to be cut again is asking for its
     * result. A retry is not: a script can ask for one, and nobody has told the person asking what is at stake.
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
     * Take back an answer to keep the sermon, so that the question is asked again.
     *
     * @return bool whether that was the answer
     */
    public function reopen(MediaProcessingLog $run): bool
    {
        if ((self::choice($run)['replace'] ?? null) !== false) {
            return false;
        }

        $run->writeProcessingMetadata(static function (array $metadata): array {
            $metadata[self::KEY] = ['replace' => null];

            return $metadata;
        });
        $this->returnToService($run);

        return true;
    }

    /**
     * Keep what the sermon holds before the run's recording takes its place, for {@see self::giveBack()}.
     */
    public function rememberSermon(Sermon $sermon, MediaProcessingLog $run): void
    {
        if ($sermon->id === $run->sermon_id || $sermon->livestream_processing_id === $run->processing_id) {
            return;
        }

        $before = [
            'sermon_id' => $sermon->id,
            'attributes' => Arr::except($sermon->getRawOriginal(), ['id', 'created_at', 'updated_at']),
            // A sermon's transcript has one file, which the run writes over.
            'transcript' => $this->transcripts->readTranscriptFromPath((string) $sermon->transcript_file_path, $sermon->asset_disk),
            'run_video_file_path' => $run->video_file_path,
        ];

        $run->writeProcessingMetadata(static function (array $metadata) use ($before): array {
            $metadata[self::KEY]['before'] ??= $before;

            return $metadata;
        });
    }

    /**
     * Give the website back the sermon it had, when the run that was replacing it stopped before finishing.
     * A cancelled run may still be finishing a step that writes to the sermon, so it keeps what the sermon held
     * and gives it back once more when its last job sees the cancellation.
     */
    public function giveBack(MediaProcessingLog $run, bool $stepMayBeRunning = false): void
    {
        $before = self::choice($run)['before'] ?? null;

        if (! is_array($before)) {
            return;
        }

        DB::transaction(function () use ($run, $before, $stepMayBeRunning): void {
            $sermon = Sermon::query()->lockForUpdate()->find($before['sermon_id']);

            if ($sermon instanceof Sermon) {
                $sermon->setRawAttributes([...$sermon->getAttributes(), ...$before['attributes']])->save();

                if (is_string($before['transcript'])
                    && $this->transcripts->readTranscriptFromPath((string) $sermon->transcript_file_path, $sermon->asset_disk) !== $before['transcript']) {
                    $this->transcripts->storeTranscript($sermon->id, $before['transcript']);
                }
            }

            $run->writeProcessingMetadata(static function (array $metadata) use ($stepMayBeRunning): array {
                if (! $stepMayBeRunning) {
                    unset($metadata[self::KEY]['before']);
                }

                $metadata[self::KEY]['given_back'] = true;

                return $metadata;
            });
            $run->forceFill([
                'sermon_id' => null,
                'video_file_path' => $before['run_video_file_path'],
                'transcript_file_path' => null,
            ])->save();
        });

        Log::warning('The run stopped before finishing, so the sermon it was replacing has its recording back', [
            'processing_id' => $run->processing_id,
            'sermon_id' => $before['sermon_id'],
        ]);
    }

    /** The new recording has been through every step the sermon needs, so a later failure leaves it in place. */
    public function finishReplacement(MediaProcessingLog $run): void
    {
        if (isset(self::choice($run)['before'])) {
            $run->writeProcessingMetadata(static function (array $metadata): array {
                unset($metadata[self::KEY]['before']);

                return $metadata;
            });
        }
    }

    /**
     * A run whose sermon was given back has to make it again, wherever it stopped.
     */
    public function resumeFromSermon(MediaProcessingLog $run): void
    {
        if ((self::choice($run)['given_back'] ?? false) !== true) {
            return;
        }

        $run->writeProcessingMetadata(static function (array $metadata): array {
            unset($metadata[self::KEY]['given_back'], $metadata[self::KEY]['before']);

            return $metadata;
        });
        $run->update(['current_step' => in_array($run->processingPipelineProfile(), ['audio', 'video'], true)
            ? ProcessingStep::CreatingSermonRecord->value
            : ProcessingStep::Extraction->value]);
    }

    /**
     * Where the run keeps the sermon's video, so that the video it replaces is still there to give back.
     */
    public static function videoFolder(?MediaProcessingLog $run): ?string
    {
        return $run instanceof MediaProcessingLog && self::choseToReplace($run) ? $run->processing_id : null;
    }

    /**
     * @param  int|null  $sermonId  null when the service has other recordings but no sermon yet
     *
     * @throws InvalidArgumentException when the run is no longer waiting, cannot replace that sermon or cannot be started
     */
    public function replace(MediaProcessingLog $run, ?int $sermonId, int $userId): void
    {
        $reason = (string) $run->error_message;

        DB::transaction(function () use ($run, $sermonId, $userId): void {
            $sermons = $this->lockQuestion($run);
            $sermon = $sermonId === null ? null : $sermons->find($sermonId);

            if ($sermonId === null ? $sermons->isNotEmpty() : ! $sermon instanceof Sermon) {
                throw new InvalidArgumentException('The service’s sermons have changed since this page was opened. Reload the page.');
            }

            $refusal = $sermon instanceof Sermon
                ? $this->refusal($sermon, $run)
                : $this->otherRecordingsRefusal($this->otherRecordings($run));

            if ($refusal !== null) {
                throw new InvalidArgumentException($refusal);
            }

            $this->answer($run, ['replace' => true, ...($sermon instanceof Sermon ? ['sermon_id' => $sermon->id] : [])], $userId);
            $this->transitions->confirmManualReview($run, $userId);
            $this->returnToService($run);
        });

        try {
            app(ProcessingRunOrchestrator::class)->restartHeldRun($run);
        } catch (Throwable $exception) {
            report($exception);
            $this->transitions->markForManualReview($run->refresh(), MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT, $reason);

            throw new InvalidArgumentException('Processing could not be started, so nothing has changed. Please try again in a few minutes.', previous: $exception);
        }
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
                    ? $run->superseded_by_processing_log_id ?? $this->otherRecordings($run)->first()?->id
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
     * The service's sermons that have another run's recording, public or not. A run that has already made
     * its sermon replaces only its own, unless a person has since chosen another recording for it.
     *
     * @return Collection<int, Sermon>
     */
    public function protectedSermons(MediaProcessingLog $run): Collection
    {
        if ($this->hasItsOwnSermon($run)) {
            return new Collection;
        }

        $givenToAnother = $this->anotherRunWasChosenSince($run);

        return Sermon::query()
            ->where('date', $this->sermons->extractDate($run, $run->original_filename))
            ->where('service', $this->sermons->extractServiceType($run, $run->original_filename))
            ->where('content_type', TalkType::Sermon)
            ->orderBy('id')
            ->get()
            ->filter(fn (Sermon $sermon): bool => (filled($sermon->audio_file_path) || filled($sermon->video_file_path))
                && ($givenToAnother || $sermon->publication_state === SermonPublicationState::Published
                    || ($sermon->recording_metadata[WeeklyPublicationGate::KEY]['processing_id'] ?? null) !== $run->processing_id))
            ->values();
    }

    /**
     * Earlier uploads for the run's service that have no sermon, and later ones a person has since chosen: still
     * being processed, waiting for a person, or finished without one. One that failed or was set aside leaves the service with nothing to choose from.
     *
     * @return Collection<int, MediaProcessingLog>
     */
    public function otherRecordings(MediaProcessingLog $run): Collection
    {
        if ($this->hasItsOwnSermon($run)) {
            return new Collection;
        }

        $date = $this->sermons->extractDate($run, $run->original_filename);
        $service = $this->sermons->extractServiceType($run, $run->original_filename);

        // A run with no recorded date or service takes them from its filename. One with no date there
        // either is not counted: nobody knows which service it is.
        return MediaProcessingLog::query()
            ->whereKeyNot($run->getKey())
            ->whereNull('sermon_id')
            ->whereNull('superseded_at')
            ->where(fn (Builder $query): Builder => $query->whereDate('extracted_date', $date)->orWhereNull('extracted_date'))
            ->where(fn (Builder $query): Builder => $query->where('extracted_service', $service)->orWhereNull('extracted_service'))
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('status', [...self::WORKING, ProcessingStatus::Completed])
                ->orWhere(fn (Builder $query): Builder => $query
                    ->where('status', ProcessingStatus::Failed)
                    ->where('current_step', 'manual_review_required')))
            ->orderByDesc('id')
            ->get()
            ->reject(fn (MediaProcessingLog $other): bool => ($other->id > $run->id && ! self::wasChosenAfter($other, $run))
                || ($other->extracted_date ?? $this->filenames->tryExtractDateFromFilename($other->original_filename))?->toDateString() !== $date
                || $this->sermons->extractServiceType($other, $other->original_filename) !== $service
                || $other->isExcluded()
                || $other->retirementRecord() !== null
                || Sermon::query()->where('livestream_processing_id', $other->processing_id)->where('content_type', TalkType::Sermon)->exists())
            ->values();
    }

    /**
     * @param  Collection<int, MediaProcessingLog>  $recordings
     */
    public function otherRecordingsRefusal(Collection $recordings): ?string
    {
        return $recordings->contains(fn (MediaProcessingLog $other): bool => in_array($other->status, self::WORKING, true))
            ? 'The other recording is still being processed. Wait until that has finished, or cancel it, then choose.'
            : null;
    }

    private function hasItsOwnSermon(MediaProcessingLog $run): bool
    {
        return $this->ownSermonId($run) !== null && ! $this->anotherRunWasChosenSince($run);
    }

    private function ownSermonId(MediaProcessingLog $run): ?int
    {
        return $run->sermon_id
            ?? Sermon::query()->where('livestream_processing_id', $run->processing_id)->where('content_type', TalkType::Sermon)->first()?->id;
    }

    /**
     * Whether a person has chosen another recording for the run's sermon since the run was given it. The choice
     * counts before the other recording has reached the sermon, unless that run was cancelled first.
     */
    private function anotherRunWasChosenSince(MediaProcessingLog $run): bool
    {
        $sermonId = $this->ownSermonId($run);

        if ($sermonId === null) {
            return false;
        }

        return MediaProcessingLog::query()
            ->whereKeyNot($run->getKey())
            ->where(fn (Builder $query): Builder => $query
                ->where('sermon_id', $sermonId)
                ->orWhere(fn (Builder $query): Builder => $query
                    ->where('processing_metadata->'.self::KEY.'->sermon_id', $sermonId)
                    ->where('status', '!=', ProcessingStatus::Cancelled)))
            ->get()
            ->contains(fn (MediaProcessingLog $other): bool => self::wasChosenAfter($other, $run));
    }

    /** Whether a person chose the other recording, and has not chosen this run's since. */
    private static function wasChosenAfter(MediaProcessingLog $other, MediaProcessingLog $run): bool
    {
        return self::choseToReplace($other)
            && (! self::choseToReplace($run) || self::chosenAt($other)->isAfter(self::chosenAt($run)));
    }

    /** A file processed again on purpose was chosen when it was sent. */
    private static function chosenAt(MediaProcessingLog $run): CarbonInterface
    {
        $chosenAt = self::choice($run)['chosen_at'] ?? null;

        return is_string($chosenAt) ? Carbon::parse($chosenAt) : ($run->created_at ?? now());
    }

    /** Whether another run is still working on the sermon, and could write to it after this one. */
    private function isBeingFinishedElsewhere(Sermon $sermon, MediaProcessingLog $run): bool
    {
        return MediaProcessingLog::query()
            ->whereKeyNot($run->getKey())
            ->whereIn('status', self::WORKING)
            ->where(fn (Builder $query): Builder => $query
                ->where('sermon_id', $sermon->id)
                ->orWhereIn('processing_id', array_filter([
                    $sermon->livestream_processing_id,
                    $sermon->recording_metadata[WeeklyPublicationGate::KEY]['processing_id'] ?? null,
                ])))
            ->exists();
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
