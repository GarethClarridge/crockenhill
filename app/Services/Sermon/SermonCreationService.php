<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Data\SermonCreationOptions;
use App\Data\ServiceSectionMetadata;
use App\Enums\MediaType;
use App\Enums\PreacherSource;
use App\Enums\SermonPublicationState;
use App\Enums\SermonReferenceProvenance;
use App\Enums\SermonRichnessLevel;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\SermonTitleProvenance;
use App\Enums\SermonUpsertAction;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Enums\TitleGenerationStrategy;
use App\Exceptions\MediaCustodyMismatch;
use App\Exceptions\SeedResidueException;
use App\Exceptions\SermonRichnessDowngradeException;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Preacher\PreacherResolutionService;
use App\Support\NonPersonPreacherName;
use App\Support\PlaceholderSermonTitle;
use App\Support\PublicationCandidate;
use App\Support\SeedSignature;
use App\Support\SermonTitleCase;
use App\Traits\SanitizesLogData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @phpstan-type TitleGenerationContext array{
 *     filename: string,
 *     ai_analysis?: array{title: string, series: string|null, reference: string|null, points: list<string>, summary: string|null, transcript: string}|null,
 *     custom_title?: string|null,
 *     id3_title?: string|null,
 *     processing_log?: \App\Models\MediaProcessingLog|null,
 *     date?: string,
 *     service?: \App\Enums\SermonService
 * }
 */
class SermonCreationService
{
    use SanitizesLogData;

    public function __construct(
        private readonly PreacherResolutionService $preacherResolutionService,
        private readonly SermonFilenameParser $filenameParser,
        private readonly SermonSlugGenerator $slugGenerator,
        private readonly WeeklyPublicationGate $weeklyPublicationGate,
    ) {}

    /**
     * Create or update a sermon record based on a "richness-aware" upsert strategy.
     *
     * This method manages the lifecycle of sermon records when new media is processed.
     * It uses a richness hierarchy (Livestream > Video > Audio) to decide whether to:
     *
     * - **Enrich**: Incoming pipeline is richer than the existing record (e.g., adding
     *   video to an audio-only sermon). Preserves manual edits and identity-shaping fields.
     * - **Replace**: Incoming and existing have same richness (e.g., re-uploading audio).
     *   Refreshes mutable media and AI-derived fields while preserving manual edits.
     * - **Reject**: Refuse to downgrade (e.g., uploading audio for a sermon that
     *   already has video).
     *
     * Match criteria for existing records: a section-published talk is the talk
     * its section published (`published_sermon_id`, or the id a classification
     * refresh recorded when it superseded the section), and takes the section's
     * reviewed type; otherwise (date, service, content_type), never claiming a
     * talk another section already published.
     *
     * @param  MediaProcessingLog  $processingLog  The log of the current processing run
     * @param  SermonCreationOptions  $options  Consolidated options and metadata for creation
     * @return Sermon The created or updated sermon model
     *
     * @throws SermonRichnessDowngradeException When attempting to overwrite a richer record
     * @throws SeedResidueException When the matching row still carries seeded sample values
     * @throws \Exception For underlying service or repository failures
     */
    public function createSermon(
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options
    ): Sermon {
        if (! $processingLog->resultsAwaitRelease()) {
            return $this->upsert($processingLog, $options, recordOwnership: false);
        }

        return DB::transaction(function () use ($processingLog, $options): Sermon {
            MediaProcessingLog::query()->lockForUpdate()->findOrFail($processingLog->id);

            return $this->upsert($processingLog, $options, recordOwnership: true);
        });
    }

    private function upsert(MediaProcessingLog $processingLog, SermonCreationOptions $options, bool $recordOwnership): Sermon
    {
        $sermonDate = $options->date ?? $this->extractDate($processingLog, $options->originalFilename);
        $service = $options->service ?? $this->extractServiceType($processingLog, $options->originalFilename);

        $existing = $this->findSectionTalk($options)
            ?? $this->findBoundSermon($processingLog, $options, $sermonDate, $service);

        $existing ??= $this->findSermonChosenForReplacement($processingLog, $options, $sermonDate, $service);

        $matchedByOccasion = $existing === null;
        $existing ??= $this->findByDateServiceAndType($sermonDate, $service, $options);

        if (blank($existing)) {
            $sermon = $this->createFresh($processingLog, $options, $sermonDate, $service);
            if ($recordOwnership) {
                $processingLog->writeProcessingMetadata(static function (array $metadata) use ($sermon): array {
                    $metadata['created_sermon_ids'][] = $sermon->id;

                    return $metadata;
                });
            }

            return $this->withRecordingCompleteness($this->withReviewedSeries($sermon, $options), $processingLog, $options);
        }

        if ($recordOwnership) {
            $existing = Sermon::query()->lockForUpdate()->findOrFail($existing->id);
            $this->recordIncumbent($existing, $processingLog);
        }

        // The occasion alone never authorises replacing a recording owned by a run, even
        // when its files are still on the same staging disk as the new candidate.
        if ($matchedByOccasion && $options->publishingSection?->section_type === ServiceSectionType::ShortTalk
            && ($existing->livestream_processing_id !== null
                || ($existing->asset_disk !== null && $existing->asset_disk === config('media-processing.storage.historic_staging_disk')))) {
            throw new MediaCustodyMismatch("Sermon {$existing->id} has no verified link to this talk; refusing media replacement.");
        }

        $this->assertNotSeeded($existing);
        $this->assertMediaCustodyMatches($existing, $processingLog, $options);

        $existingLevel = $this->detectExistingRichness($existing);
        $incomingLevel = $this->detectIncomingRichness($processingLog, $options);
        $action = $this->decideUpsertAction($existingLevel, $incomingLevel);

        $chosen = $options->publishingSection === null && PublicSermonProtection::choseToReplace($processingLog);

        // Kinds rank recordings only where no person was asked to choose.
        if ($action === SermonUpsertAction::Reject && $options->publishingSection === null
            && PublicSermonProtection::asksAPerson($processingLog)
            && ($chosen ? $this->canReplaceRecording($existing, $processingLog) : blank($existing->audio_file_path) && blank($existing->video_file_path))) {
            $action = SermonUpsertAction::Replace;
        }

        if ($chosen) {
            app(PublicSermonProtection::class)->rememberSermon($existing, $processingLog);
            // The sermon keeps its video until the new one is stored: until then the run's is a working file.
            $options = $options->withoutVideo();
        }

        $sermon = $this->withRecordingCompleteness($this->withReviewedSeries(match ($action) {
            SermonUpsertAction::Enrich => $this->enrichExisting($existing, $processingLog, $options),
            SermonUpsertAction::Replace => $this->replaceExisting($existing, $processingLog, $options),
            SermonUpsertAction::Reject => $this->rejectOrForce(
                $existing,
                $processingLog,
                $options,
                $service,
                $existingLevel,
                $incomingLevel,
            ),
        }, $options), $processingLog, $options);

        return $chosen ? $this->nowFrom($sermon, $processingLog, $options) : $sermon;
    }

    /**
     * Name the chosen run as the sermon's source, whatever kind of recording it had before.
     */
    private function nowFrom(Sermon $sermon, MediaProcessingLog $processingLog, SermonCreationOptions $options): Sermon
    {
        $updates = ['source_type' => $options->sourceType];

        if (! $processingLog->isWholeServiceRun()) {
            $updates += ['livestream_processing_id' => null, 'segment_start_time' => null, 'segment_end_time' => null];
        }

        if ($this->weeklyPublicationGate->awaits($sermon)) {
            $metadata = $sermon->recording_metadata ?? [];
            $metadata[WeeklyPublicationGate::KEY]['processing_id'] = $processingLog->processing_id;
            $updates['recording_metadata'] = $metadata;
        }

        $sermon->forceFill($updates)->save();

        return $sermon;
    }

    private function recordIncumbent(Sermon $sermon, MediaProcessingLog $run): void
    {
        $run->writeProcessingMetadata(static function (array $metadata) use ($sermon): array {
            if (in_array($sermon->id, (array) ($metadata['created_sermon_ids'] ?? []), true)
                || in_array($sermon->id, array_column((array) ($metadata['bound_rows_before_run'] ?? []), 'sermon_id'), true)) {
                return $metadata;
            }

            $attributes = $sermon->getRawOriginal();
            unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
            $metadata['bound_rows_before_run'][] = ['sermon_id' => $sermon->id, 'attributes' => $attributes];

            return $metadata;
        });
    }

    /**
     * Mark what the recording is missing: its ending (R1) or sound lost to a dead feed inside it.
     *
     * The main sermon takes the run's judgement of how its recording ends, and any sermon or talk
     * whose own section carries the dead-feed flag is partial, since those words cannot be restored.
     * A complete recording clears a flag the pipeline set before; an ambiguous ending alone changes
     * nothing and waits for the operator. A flag the pipeline did not set (by hand, or imported) is
     * never touched, nor one the operator cleared, so a retry keeps a manual decision.
     */
    private function withRecordingCompleteness(Sermon $sermon, MediaProcessingLog $processingLog, SermonCreationOptions $options): Sermon
    {
        $assessment = $options->publishingSection instanceof ServiceSection
            ? null
            : data_get($processingLog->processing_metadata?->toArray(), 'recording_tail');
        $assessment = is_array($assessment) ? $assessment : null;
        $recorded = $sermon->recording_metadata ?? [];
        $deadFeed = $this->hasDeadFeedInside($processingLog, $options->publishingSection);
        $deadFeedCleared = ! $deadFeed && ($recorded['dead_feed_inside'] ?? false) === true;

        if ($assessment === null && ! $deadFeed && ! $deadFeedCleared) {
            return $sermon;
        }

        $source = $recorded['partial_recording_source'] ?? null;
        // An operator's decision either way is theirs (`manual`); otherwise the pipeline owns an unset flag or one it set.
        $pipelineOwnsFlag = $source !== 'manual' && (! $sermon->partial_recording || $source === 'pipeline');
        $proposed = $deadFeed ? true : ($assessment['partial_recording'] ?? ($deadFeedCleared ? false : null));
        $updates = ['recording_metadata' => [
            ...$recorded,
            ...($assessment === null ? [] : [
                'tail' => $assessment['tail'] ?? null,
                'decision' => $assessment['decision'] ?? null,
                'last_words' => $assessment['last_words'] ?? null,
            ]),
            'dead_feed_inside' => $deadFeed,
            'processing_id' => $processingLog->processing_id,
            'assessed_at' => now()->toIso8601String(),
        ]];

        if (is_bool($proposed) && $pipelineOwnsFlag) {
            $updates['partial_recording'] = $proposed;
            $updates['recording_metadata']['partial_recording_source'] = $proposed ? 'pipeline' : null;
        }

        $sermon->forceFill($updates)->save();

        return $sermon;
    }

    /**
     * Whether the recording's own section (a talk's, or the run's sermon sections) lost sound inside it.
     */
    private function hasDeadFeedInside(MediaProcessingLog $processingLog, ?ServiceSection $publishingSection): bool
    {
        $sections = $publishingSection instanceof ServiceSection
            ? collect([$publishingSection])
            : $processingLog->serviceSections()->where('section_type', ServiceSectionType::Sermon->value)->get();

        return $sections->contains(fn (ServiceSection $section): bool => in_array(
            ServiceStructureValidator::FLAG_TALK_AUDIO_DROPOUT,
            (array) ($section->metadata?->toArray()['review_flags'] ?? []),
            true,
        ));
    }

    /**
     * Give the talk the series its section's operator accepted, whether the talk is new or
     * already published, without a recut.
     *
     * A series already on the talk that differs is the curated or manual one unless this
     * section itself last wrote it: it is kept, the refusal is logged, and the conflict is
     * recorded on the section beside its other series facts for the operator to settle.
     */
    private function withReviewedSeries(Sermon $sermon, SermonCreationOptions $options): Sermon
    {
        $reviewed = $options->reviewedSeries;
        $section = $options->publishingSection;

        if (blank($reviewed) || ! $section instanceof ServiceSection) {
            return $sermon;
        }

        $metadata = $section->metadata?->toArray() ?? [];
        $record = is_array($metadata['talk_type']['series_publication'] ?? null) ? $metadata['talk_type']['series_publication'] : [];
        $existing = $sermon->series;
        $ownsExisting = ($record['status'] ?? null) === 'applied' && ($record['sermon_id'] ?? null) === $sermon->id && ($record['value'] ?? null) === $existing;

        if (blank($existing) || $existing === $reviewed || $ownsExisting) {
            if ($existing !== $reviewed) {
                $sermon->forceFill(['series' => $reviewed])->save();
            }

            $metadata['talk_type']['series_publication'] = [
                'status' => 'applied', 'sermon_id' => $sermon->id, 'value' => $reviewed, 'at' => now()->toIso8601String(),
            ];
        } else {
            Log::warning('SermonCreationService: kept the talk\'s existing series over the reviewed series', $this->sanitizeArrayForLog([
                'sermon_id' => $sermon->id,
                'service_section_id' => $section->id,
            ]));

            $metadata['talk_type']['series_publication'] = [
                'status' => 'conflict', 'sermon_id' => $sermon->id, 'existing' => $existing, 'reviewed' => $reviewed, 'at' => now()->toIso8601String(),
            ];
        }

        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();

        return $sermon->refresh();
    }

    /**
     * A real recording must never inherit sample values. Adopting a seeded row
     * would keep its title, slug, reference and series, so refuse loudly: a
     * silent skip would leave a duplicate date/service row behind.
     *
     * @throws SeedResidueException
     */
    private function assertNotSeeded(Sermon $existing): void
    {
        $seeded = SeedSignature::matchesSermon($existing);

        if ($seeded === []) {
            return;
        }

        $fields = implode(', ', array_map(
            static fn (string $field, string $value): string => "{$field}='{$value}'",
            array_keys($seeded),
            $seeded,
        ));

        throw new SeedResidueException(
            "Sermon {$existing->id} ({$existing->slug}) carries seeded values ({$fields}); refusing to attach a real recording to it. Run sermons:clear-seeded-residue first.",
        );
    }

    private function assertMediaCustodyMatches(Sermon $sermon, MediaProcessingLog $processingLog, SermonCreationOptions $options): void
    {
        $outputDisk = (string) config('media-processing.storage.sermon_disk', 'public');

        if ($sermon->asset_disk !== null && $sermon->asset_disk !== $outputDisk
            && ! $this->isCorpusRecutOfOwnQuarantinedTalk($sermon, $processingLog, $options, $outputDisk)) {
            throw new MediaCustodyMismatch(
                "Sermon {$sermon->id} is owned by disk {$sermon->asset_disk}; refusing media replacement from {$outputDisk}."
            );
        }
    }

    /**
     * A corpus re-cut of a section's own talk may publish over the quarantined row: its files have
     * paths of their own, so the earlier cut's stay, and {@see self::historicCustody()} returns the
     * row to staging until promotion. Public rows and other runs' rows keep the refusal.
     */
    private function isCorpusRecutOfOwnQuarantinedTalk(
        Sermon $sermon,
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options,
        string $outputDisk,
    ): bool {
        // Asked of the candidate, which keeps it: promotion spends the run's re-extraction marker.
        return $options->publishingSection instanceof ServiceSection
            && PublicationCandidate::talkPublishesToOwnPaths($options->publishingSection, $sermon)
            && $this->findSectionTalk($options)?->is($sermon) === true
            && $sermon->publication_state === SermonPublicationState::Quarantined
            && $sermon->historic_import_operation_id === $processingLog->historic_import_operation_id
            && $sermon->asset_disk === config('media-processing.storage.historic_quarantine_disk')
            && $outputDisk === config('media-processing.storage.historic_staging_disk');
    }

    /**
     * The talk a section already published is that section's, whatever its type
     * was: an operator who re-approves it under another type retypes the talk
     * rather than publishing a second one.
     */
    private function findSectionTalk(SermonCreationOptions $options): ?Sermon
    {
        $section = $options->publishingSection;

        if (! $section instanceof ServiceSection) {
            return null;
        }

        $talk = $this->talkPublishedBy($section, $section->published_sermon_id)
            ?? $this->talkPublishedBy($section, $section->metadata?->toArray()['superseded']['previous_published_sermon_id'] ?? null);

        if ($talk instanceof Sermon && $talk->content_type !== $options->contentType) {
            $talk->update(['content_type' => $options->contentType]);
        }

        return $talk;
    }

    /**
     * The row a run was bound to re-cut, when it carries a binding
     * (`processing_metadata.sermon_binding`). An occasion can hold two sermon
     * rows, so its date and service alone would choose between them
     * arbitrarily: the main sermon takes the bound row, and a talk section the
     * first linked row no other section has published. A binding to a row of
     * another occasion is refused, never followed.
     *
     * @throws RuntimeException when the bound row is missing or belongs to another occasion
     */
    private function findBoundSermon(MediaProcessingLog $processingLog, SermonCreationOptions $options, Carbon|string $date, SermonService $service): ?Sermon
    {
        $binding = data_get($processingLog->processing_metadata?->toArray(), 'sermon_binding');

        if (! is_array($binding)) {
            return null;
        }

        $section = $options->publishingSection;

        if ($options->contentType === TalkType::Sermon) {
            $ids = is_int($binding['main_sermon_id'] ?? null) ? [$binding['main_sermon_id']] : [];
        } elseif ($section instanceof ServiceSection) {
            $ids = array_values(array_filter((array) ($binding['linked_section_sermon_ids'] ?? []), 'is_int'));
        } else {
            return null;
        }

        $dateString = $date instanceof Carbon ? $date->toDateString() : $date;

        foreach ($ids as $id) {
            $row = Sermon::query()->find($id);

            if (! $row instanceof Sermon || $row->date->toDateString() !== $dateString || $row->service !== $service) {
                throw new RuntimeException("Run {$processingLog->processing_id} is bound to sermon {$id}, which is not a sermon of {$dateString} {$service->value} here.");
            }

            if ($options->contentType === TalkType::Sermon) {
                return $row;
            }

            $talk = $this->talkPublishedBy($section, $id);

            if ($talk instanceof Sermon) {
                if ($talk->content_type !== $options->contentType) {
                    $talk->update(['content_type' => $options->contentType]);
                }

                return $talk;
            }
        }

        return null;
    }

    /**
     * The sermon a person chose for this recording to replace, where a service holds more than one (#1514).
     */
    private function findSermonChosenForReplacement(MediaProcessingLog $processingLog, SermonCreationOptions $options, Carbon|string $date, SermonService $service): ?Sermon
    {
        $chosenId = data_get($processingLog->processing_metadata?->toArray(), PublicSermonProtection::KEY.'.sermon_id');

        if (! is_int($chosenId) || $options->contentType !== TalkType::Sermon || $options->publishingSection !== null) {
            return null;
        }

        return Sermon::query()
            ->whereKey($chosenId)
            ->where('date', $date instanceof Carbon ? $date->toDateString() : $date)
            ->where('service', $service)
            ->where('content_type', TalkType::Sermon)
            ->first();
    }

    /**
     * Whether a person may choose the run's recording for the sermon: any may be, except sound for video.
     */
    public function canReplaceRecording(Sermon $sermon, MediaProcessingLog $processingLog): bool
    {
        return blank($sermon->video_file_path) || $this->incomingMediaType($processingLog) !== MediaType::Audio;
    }

    /**
     * A recorded link counts only while no other section has since published that talk.
     */
    private function talkPublishedBy(ServiceSection $section, mixed $sermonId): ?Sermon
    {
        if (! is_int($sermonId)) {
            return null;
        }

        return Sermon::query()
            ->whereKey($sermonId)
            ->whereDoesntHave(
                'publishedServiceSection',
                fn (Builder $sections): Builder => $sections->whereKeyNot($section->getKey()),
            )
            ->first();
    }

    /**
     * Two talks of one type can share a service (two testimonies), so the
     * date/service/type key alone would let the second overwrite the first.
     */
    private function findByDateServiceAndType(
        Carbon|string $date,
        SermonService $service,
        SermonCreationOptions $options,
    ): ?Sermon {
        $section = $options->publishingSection;
        $dateString = $date instanceof Carbon ? $date->toDateString() : $date;

        $query = Sermon::query()
            ->where('date', $dateString)
            ->where('service', $service)
            ->where('content_type', $options->contentType);

        if ($section instanceof ServiceSection) {
            $query->whereDoesntHave(
                'publishedServiceSection',
                fn (Builder $sections): Builder => $sections->whereKeyNot($section->getKey()),
            );
        }

        return $query->first();
    }

    private function generateUniqueSlug(string $title, ?int $excludeSermonId = null): string
    {
        return $this->slugGenerator->generate($title, $excludeSermonId);
    }

    /**
     * @throws SermonRichnessDowngradeException
     */
    private function rejectOrForce(
        Sermon $existing,
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options,
        SermonService $service,
        SermonRichnessLevel $existingLevel,
        SermonRichnessLevel $incomingLevel,
    ): Sermon {
        if ($options->forceOverwrite) {
            Log::warning('SermonCreationService: forceOverwrite bypassed richness downgrade rejection', $this->sanitizeArrayForLog([
                'sermon_id' => $existing->id,
                'processing_id' => $processingLog->processing_id,
                'existing_level' => $existingLevel->name,
                'incoming_level' => $incomingLevel->name,
            ]));

            return $this->replaceExisting($existing, $processingLog, $options);
        }

        Log::warning('SermonCreationService: rejecting richness downgrade', $this->sanitizeArrayForLog([
            'sermon_id' => $existing->id,
            'processing_id' => $processingLog->processing_id,
            'existing_level' => $existingLevel->name,
            'incoming_level' => $incomingLevel->name,
        ]));

        throw SermonRichnessDowngradeException::forExisting(
            $existing,
            $service,
            $this->incomingMediaType($processingLog),
        );
    }

    private function detectExistingRichness(Sermon $existing): SermonRichnessLevel
    {
        if (filled($existing->livestream_processing_id)) {
            return $existing->source_type === SermonSourceType::AudioService || blank($existing->video_file_path)
                ? SermonRichnessLevel::AudioService
                : SermonRichnessLevel::Livestream;
        }

        if (filled($existing->video_file_path)) {
            return SermonRichnessLevel::Video;
        }

        return SermonRichnessLevel::Audio;
    }

    private function detectIncomingRichness(MediaProcessingLog $processingLog, SermonCreationOptions $options): SermonRichnessLevel
    {
        if ($options->sourceType === SermonSourceType::AudioService) {
            return SermonRichnessLevel::AudioService;
        }

        return $this->richnessOf($this->incomingMediaType($processingLog));
    }

    private function richnessOf(MediaType $mediaType): SermonRichnessLevel
    {
        return match ($mediaType) {
            MediaType::Livestream => SermonRichnessLevel::Livestream,
            MediaType::Video => SermonRichnessLevel::Video,
            MediaType::Audio => SermonRichnessLevel::Audio,
        };
    }

    private function incomingMediaType(MediaProcessingLog $processingLog): MediaType
    {
        return $processingLog->processing_type;
    }

    private function decideUpsertAction(SermonRichnessLevel $existing, SermonRichnessLevel $incoming): SermonUpsertAction
    {
        if ($incoming->value > $existing->value) {
            return SermonUpsertAction::Enrich;
        }

        if ($incoming->value === $existing->value) {
            return SermonUpsertAction::Replace;
        }

        return SermonUpsertAction::Reject;
    }

    /**
     * Upgrade: incoming pipeline is richer than the existing record.
     * Manual edits and identity-shaping fields (slug/title/date/service/notes) are preserved.
     *
     * The media is replaced as a set. The richer run's MP3 is cut from the same
     * treated sound as its video, and its duration is that cut's, so neither the
     * old MP3 nor the old length is kept beside it: a re-cut that left the old
     * file published would not be a re-cut.
     */
    private function enrichExisting(
        Sermon $existing,
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options,
    ): Sermon {
        $updates = [];

        if (filled($options->audioFilePath)) {
            $updates['audio_file_path'] = $options->audioFilePath;
            $updates += $existing->recordingRecoveredAttributes();
            $this->refreshFiletype($existing, $options, $updates);
        }

        if (filled($options->videoFilePath)) {
            $updates['video_file_path'] = $options->videoFilePath;
        }

        if (filled($options->livestreamProcessingId)) {
            $updates['livestream_processing_id'] = $options->livestreamProcessingId;
        }

        if (filled($options->segmentStartTime)) {
            $updates['segment_start_time'] = $options->segmentStartTime;
        }

        if (filled($options->segmentEndTime)) {
            $updates['segment_end_time'] = $options->segmentEndTime;
        }

        // Upgrade source_type if incoming is richer.
        if ($this->shouldUpgradeSourceType($existing, $options)) {
            $updates['source_type'] = $options->sourceType;
        }

        // Set-if-null fields: AI-derived metadata fills in gaps without overwriting.
        $this->fillIfBlank($existing, $updates, 'transcript_file_path', $options->transcriptFilePath);
        $this->fillSeriesIfBlank($existing, $options, $updates);
        $this->fillReferenceIfBlank($existing, $options, $updates);
        $this->fillPointsIfBlank($existing, $options, $updates);

        if (filled($options->resolvedDuration())) {
            $updates['duration'] = $options->resolvedDuration();
        }

        // Preacher: only replace the placeholder "Visiting Speaker" default.
        if ($existing->preacher_source === PreacherSource::Default) {
            $resolved = $this->resolvePreacherAssignment($options);

            if ($resolved['preacher_source'] !== PreacherSource::Default) {
                $updates['preacher'] = $resolved['preacher_model']->name;
                $updates['preacher_id'] = $resolved['preacher_model']->id;
                $updates['preacher_source'] = $resolved['preacher_source'];
                $updates['preacher_confidence'] = $resolved['preacher_confidence'];
                $updates['needs_preacher_review'] = $resolved['needs_review'];
            }
        }

        if (filled($updates)) {
            $existing->fill($updates)->forceFill($this->historicCustody($existing, $processingLog, $updates));
            $existing->save();
        }

        Log::info('SermonCreationService: enriched existing sermon', $this->sanitizeArrayForLog([
            'sermon_id' => $existing->id,
            'processing_id' => $processingLog->processing_id,
            'fields_updated' => array_keys($updates),
        ]));

        return $existing->refresh();
    }

    /**
     * Same richness, refresh mutable media + AI-derived fields. Preserves identity and manual edits.
     */
    private function replaceExisting(
        Sermon $existing,
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options,
    ): Sermon {
        $updates = [];

        $incoming = $this->incomingMediaType($processingLog);

        if ($incoming === MediaType::Audio || $incoming === MediaType::Livestream
            || (PublicSermonProtection::choseToReplace($processingLog) && filled($options->audioFilePath))) {
            $updates['audio_file_path'] = $options->audioFilePath;

            if (filled($options->audioFilePath)) {
                $updates += $existing->recordingRecoveredAttributes();
                $this->refreshFiletype($existing, $options, $updates);
            }
        }

        if (($incoming === MediaType::Video || $incoming === MediaType::Livestream) && $options->videoFilePath) {
            $updates['video_file_path'] = $options->videoFilePath;
        }

        if (filled($options->transcriptFilePath)) {
            $updates['transcript_file_path'] = $options->transcriptFilePath;
        }

        // Any cut from a whole service names its run and span; a plain upload of a sermon has neither.
        if ($processingLog->isWholeServiceRun()) {
            if (filled($options->livestreamProcessingId)) {
                $updates['livestream_processing_id'] = $options->livestreamProcessingId;
            }

            if (filled($options->segmentStartTime)) {
                $updates['segment_start_time'] = $options->segmentStartTime;
            }

            if (filled($options->segmentEndTime)) {
                $updates['segment_end_time'] = $options->segmentEndTime;
            }
        }

        if (filled($options->resolvedDuration())) {
            $updates['duration'] = $options->resolvedDuration();
        }

        // AI-derived fields: refresh when not Manual.
        $this->refreshAiField($existing, $updates, 'series', filled($options->id3Series)
            ? $options->id3Series
            : ($options->aiAnalysis['series'] ?? null));
        if ($existing->reference_provenance !== SermonReferenceProvenance::Curated
            && ! $this->boundRowKeepsItsProvidedReference($existing, $processingLog)) {
            $this->refreshAiField($existing, $updates, 'reference', filled($options->id3Reference)
                ? $options->id3Reference
                : ($options->aiAnalysis['reference'] ?? null));
            if (array_key_exists('reference', $updates)) {
                $updates['reference_provenance'] = filled($options->id3Reference)
                    ? SermonReferenceProvenance::Curated
                    : SermonReferenceProvenance::AiAnalysis;
            }
        }

        // A re-cut keeps the points it already has (Q3): no editor writes them, but they are public.
        if (isset($options->aiAnalysis['points']) && blank($existing->points)) {
            $updates['points'] = $options->aiAnalysis['points'];
        }

        // Preacher: only refresh when not Manual, and never back to the placeholder
        // default from a name the sermon already had.
        $resolved = $existing->preacher_source !== PreacherSource::Manual
            ? $this->resolvePreacherAssignment($options)
            : null;

        if ($resolved !== null
            && ($resolved['preacher_source'] !== PreacherSource::Default || $existing->preacher_source === PreacherSource::Default)) {
            $updates['preacher'] = $resolved['preacher_model']->name;
            $updates['preacher_id'] = $resolved['preacher_model']->id;
            $updates['preacher_source'] = $resolved['preacher_source'];
            $updates['preacher_confidence'] = $resolved['preacher_confidence'];
            $updates['needs_preacher_review'] = $resolved['needs_review'];
        }

        if (filled($updates)) {
            $existing->fill($updates)->forceFill($this->historicCustody($existing, $processingLog, $updates));
            $existing->save();
        }

        Log::info('SermonCreationService: replaced existing sermon media', $this->sanitizeArrayForLog([
            'sermon_id' => $existing->id,
            'processing_id' => $processingLog->processing_id,
            'fields_updated' => array_keys($updates),
        ]));

        return $existing->refresh();
    }

    private function shouldUpgradeSourceType(Sermon $existing, SermonCreationOptions $options): bool
    {
        $rank = static fn (?SermonSourceType $type): int => match ($type) {
            SermonSourceType::Livestream => 4,
            SermonSourceType::VideoUpload => 3,
            SermonSourceType::AudioService => 2,
            SermonSourceType::AudioUpload, SermonSourceType::Manual => 1,
            null => 0,
        };

        return $rank($options->sourceType) > $rank($existing->source_type);
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function fillIfBlank(Sermon $existing, array &$updates, string $field, ?string $incoming): void
    {
        if (filled($incoming) && blank($existing->{$field})) {
            $updates[$field] = $incoming;
        }
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function fillSeriesIfBlank(Sermon $existing, SermonCreationOptions $options, array &$updates): void
    {
        if (filled($existing->series)) {
            return;
        }

        $value = filled($options->id3Series)
            ? $options->id3Series
            : ($options->aiAnalysis['series'] ?? null);

        if (filled($value)) {
            $updates['series'] = $value;
        }
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function fillReferenceIfBlank(Sermon $existing, SermonCreationOptions $options, array &$updates): void
    {
        if (! $existing->referenceMayBeFilledByAnalysis()) {
            return;
        }

        $value = filled($options->id3Reference)
            ? $options->id3Reference
            : ($options->aiAnalysis['reference'] ?? null);

        if (filled($value)) {
            $updates['reference'] = $value;
            $updates['reference_provenance'] = filled($options->id3Reference)
                ? SermonReferenceProvenance::Curated
                : SermonReferenceProvenance::AiAnalysis;
        }
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function fillPointsIfBlank(Sermon $existing, SermonCreationOptions $options, array &$updates): void
    {
        if (filled($existing->points)) {
            return;
        }

        if (filled($options->aiAnalysis['points'] ?? null)) {
            $updates['points'] = $options->aiAnalysis['points'];
        }
    }

    /**
     * An archive row an identity binding names carries the reference it was given, before references
     * recorded their provenance. A re-cut bound to that row keeps it: the analysis refreshes a legacy
     * row's reference only when the run is not bound to it, and fills one the row lacks.
     */
    private function boundRowKeepsItsProvidedReference(Sermon $existing, MediaProcessingLog $processingLog): bool
    {
        $boundId = data_get($processingLog->processing_metadata?->toArray(), 'sermon_binding.main_sermon_id');

        return $boundId === $existing->id && filled($existing->reference);
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function refreshAiField(Sermon $existing, array &$updates, string $field, mixed $value): void
    {
        if (blank($value)) {
            return;
        }

        $updates[$field] = $value;
    }

    private function createFresh(
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options,
        string $sermonDate,
        SermonService $service,
    ): Sermon {
        $titleResolution = $this->resolveTitle($processingLog, $options, $sermonDate, $service);
        $title = $titleResolution['title'];

        $slug = $this->generateUniqueSlug($title);

        $preacher = $this->resolvePreacherAssignment($options);

        $sermonData = $this->buildSermonData(
            $options,
            $title,
            $titleResolution['provenance'],
            $slug,
            $sermonDate,
            $service,
            $preacher,
        );

        if ($processingLog->resultsAwaitRelease()) {
            $sermonData['publication_state'] = SermonPublicationState::Quarantined;
            $sermonData['asset_disk'] = $this->sermonDisk();
            $sermonData['historic_import_operation_id'] = $processingLog->historic_import_operation_id;
        } elseif ($this->weeklyPublicationGate->appliesToCreation($processingLog, $options)) {
            $sermonData = [...$sermonData, ...$this->weeklyPublicationGate->withholdingAttributes($processingLog)];
        }

        return Sermon::query()->create($sermonData);
    }

    /**
     * The custody a historic run's media brings with it, written with the paths that name it.
     *
     * A row the run creates is born quarantined on the run's disk ({@see self::createFresh()}). A row it
     * re-cuts got the run's staging paths but kept its public custody until promotion, so it was published
     * while naming files not on its disk, and stayed so when the run failed (37, 540, 545 on 11-20; 235 on
     * 11-29). Holding the local row is the accepted route: production changes only by release (plan B06–B08).
     *
     * @param  array<string, mixed>  $updates
     * @return array<string, mixed>
     */
    private function historicCustody(Sermon $existing, MediaProcessingLog $processingLog, array $updates): array
    {
        $writesMedia = array_intersect_key($updates, array_flip(['audio_file_path', 'video_file_path', 'transcript_file_path'])) !== [];

        if (! $writesMedia || ! $processingLog->resultsAwaitRelease()) {
            return [];
        }

        return [
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => $this->sermonDisk(),
            'historic_import_operation_id' => $processingLog->historic_import_operation_id ?? $existing->historic_import_operation_id,
        ];
    }

    /**
     * A section publication names the section's title as its filename, for the title; its file is
     * the section's extracted audio. A title with a full stop ("C. T. Studd: a hero of faith") is not
     * an extension.
     */
    private function filetype(SermonCreationOptions $options): string
    {
        $file = $options->publishingSection === null ? $options->originalFilename : $options->audioFilePath;

        return pathinfo($file, PATHINFO_EXTENSION) ?: 'mp3';
    }

    /**
     * The filetype names the audio the row stores, so it changes when that audio is replaced.
     *
     * @param  array<string, mixed>  $updates
     */
    private function refreshFiletype(Sermon $existing, SermonCreationOptions $options, array &$updates): void
    {
        $filetype = $this->filetype($options);

        if ($existing->filetype !== $filetype) {
            $updates['filetype'] = $filetype;
        }
    }

    private function sermonDisk(): string
    {
        return (string) config('media-processing.storage.sermon_disk', config('filesystems.default', 'local'));
    }

    /**
     * Resolve the title and record the source that supplied the resolved value.
     *
     * The requested strategy alone is insufficient: AiWithFallback may resolve
     * to an ID3 title, an AI title, or a filename fallback.
     *
     * @return array{title: string, provenance: SermonTitleProvenance}
     */
    private function resolveTitle(
        MediaProcessingLog $processingLog,
        SermonCreationOptions $options,
        string $sermonDate,
        SermonService $service,
    ): array {
        $curatedTitle = $options->curatedFacts()?->title;

        if (filled($curatedTitle)) {
            return [
                'title' => $curatedTitle,
                'provenance' => SermonTitleProvenance::Curated,
            ];
        }

        if (filled($options->customTitle)) {
            return [
                'title' => $options->customTitle,
                'provenance' => SermonTitleProvenance::Curated,
            ];
        }

        $title = $this->generateTitle(
            $options->titleStrategy,
            [
                'ai_analysis' => $options->aiAnalysis,
                'filename' => $options->originalFilename,
                'custom_title' => $options->customTitle,
                'id3_title' => $options->id3Title,
                'processing_log' => $processingLog,
                'date' => $sermonDate,
                'service' => $service,
            ]
        );

        return [
            'title' => $title,
            'provenance' => $this->titleProvenance($options, $title),
        ];
    }

    private function titleProvenance(
        SermonCreationOptions $options,
        string $resolvedTitle,
    ): SermonTitleProvenance {
        if ($options->titleStrategy !== TitleGenerationStrategy::AiWithFallback) {
            return SermonTitleProvenance::Generated;
        }

        if (filled($options->id3Title)) {
            return PlaceholderSermonTitle::matches($resolvedTitle)
                ? SermonTitleProvenance::Generated
                : SermonTitleProvenance::Curated;
        }

        if (filled($options->aiAnalysis['title'] ?? null)) {
            return SermonTitleProvenance::AiAnalysis;
        }

        return SermonTitleProvenance::Generated;
    }

    /**
     * Build the data array for creating a fresh sermon record.
     *
     * @param  array{
     *     preacher_name:string,
     *     preacher_model:Preacher,
     *     preacher_source:PreacherSource,
     *     preacher_confidence:float|null,
     *     needs_review:bool
     * }  $preacher
     * @return array<string, mixed>
     */
    private function buildSermonData(
        SermonCreationOptions $options,
        string $title,
        SermonTitleProvenance $titleProvenance,
        string $slug,
        string $sermonDate,
        SermonService $service,
        array $preacher
    ): array {
        $sermonData = [
            'title' => $title,
            'audio_file_path' => $options->audioFilePath,
            'filetype' => $this->filetype($options),
            'date' => $sermonDate,
            'service' => $service,
            'content_type' => $options->contentType,
            'slug' => $slug,
            'title_provenance' => $titleProvenance,
            'preacher' => $preacher['preacher_model']->name,
            'preacher_id' => $preacher['preacher_model']->id,
            'preacher_source' => $preacher['preacher_source'],
            'preacher_confidence' => $preacher['preacher_confidence'],
            'needs_preacher_review' => $preacher['needs_review'],
            'source_type' => $options->sourceType,
            'duration' => $options->resolvedDuration(),
        ];

        // Only a measured MP3 length is written: an upload that measured none leaves a row's figure alone.
        if ($options->audioDuration !== null) {
            $sermonData['audio_duration'] = $options->audioDuration;
        }

        if ($options->videoFilePath) {
            $sermonData['video_file_path'] = $options->videoFilePath;
        }

        if ($options->transcriptFilePath) {
            $sermonData['transcript_file_path'] = $options->transcriptFilePath;
        }

        if ($options->livestreamProcessingId) {
            $sermonData['livestream_processing_id'] = $options->livestreamProcessingId;
        }

        $curated = $options->curatedFacts();

        if (filled($options->reviewedSeries)) {
            $sermonData['series'] = $options->reviewedSeries;
        } elseif ($curated?->series !== null) {
            $sermonData['series'] = $curated->series;
        } elseif ($options->id3Series) {
            $sermonData['series'] = $options->id3Series;
        } elseif ($options->aiAnalysis && isset($options->aiAnalysis['series'])) {
            $sermonData['series'] = $options->aiAnalysis['series'];
        }

        if ($curated?->scriptureReference !== null) {
            $sermonData['reference'] = $curated->scriptureReference;
            $sermonData['reference_provenance'] = SermonReferenceProvenance::Curated;
        } elseif ($options->id3Reference) {
            $sermonData['reference'] = $options->id3Reference;
            $sermonData['reference_provenance'] = SermonReferenceProvenance::Curated;
        } elseif ($options->aiAnalysis && isset($options->aiAnalysis['reference'])) {
            $sermonData['reference'] = $options->aiAnalysis['reference'];
            $sermonData['reference_provenance'] = SermonReferenceProvenance::AiAnalysis;
        }

        if ($options->aiAnalysis && array_key_exists('points', $options->aiAnalysis)) {
            $sermonData['points'] = $options->aiAnalysis['points'];
        }

        return $sermonData;
    }

    /**
     * @return array{
     *     preacher_name:string,
     *     preacher_model:Preacher,
     *     preacher_source:PreacherSource,
     *     preacher_confidence:float|null,
     *     needs_review:bool
     * }
     */
    private function resolvePreacherAssignment(SermonCreationOptions $options): array
    {
        $explicitPreacher = $this->normalizePreacherInput($options->preacher);

        if (filled($explicitPreacher)) {
            $preacherModel = $this->resolveExplicitPreacher($explicitPreacher, $options->preacherId);

            return [
                'preacher_name' => $preacherModel->name,
                'preacher_model' => $preacherModel,
                'preacher_source' => $options->preacherSource ?? PreacherSource::Manual,
                'preacher_confidence' => $options->preacherConfidence,
                'needs_review' => $options->needsPreacherReview ?? false,
            ];
        }

        $id3Preacher = $this->normalizePreacherInput($options->id3Preacher);

        if ($id3Preacher !== null && NonPersonPreacherName::matches($id3Preacher)) {
            $id3Preacher = null;
        }

        $preacherName = $id3Preacher ?? 'Visiting Speaker';
        $preacherSource = filled($id3Preacher) ? PreacherSource::Id3 : PreacherSource::Default;

        return [
            'preacher_name' => $preacherName,
            'preacher_model' => $this->preacherResolutionService->resolve($preacherName),
            'preacher_source' => $preacherSource,
            'preacher_confidence' => null,
            'needs_review' => $preacherSource === PreacherSource::Default,
        ];
    }

    private function resolveExplicitPreacher(string $preacherName, ?int $preacherId): Preacher
    {
        if (filled($preacherId)) {
            $preacher = Preacher::query()->find($preacherId);

            if ($preacher instanceof Preacher) {
                return $preacher;
            }
        }

        return $this->preacherResolutionService->resolve($preacherName);
    }

    private function normalizePreacherInput(?string $name): ?string
    {
        if (blank($name)) {
            return null;
        }

        $normalized = $this->preacherResolutionService->normalizeWhitespace($name);

        return filled($normalized) ? $normalized : null;
    }

    /**
     * Extract sermon date using cascading strategy.
     *
     * Precedence:
     * 1. Extracted date from processing log (metadata/FFprobe).
     * 2. Filename parsing patterns.
     *
     * @param  MediaProcessingLog  $processingLog  The log record for the run
     * @param  string  $filename  The original filename
     * @return string ISO date string (YYYY-MM-DD)
     */
    public function extractDate(
        MediaProcessingLog $processingLog,
        string $filename
    ): string {
        if (filled($processingLog->extracted_date)) {
            $extractedDate = $processingLog->extracted_date->toDateString();
            $processingMetadata = $processingLog->processing_metadata?->toArray() ?? [];

            Log::info('SermonCreationService: Using date extracted from file metadata', $this->sanitizeArrayForLog([
                'processing_id' => $processingLog->processing_id,
                'extracted_date' => $extractedDate,
                'extraction_method' => (string) ($processingMetadata['date_extraction_method'] ?? 'unknown'),
            ]));

            return $extractedDate;
        }

        $filenameDate = $this->filenameParser->extractDateFromFilename($filename)->toDateString();

        Log::info('SermonCreationService: Using date extracted from filename', $this->sanitizeArrayForLog([
            'processing_id' => $processingLog->processing_id,
            'filename' => $filename,
            'extracted_date' => $filenameDate,
        ]));

        return $filenameDate;
    }

    /**
     * Extract service type using cascading strategy.
     *
     * Precedence:
     * 1. Extracted service from processing log (operator override or detection).
     * 2. Filename keyword/pattern matching.
     *
     * @param  MediaProcessingLog  $processingLog  The log record for the run
     * @param  string  $filename  The original filename
     * @return SermonService The identified service type
     */
    public function extractServiceType(
        MediaProcessingLog $processingLog,
        string $filename
    ): SermonService {
        if ($processingLog->extracted_service instanceof SermonService) {
            $processingMetadata = $processingLog->processing_metadata?->toArray() ?? [];

            Log::info('SermonCreationService: Using service extracted from file metadata', $this->sanitizeArrayForLog([
                'processing_id' => $processingLog->processing_id,
                'extracted_service' => $processingLog->extracted_service->value,
                'extraction_method' => (string) ($processingMetadata['service_extraction_method'] ?? 'unknown'),
            ]));

            return $processingLog->extracted_service;
        }

        $service = $this->filenameParser->determineServiceFromFilename($filename);

        Log::info('SermonCreationService: Using service detected from filename', $this->sanitizeArrayForLog([
            'processing_id' => $processingLog->processing_id,
            'filename' => $filename,
            'service' => $service->value,
        ]));

        return $service;
    }

    /**
     * Generate sermon title using specified strategy.
     *
     * Strategy-specific priorities:
     * - **AiWithFallback**: ID3 title > AI-generated title > Filename processing.
     * - **FilenameOnly**: Filename cleaning -> Defaults (Service + Date).
     * - **Custom**: Explicitly provided title -> FilenameOnly fallback.
     *
     * @param  TitleGenerationStrategy  $strategy  The strategy to use
     * @param  TitleGenerationContext  $context  Data context for title generation
     * @return string The generated and truncated title (max 100 chars)
     */
    public function generateTitle(
        TitleGenerationStrategy $strategy,
        array $context
    ): string {
        return match ($strategy) {
            TitleGenerationStrategy::AiWithFallback => $this->generateTitleAiWithFallback($context),
            TitleGenerationStrategy::FilenameOnly => $this->generateTitleFromFilename($context),
            TitleGenerationStrategy::Custom => $context['custom_title'] ?? $this->generateTitleFromFilename($context),
        };
    }

    /**
     * Generate title using ID3 tags first, then AI analysis, then filename.
     *
     * @param  array{
     *     ai_analysis?: array{title: string, series: string|null, reference: string|null, points: list<string>, summary: string|null, transcript: string}|null,
     *     filename: string,
     *     id3_title?: string|null
     * }  $context
     */
    private function generateTitleAiWithFallback(array $context): string
    {
        // Priority 1: ID3 tag title (if present)
        $id3Title = $context['id3_title'] ?? null;
        if (filled($id3Title)) {
            return Str::limit($id3Title, 100, '');
        }

        // Priority 2: AI-generated title (if available)
        $aiAnalysis = $context['ai_analysis'] ?? null;
        if (filled($aiAnalysis['title'] ?? null)) {
            return $aiAnalysis['title'];
        }

        // Priority 3: Fall back to filename processing
        return $this->generateTitleFromFilename($context);
    }

    /**
     * Generate title from filename only.
     *
     * @param  array{
     *     filename: string,
     *     processing_log?: MediaProcessingLog|null,
     *     date?: string,
     *     service?: SermonService
     * }  $context
     */
    private function generateTitleFromFilename(array $context): string
    {
        $filename = $context['filename'];

        if (blank($filename)) {
            return 'Sermon - '.now()->format('F j, Y');
        }

        $baseFilename = pathinfo($filename, PATHINFO_FILENAME);

        $title = $this->cleanFilenameForTitle($baseFilename);

        // If title is empty or too short, use a default
        if (blank($title) || strlen($title) < 3 || $this->looksLikeFilenameFragment($title)) {
            $title = $this->generateFallbackTitle($context);
        }

        // Capitalize words properly
        $title = SermonTitleCase::fromFilename($title);

        // Ensure it's not too long
        return Str::limit($title, 100, '');
    }

    /**
     * Generate a fallback title from context when filename parsing fails.
     *
     * @param  array{
     *     filename: string,
     *     processing_log?: MediaProcessingLog|null,
     *     date?: string,
     *     service?: SermonService
     * }  $context
     */
    private function generateFallbackTitle(array $context): string
    {
        $filename = $context['filename'];
        $processingLog = $context['processing_log'] ?? null;

        // Try to build from context
        $date = $context['date'] ?? $this->filenameParser->extractDateFromFilename($filename)->toDateString();

        // Extract service type - only if processing log is available
        if ($processingLog) {
            $service = $context['service'] ?? $this->extractServiceType($processingLog, $filename);
        } else {
            // Fallback: simple filename parsing when no processing log
            $service = $context['service'] ?? $this->filenameParser->determineServiceFromFilename($filename);
        }

        $serviceLabel = $service->label();
        $dateLabel = Carbon::parse($date)->format('F j, Y');

        return "{$serviceLabel} Sermon - {$dateLabel}";
    }

    /**
     * Clean a filename for use as a sermon title.
     *
     * Removes date patterns, common sermon keywords, and replaces separators with spaces.
     */
    private function cleanFilenameForTitle(string $filename): string
    {
        // Remove common date patterns (YYYY-MM-DD, DD-MM-YYYY)
        $title = preg_replace('/\d{4}[-_]\d{1,2}[-_]\d{1,2}/', '', $filename);
        $title = preg_replace('/\d{1,2}[-_]\d{1,2}[-_]\d{4}/', '', $title ?? '');

        // Remove common sermon-related words and clean up
        $title = preg_replace('/\b(sermon|message|service|am|pm)\b/i', '', $title ?? '');
        $title = preg_replace('/[-_]+/', ' ', $title ?? '');

        return trim($title ?? '');
    }

    /**
     * Determine if a string looks like an unparsed filename fragment.
     *
     * Returns true for strings that are entirely numbers, spaces, or separators,
     * preventing them from being used as actual sermon titles.
     */
    private function looksLikeFilenameFragment(string $title): bool
    {
        $normalized = trim($title);

        if (blank($normalized)) {
            return true;
        }

        // Match patterns like "10 24" or "10 24 2024" (mostly numeric fragments)
        if (preg_match('/^\d{1,2}(?:\s+\d{2})+(?:\s+\d+)?$/', $normalized) === 1) {
            return true;
        }

        // Match strings composed only of digits, whitespace, and separators (-, _, :)
        return preg_match('/^[\d\s:_-]+$/', $normalized) === 1;
    }
}
