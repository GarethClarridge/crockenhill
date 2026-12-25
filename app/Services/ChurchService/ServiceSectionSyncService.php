<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Exceptions\UnplacedContentHoldException;
use App\Exceptions\UnplacedOutputEdgeAnswerException;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Services\Song\SongVideoService;
use App\Support\ServiceSectionConfidence;
use App\Traits\SanitizesLogData;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Synchronizes classified section data with the persistent database state.
 *
 * This service handles the idempotent upsert of service sections for a processing log,
 * ensuring that material changes to a section's "signature" (type, timing, item link)
 * trigger appropriate asset cleanup and publication notifications while preserving
 * existing manual metadata edits where possible.
 *
 * Owns the canonical ClassifiedSection payload shape: every producer
 * The LLM structure mapper must emit this exact array.
 *
 * @phpstan-type ClassifiedSection array{
 *     church_service_item_id: int|null,
 *     section_type: string,
 *     section_order: int,
 *     title: ?string,
 *     summary?: ?string,
 *     start_time: float,
 *     end_time: float,
 *     duration: float,
 *     confidence: float,
 *     status: string,
 *     needs_manual_review: bool,
 *     source_segment_ids: array<int, int>,
 *     metadata: array<string, mixed>
 * }
 * @phpstan-type HeldContent array{
 *     id: int,
 *     section_type: string,
 *     start_time: float,
 *     end_time: float,
 *     held: bool,
 *     holds: list<array<string, mixed>>
 * }
 */
class ServiceSectionSyncService
{
    use SanitizesLogData;

    /** Added to a row's id to park it clear of every real position while positions are rewritten. */
    private const PARKED_ORDER_OFFSET = 1_000_000_000;

    public function __construct(
        private readonly SectionPublicationHandlerFactory $handlerFactory,
        private readonly SongVideoService $songVideos,
    ) {}

    /**
     * Clean up extracted assets and notify the publication handler before deleting a section.
     * Always use this instead of calling $section->delete() directly.
     */
    public function removeSection(ServiceSection $section): void
    {
        $this->bankLegacyReview($section->processingLog);
        $this->cleanupExtractedAssets($section);
        $this->notifyHandlerOfRemoval($section);
        $this->detachSongVideos($section);
        $section->delete();
    }

    /**
     * Banking only spares the operator a repeated question, so a failure to bank must not stop
     * sections being synced or removed: the review is then asked again, as it was before banking
     * existed. A database failure is the exception. A deadlock has already rolled the surrounding
     * transaction back, and carrying on would commit the rest of the sync outside it.
     */
    private function bankLegacyReview(MediaProcessingLog $processingLog): void
    {
        try {
            app(SermonExtractionPlanResolver::class)->bankLegacyReview($processingLog);
        } catch (QueryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Perform an idempotent sync of all classified sections for a processing log.
     *
     * @param  array<int, ClassifiedSection>  $classifiedSections
     */
    public function sync(MediaProcessingLog $processingLog, array $classifiedSections): void
    {
        $defaultPublicationStatus = ServiceSectionPublicationStatus::NotApplicable->value;

        DB::transaction(function () use ($processingLog, $classifiedSections, $defaultPublicationStatus): void {
            $existingByOrder = ServiceSection::query()
                ->where('media_processing_log_id', $processingLog->id)
                ->with('songVideos')
                ->lockForUpdate()
                ->get()
                ->keyBy('section_order');

            $this->bankLegacyReview($processingLog);

            /*
             * Read before any row is rewritten: a held row can be refilled with other
             * content earlier in this loop than the section its hold belongs on.
             * Released records are read too, so their history moves with the content.
             */
            $heldContent = array_values($existingByOrder
                ->filter(fn (ServiceSection $section): bool => $this->contentHoldsOf($section) !== [])
                ->map(fn (ServiceSection $section): array => [
                    'id' => $section->id,
                    'section_type' => $section->section_type->value,
                    'start_time' => (float) $section->start_time,
                    'end_time' => (float) $section->end_time,
                    'held' => HoldSectionForContentReview::isHeld($this->reviewFlagsOf($section->metadata?->toArray() ?? [])),
                    'holds' => $this->contentHoldsOf($section),
                ])
                ->all());

            // Read before any row is rewritten, for the same reason: an answer follows its talk.
            $talkAnswers = array_values($existingByOrder
                ->filter(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::ShortTalk
                    && is_array($section->metadata?->raw[TalkReadingPairing::METADATA_KEY] ?? null))
                ->map(static fn (ServiceSection $section): array => [
                    'start_time' => (float) $section->start_time,
                    'end_time' => (float) $section->end_time,
                    'answer' => $section->metadata?->raw[TalkReadingPairing::METADATA_KEY] ?? [],
                ])
                ->all());

            // Read before any row is rewritten, for the same reason: an operator's edge follows its content.
            $edgeAnswers = $this->outputEdgeAnswersTo($existingByOrder->all(), $classifiedSections);

            $this->refuseUnplacedContentHolds(
                array_values(array_filter($heldContent, static fn (array $held): bool => $held['held'])),
                $classifiedSections,
            );
            $this->keepUnplacedHoldHistory($processingLog, $heldContent, $classifiedSections);

            $movedSections = [];
            $pairs = $this->pairWithExisting($existingByOrder->values()->all(), $classifiedSections, $movedSections);
            // The released classification can include a reading that parking or rewriting rows would change.
            $releases = [];
            foreach ($movedSections as $index => $_) {
                $row = $pairs[$index];
                if ($row->section_type !== ServiceSectionType::Song
                    && $row->publication_status === ServiceSectionPublicationStatus::Published
                    && $row->published_sermon_id !== null) {
                    $releases[$index] = $this->releasedSection($row);
                }
            }

            $claimedIds = array_map(static fn (ServiceSection $section): int => $section->id, $pairs);
            $this->parkMovingRows($existingByOrder->all(), $pairs, $classifiedSections);

            foreach ($classifiedSections as $index => $sectionData) {
                $payload = [
                    'media_processing_log_id' => $processingLog->id,
                    'church_service_item_id' => $sectionData['church_service_item_id'],
                    'section_type' => $sectionData['section_type'],
                    'section_order' => $sectionData['section_order'],
                    'title' => $sectionData['title'],
                    'summary' => $sectionData['summary'] ?? null,
                    'start_time' => $sectionData['start_time'],
                    'end_time' => $sectionData['end_time'],
                    'duration' => $sectionData['duration'],
                    'confidence' => $this->resolveConfidence($sectionData),
                    'status' => $sectionData['status'],
                    'needs_manual_review' => $sectionData['needs_manual_review'],
                    'source_segment_ids' => $sectionData['source_segment_ids'],
                    'metadata' => $sectionData['metadata'],
                ];

                $existing = $pairs[$index] ?? null;

                $validationPayload = array_merge($payload, [
                    'publication_status' => $existing instanceof ServiceSection
                        ? $existing->publication_status->value
                        : $defaultPublicationStatus,
                ]);

                Validator::make($validationPayload, ServiceSection::validationRules())->validate();

                if ($existing instanceof ServiceSection) {
                    $signatureChanged = $this->hasMaterialSignatureChange($existing, $payload);

                    if ($signatureChanged && isset($movedSections[$index]) && $existing->section_type === ServiceSectionType::Song) {
                        $payload = array_merge($payload, $this->movedSongPayload($existing, $payload));
                    } elseif ($signatureChanged && isset($releases[$index])) {
                        $payload['metadata'] = $this->mergeExistingMetadata($existing, $payload['metadata']);
                        $payload['metadata']['moved_from'] = $releases[$index];
                    } elseif ($signatureChanged) {
                        $this->cleanupExtractedAssets($existing);
                        $this->notifyHandlerOfRemoval($existing);
                        $this->detachSongVideos($existing);

                        $payload = array_merge(
                            $payload,
                            $this->supersededReplacementPayload($existing, $payload, isset($movedSections[$index]))
                        );
                    } else {
                        $payload['metadata'] = $this->mergeExistingMetadata($existing, $payload['metadata']);

                        if ($existing->section_type !== ServiceSectionType::Song) {
                            $hasSongVideo = $existing->songVideos->isNotEmpty();

                            if ($hasSongVideo || str_starts_with($existing->extracted_video_path ?? '', 'sermons/songs/')) {
                                $payload['extracted_video_path'] = null;
                                $this->detachSongVideos($existing);
                            }
                        }
                    }

                    if ($signatureChanged || ! $this->songMatchWasReviewed($existing)) {
                        $payload = $this->withoutSongBinding($payload);
                    }

                    $existing->fill($this->withOutputEdgeAnswers($this->withTalkAnswer($this->withContentHolds($payload, $heldContent), $talkAnswers), $edgeAnswers[$index] ?? null));
                    $existing->save();

                    continue;
                }

                ServiceSection::query()->create(array_merge(
                    $this->withOutputEdgeAnswers($this->withTalkAnswer($this->withContentHolds($payload, $heldContent), $talkAnswers), $edgeAnswers[$index] ?? null),
                    [
                        'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
                        'song_match_type' => null,
                        'published_sermon_id' => null,
                        'published_at' => null,
                        'extracted_video_path' => null,
                        'extracted_audio_path' => null,
                        'extracted_at' => null,
                        'unpublished_expires_at' => null,
                    ]
                ));
            }

            $staleSections = $existingByOrder
                ->reject(static fn (ServiceSection $section): bool => in_array($section->id, $claimedIds, true));

            foreach ($staleSections as $staleSection) {
                $this->cleanupExtractedAssets($staleSection);
                $this->notifyHandlerOfRemoval($staleSection);
                $this->detachSongVideos($staleSection);
                $staleSection->delete();
            }
        });

        app(SermonExtractionPlanResolver::class)->persistComposition($processingLog);
    }

    /**
     * Which stored row each incoming section updates.
     *
     * A stored row the incoming section is materially identical to is claimed first, wherever
     * either sits in the order; only then does an unclaimed row at the same position take a
     * section. Pairing by position alone compared every section after an inserted or removed
     * one with its neighbour's row and deleted that row's extracted media.
     *
     * Between the two, a song, talk or sermon that moved keeps its row (D25 A0): see {@see self::pairMovedSections()}.
     *
     * @param  array<int, ServiceSection>  $existing
     * @param  array<int, ClassifiedSection>  $classifiedSections
     * @param  array<int, true>  $movedSections  Filled with the incoming indexes paired by overlap.
     * @return array<int, ServiceSection>
     */
    private function pairWithExisting(array $existing, array $classifiedSections, array &$movedSections = []): array
    {
        $pairs = [];
        $claimed = [];

        foreach ($classifiedSections as $index => $sectionData) {
            $identity = self::materialIdentity($this->buildSignatureFromPayload($sectionData));

            foreach ($existing as $candidate) {
                if (! isset($claimed[$candidate->id])
                    && self::materialIdentity($this->buildSignatureFromExisting($candidate)) === $identity) {
                    $pairs[$index] = $candidate;
                    $claimed[$candidate->id] = true;

                    break;
                }
            }
        }

        foreach ($this->pairMovedSections($existing, $classifiedSections, $pairs, $claimed) as $index) {
            $movedSections[$index] = true;
        }

        foreach ($classifiedSections as $index => $sectionData) {
            if (isset($pairs[$index])) {
                continue;
            }

            foreach ($existing as $candidate) {
                if (! isset($claimed[$candidate->id]) && $candidate->section_order === $sectionData['section_order']) {
                    $pairs[$index] = $candidate;
                    $claimed[$candidate->id] = true;

                    break;
                }
            }
        }

        return $pairs;
    }

    /**
     * Pairs moved talks and sermons by type and overlap. Songs also require a bound clip (D25 A0).
     *
     * For songs, identity is the order-of-service item (or, where the draw cited none, the song's own title)
     * plus overlapping spans, and only where the pairing is
     * unique both ways: one incoming song overlaps exactly one unclaimed stored song of the same
     * item, and that stored song overlaps no other unpaired incoming song of the item. Anything
     * else (a different item, two candidates, a split) is a different performance and takes the
     * ordinary route, which releases the old clip. Pairing runs before position pairing, or an
     * inserted section would hand the song's row to its neighbour.
     *
     * @param  array<int, ServiceSection>  $existing
     * @param  array<int, ClassifiedSection>  $classifiedSections
     * @param  array<int, ServiceSection>  $pairs
     * @param  array<int, true>  $claimed
     * @return list<int> incoming indexes paired here
     */
    private function pairMovedSections(array $existing, array $classifiedSections, array &$pairs, array &$claimed): array
    {
        $spoken = [ServiceSectionType::ShortTalk->value, ServiceSectionType::Sermon->value];
        $rows = array_filter($existing, static fn (ServiceSection $row): bool => ! isset($claimed[$row->id])
            && (in_array($row->section_type->value, $spoken, true)
                || ($row->section_type === ServiceSectionType::Song
                    && $row->church_service_item_id !== null && $row->songVideos->isNotEmpty())));
        $incoming = array_filter($classifiedSections, static fn (array $data, int $index): bool => ! isset($pairs[$index])
            && (in_array($data['section_type'], $spoken, true)
                || ($data['section_type'] === ServiceSectionType::Song->value
                    && ($data['church_service_item_id'] !== null || self::titleKey($data['title'] ?? null) !== ''))), ARRAY_FILTER_USE_BOTH);

        // A draw that cited no item (projection binds it only after sync) is the same song as a stored row
        // only where it names that row's own title; a different or missing title is a substitution.
        $sameSong = static fn (ServiceSection $row, array $data): bool => $data['church_service_item_id'] !== null
            ? $row->church_service_item_id === $data['church_service_item_id']
            : self::titleKey($row->title) !== '' && self::titleKey($row->title) === self::titleKey($data['title'] ?? null);

        $overlaps = static fn (ServiceSection $row, array $data): bool => $row->section_type->value === $data['section_type']
            && ($row->section_type !== ServiceSectionType::Song || $sameSong($row, $data))
            && (float) $row->start_time < $data['end_time']
            && $data['start_time'] < (float) $row->end_time;

        $paired = [];

        foreach ($incoming as $index => $data) {
            $candidates = array_values(array_filter($rows, static fn (ServiceSection $row): bool => $overlaps($row, $data)));

            if (count($candidates) !== 1) {
                continue;
            }

            $row = $candidates[0];
            $rivals = array_filter($incoming, static fn (array $other): bool => $overlaps($row, $other));

            if (count($rivals) !== 1) {
                continue;
            }

            $pairs[$index] = $row;
            $claimed[$row->id] = true;
            $paired[] = $index;
        }

        return $paired;
    }

    /** A title reduced to its letters and digits, so respellings of case and punctuation compare equal. */
    private static function titleKey(?string $title): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $title)) ?? '';
    }

    /**
     * Keep the release as the baseline even if another draw arrives before the replacement publishes.
     *
     * @return array<string, mixed>
     */
    private function releasedSection(ServiceSection $section): array
    {
        $old = $section->metadata?->toArray() ?? [];
        if (is_array($old['moved_from'] ?? null)) {
            return $old['moved_from'];
        }

        return [
            'at' => CarbonImmutable::now()->toIso8601String(),
            'start_time' => (float) $section->start_time,
            'end_time' => (float) $section->end_time,
            'published_sermon_id' => $section->published_sermon_id,
            'classification' => $section->classificationSignaturePayload(),
            'publication' => $old['publication'] ?? null,
            'extraction' => $old['publication_candidate_extraction'] ?? null,
            'audio_path' => $section->extracted_audio_path,
            'video_path' => $section->extracted_video_path,
        ];
    }

    /**
     * What a moved song's row carries into its new bounds: the published clip stays bound and
     * public until the corrected cut replaces it under the same video, so nothing is quarantined
     * and the publication state and the published file paths are kept (a published row must name
     * its media). The span is part of the media signature, so the kept extract reads as stale and
     * the next cut replaces it; `moved_from` records where the clip was cut from.
     *
     * @param  array{section_type: string, start_time: float, end_time: float, church_service_item_id: int|null, title: ?string, confidence: float|null, metadata: array<string, mixed>}  $incomingPayload
     * @return array<string, mixed>
     */
    private function movedSongPayload(ServiceSection $existing, array $incomingPayload): array
    {
        $previous = $this->buildSignatureFromExisting($existing);

        return [
            // A draw that cited no item says nothing about the row's own: it keeps the item it was bound to.
            ...($incomingPayload['church_service_item_id'] === null ? ['church_service_item_id' => $existing->church_service_item_id] : []),
            'metadata' => array_merge($incomingPayload['metadata'], [
                'moved_from' => [
                    'at' => CarbonImmutable::now()->toIso8601String(),
                    'start_time' => $previous['start_time'],
                    'end_time' => $previous['end_time'],
                    'published_sermon_id' => $existing->published_sermon_id,
                ],
            ]),
        ];
    }

    /**
     * Moves every row that changes position, or is about to be removed, to a temporary position
     * past any real one, so no row is written onto a position another still holds (unique per
     * run, unsigned).
     *
     * @param  array<int, ServiceSection>  $existing
     * @param  array<int, ServiceSection>  $pairs
     * @param  array<int, ClassifiedSection>  $classifiedSections
     */
    private function parkMovingRows(array $existing, array $pairs, array $classifiedSections): void
    {
        $staying = [];

        foreach ($pairs as $index => $section) {
            if ($section->section_order === $classifiedSections[$index]['section_order']) {
                $staying[$section->id] = true;
            }
        }

        foreach ($existing as $section) {
            if (! isset($staying[$section->id])) {
                $parked = self::PARKED_ORDER_OFFSET + $section->id;
                ServiceSection::query()->whereKey($section->id)->toBase()->update(['section_order' => $parked]);
                $section->section_order = $parked;
                $section->syncOriginalAttribute('section_order');
            }
        }
    }

    /**
     * @param  array{
     *     church_service_item_id: int|null,
     *     section_type: string,
     *     title: ?string,
     *     start_time: float,
     *     end_time: float,
     *     confidence: float|null,
     *     metadata: array<string, mixed>
     * }  $incomingPayload
     */
    private function hasMaterialSignatureChange(ServiceSection $existing, array $incomingPayload): bool
    {
        return self::materialIdentity($this->buildSignatureFromExisting($existing))
            !== self::materialIdentity($this->buildSignatureFromPayload($incomingPayload));
    }

    /**
     * The part of a signature that decides whether extracted media still belongs to the section: its type
     * and its span, to the millisecond (re-detection's arithmetic returns 2010.5800000000002 for a stored
     * 2010.5799999999999).
     *
     * Not its item or title (operator 10-29 night, plan §4.1a step 3a). A detected section names only the
     * order-of-service item its draws cited, and the projection that follows settles the binding: in the
     * 10-29 corpus replay it rebound the same item or recreated the run's own, yet comparing them dropped
     * unchanged sections' banked OCR text, publication and clips (933, 967, 939). A title respelling once
     * deleted a published clip (canary 9, run 1221). Matching re-derives the song (`withoutSongBinding()`),
     * and the new title is still written.
     *
     * Shared with composition reviews so replacement rows name the same content as section sync.
     *
     * @param  array{section_type: string, start_time: float, end_time: float}  $signature
     * @return array{section_type: string, start_time: float, end_time: float}
     */
    public static function materialIdentity(array $signature): array
    {
        return [
            'section_type' => $signature['section_type'],
            'start_time' => round($signature['start_time'], 3),
            'end_time' => round($signature['end_time'], 3),
        ];
    }

    /**
     * @param  array{
     *     church_service_item_id: int|null,
     *     section_type: string,
     *     title: ?string,
     *     start_time: float,
     *     end_time: float,
     *     confidence: float|null,
     *     metadata: array<string, mixed>
     * }  $incomingPayload
     * @return array<string, mixed>
     */
    private function supersededReplacementPayload(ServiceSection $existing, array $incomingPayload, bool $pairedByOverlap): array
    {
        $now = CarbonImmutable::now();
        $previousSignature = $this->buildSignatureFromExisting($existing);
        $nextSignature = $this->buildSignatureFromPayload($incomingPayload);
        // Only the unique overlap pairing follows a talk. Position alone can pair it with
        // a different talk, a reading, or one side of a split.
        $previousTalk = $pairedByOverlap && $existing->section_type === ServiceSectionType::ShortTalk
            ? ($existing->published_sermon_id ?? $existing->metadata?->raw['superseded']['previous_published_sermon_id'] ?? null)
            : null;
        $supersedeMetadata = [
            'at' => $now->toIso8601String(),
            'previous_signature' => $previousSignature,
            'next_signature' => $nextSignature,
            'previous_published_sermon_id' => $existing->section_type === ServiceSectionType::ShortTalk
                ? $previousTalk
                : $existing->published_sermon_id,
        ];

        $isPublishableType = $this->isPublishableType($incomingPayload['section_type']);

        if ($existing->published_sermon_id !== null) {
            Log::warning('Published service section superseded by classification refresh', $this->sanitizeArrayForLog([
                'service_section_id' => $existing->id,
                'processing_log_id' => $existing->media_processing_log_id,
                'published_sermon_id' => $existing->published_sermon_id,
            ]));
        }

        return [
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'published_sermon_id' => null,
            'published_at' => null,
            'extracted_video_path' => null,
            'extracted_audio_path' => null,
            'extracted_at' => null,
            'unpublished_expires_at' => null,
            'metadata' => array_merge(
                $incomingPayload['metadata'],
                [
                    'superseded' => $supersedeMetadata,
                    'publishable_type_after_supersede' => $isPublishableType,
                ]
            ),
        ];
    }

    /** Detach obsolete bindings without deleting the single-copy published or quarantined media. */
    private function detachSongVideos(ServiceSection $section): void
    {
        $this->songVideos->releaseFromSection($section->id);
    }

    private function notifyHandlerOfRemoval(ServiceSection $section): void
    {
        $handler = $this->handlerFactory->forSection($section);

        if ($handler !== null) {
            $handler->onSectionRemoved($section);

            return;
        }

        if ($section->published_sermon_id === null) {
            return;
        }

        Log::warning('Published service section removed but no handler registered', $this->sanitizeArrayForLog([
            'service_section_id' => $section->id,
            'processing_log_id' => $section->media_processing_log_id,
            'published_sermon_id' => $section->published_sermon_id,
            'signature' => $this->buildSignatureFromExisting($section),
        ]));
    }

    /**
     * @return array{
     *     church_service_item_id: int|null,
     *     section_type: string,
     *     title: ?string,
     *     start_time: float,
     *     end_time: float
     * }
     */
    private function buildSignatureFromExisting(ServiceSection $section): array
    {
        return [
            'church_service_item_id' => $section->church_service_item_id,
            'section_type' => $section->section_type->value,
            'title' => $section->title,
            'start_time' => (float) $section->start_time,
            'end_time' => (float) $section->end_time,
        ];
    }

    /**
     * @param  array{
     *     church_service_item_id: int|null,
     *     section_type: string,
     *     title: ?string,
     *     start_time: float,
     *     end_time: float,
     *     confidence: float|null,
     *     metadata: array<string, mixed>
     * }  $payload
     * @return array{
     *     church_service_item_id: int|null,
     *     section_type: string,
     *     title: ?string,
     *     start_time: float,
     *     end_time: float
     * }
     */
    private function buildSignatureFromPayload(array $payload): array
    {
        return [
            'church_service_item_id' => $payload['church_service_item_id'],
            'section_type' => $payload['section_type'],
            'title' => $payload['title'],
            'start_time' => (float) $payload['start_time'],
            'end_time' => (float) $payload['end_time'],
        ];
    }

    /**
     * @param  array{
     *     confidence?: float|null,
     *     metadata: array<string, mixed>
     * }  $sectionData
     */
    private function resolveConfidence(array $sectionData): float
    {
        $confidence = $sectionData['confidence'] ?? null;

        return ServiceSectionConfidence::resolve(
            is_numeric($confidence) ? (float) $confidence : null,
            $sectionData['metadata']
        );
    }

    private function isPublishableType(string $sectionType): bool
    {
        /** @var array<string, class-string> $handlers */
        $handlers = config('media-processing.section_publishing.handlers', []);

        return isset($handlers[$sectionType]);
    }

    /**
     * @param  array<string, mixed>  $incomingMetadata
     * @return array<string, mixed>
     */
    private function mergeExistingMetadata(ServiceSection $existing, array $incomingMetadata): array
    {
        $existingMetadata = $existing->metadata?->toArray() ?? [];
        $merged = array_merge($existingMetadata, $incomingMetadata);

        // A re-detection refreshes the proposal but must not discard the type an
        // operator confirmed while the section is still a short talk.
        $reviewedType = $existingMetadata['talk_type']['reviewed'] ?? null;

        if (is_array($merged['talk_type'] ?? null) && is_array($reviewedType)) {
            $merged['talk_type']['reviewed'] = $reviewedType;
        }

        return $merged;
    }

    /**
     * Hand a re-detected section's song back to matching.
     *
     * A binding is a conclusion drawn by the matching code of its day, and matching
     * skips a section it finds confirmed. A re-detection used to keep the confirmed
     * type while a changed section lost the match record behind it, so 136 historic
     * songs stayed confirmed on no evidence at all, and no later identity rule (two
     * independent sources, the lyric identity check, catalogue title resolution) could
     * reach an unchanged one. A song whose binding a person reviewed keeps it while
     * its content is unchanged.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutSongBinding(array $payload): array
    {
        /** @var array<string, mixed> $metadata */
        $metadata = $payload['metadata'];
        unset($metadata['transcript_song_match'], $metadata['identity_sources'], $metadata['lyric_identity_check']);

        $payload['metadata'] = $metadata;
        $payload['song_match_type'] = null;

        return $payload;
    }

    private function songMatchWasReviewed(ServiceSection $section): bool
    {
        $reviewedAt = $section->metadata?->toArray()['manual_review']['song_match_reviewed_at'] ?? null;

        return is_string($reviewedAt) && $reviewedAt !== '';
    }

    /**
     * Refuse, before anything is written, a re-detection that leaves an operator's
     * content hold with no section to carry it.
     *
     * Rows are kept by order, and a hold used to be overwritten with the rest of the
     * detection's review state, so a re-run could release content an operator had
     * proven wrong. Whether the defect went with the content only an operator can say.
     *
     * @param  list<HeldContent>  $heldContent
     * @param  array<int, ClassifiedSection>  $classifiedSections
     *
     * @throws UnplacedContentHoldException
     */
    private function refuseUnplacedContentHolds(array $heldContent, array $classifiedSections): void
    {
        $unplaced = array_values(array_filter(
            $heldContent,
            fn (array $held): bool => ! collect($classifiedSections)
                ->contains(fn (array $sectionData): bool => $this->coversHeldContent($held, $sectionData)),
        ));

        if ($unplaced !== []) {
            throw UnplacedContentHoldException::forSections($unplaced);
        }
    }

    /**
     * Keep, on the run, the hold history of released content no incoming section covers.
     *
     * A released hold refuses nothing, so the re-detection may drop its content; the
     * record of what was found there and how it was settled is evidence all the same,
     * and would otherwise go with the deleted row.
     *
     * @param  list<HeldContent>  $heldContent
     * @param  array<int, ClassifiedSection>  $classifiedSections
     */
    private function keepUnplacedHoldHistory(MediaProcessingLog $processingLog, array $heldContent, array $classifiedSections): void
    {
        $unplaced = array_values(array_filter(
            $heldContent,
            fn (array $held): bool => ! $held['held'] && ! collect($classifiedSections)
                ->contains(fn (array $sectionData): bool => $this->coversHeldContent($held, $sectionData)),
        ));

        if ($unplaced === []) {
            return;
        }

        $recordedAt = CarbonImmutable::now()->toIso8601String();

        $processingLog->writeProcessingMetadata(static function (array $metadata) use ($unplaced, $recordedAt): array {
            $history = is_array($metadata['unplaced_content_hold_records'] ?? null) ? $metadata['unplaced_content_hold_records'] : [];

            foreach ($unplaced as $held) {
                $history[] = [
                    'section_id' => $held['id'],
                    'section_type' => $held['section_type'],
                    'start_time' => $held['start_time'],
                    'end_time' => $held['end_time'],
                    'holds' => $held['holds'],
                    'recorded_at' => $recordedAt,
                ];
            }

            $metadata['unplaced_content_hold_records'] = $history;

            return $metadata;
        });
    }

    /**
     * Carry each content hold record — live or released — to the incoming sections
     * of its type that overlap the span it was on.
     *
     * A hold follows its content, not its row: after a re-detection shifts the
     * orders, the held row can hold different content and the held content can
     * arrive at another order. So a row keeps no record for content it no longer
     * covers (run 1287's reading kept the song's "wrong song" record on 2026-09-23).
     * Records from a row an operator had released are stamped released, so they
     * cannot come back live beside a hold that is.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<HeldContent>  $heldContent
     * @return array<string, mixed>
     */
    private function withContentHolds(array $payload, array $heldContent): array
    {
        $covering = collect($heldContent)->filter(fn (array $held): bool => $this->coversHeldContent($held, $payload));

        /** @var array<string, mixed> $metadata */
        $metadata = $payload['metadata'];
        unset($metadata[HoldSectionForContentReview::METADATA_KEY]);

        $holds = HoldSectionForContentReview::mergeRecords([], array_values($covering
            ->flatMap(fn (array $held): array => $held['held'] ? $held['holds'] : array_map($this->asReleased(...), $held['holds']))
            ->all()));

        if ($holds !== []) {
            $metadata[HoldSectionForContentReview::METADATA_KEY] = $holds;
        }

        if ($covering->contains(static fn (array $held): bool => $held['held'])) {
            $flags = $this->reviewFlagsOf($metadata);
            $metadata['review_flags'] = HoldSectionForContentReview::isHeld($flags)
                ? $flags
                : [...$flags, HoldSectionForContentReview::FLAG];
            $payload['needs_manual_review'] = true;
        }

        $payload['metadata'] = $metadata;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function asReleased(array $record): array
    {
        return HoldSectionForContentReview::isLive($record)
            ? [...$record, 'released_at' => CarbonImmutable::now()->toIso8601String()]
            : $record;
    }

    /**
     * Give an incoming talk the answer on whether it is cut with its reading
     * ({@see TalkReadingPairing}) from the stored talk it overlaps most. Like a content hold,
     * the answer follows its talk, not the row: a re-detection that moves the talk's edges
     * while sections before it come or go leaves it on another row, or a new one.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array{start_time: float, end_time: float, answer: array<string, mixed>}>  $talkAnswers
     * @return array<string, mixed>
     */
    private function withTalkAnswer(array $payload, array $talkAnswers): array
    {
        /** @var array<string, mixed> $metadata */
        $metadata = $payload['metadata'];
        unset($metadata[TalkReadingPairing::METADATA_KEY]);

        if ($payload['section_type'] === ServiceSectionType::ShortTalk->value) {
            $best = null;
            $bestOverlap = 0.0;

            foreach ($talkAnswers as $talk) {
                $overlap = min((float) $payload['end_time'], $talk['end_time']) - max((float) $payload['start_time'], $talk['start_time']);

                if ($overlap > $bestOverlap) {
                    [$best, $bestOverlap] = [$talk['answer'], $overlap];
                }
            }

            if ($best !== null) {
                $metadata[TalkReadingPairing::METADATA_KEY] = $best;
            }
        }

        $payload['metadata'] = $metadata;

        return $payload;
    }

    /**
     * Which incoming section takes each stored section's output edges ({@see OutputEdgeAnswers}):
     * the one of its type that overlaps it most. Like a content hold, the answer follows its
     * content, not its row. A stored answer no incoming section of its type overlaps refuses the
     * whole sync before anything is written: it was heard on that content, and dropping it would
     * quietly undo the operator's ruling.
     *
     * @param  array<int, ServiceSection>  $existing
     * @param  array<int, ClassifiedSection>  $classifiedSections
     * @return array<int, array<string, mixed>> The stored answers, keyed by incoming index
     *
     * @throws UnplacedOutputEdgeAnswerException
     */
    private function outputEdgeAnswersTo(array $existing, array $classifiedSections): array
    {
        $placed = [];
        $unplaced = [];
        $owners = [];

        foreach ($existing as $section) {
            $answers = $section->metadata?->raw[OutputEdgeAnswers::METADATA_KEY] ?? null;

            if (! is_array($answers) || $answers === []) {
                continue;
            }

            $active = OutputEdgeAnswers::recordsOf($section) !== [];
            $best = null;
            $bestOverlap = 0.0;

            foreach ($classifiedSections as $index => $sectionData) {
                $overlap = min((float) $sectionData['end_time'], (float) $section->end_time) - max((float) $sectionData['start_time'], (float) $section->start_time);

                if ($sectionData['section_type'] === $section->section_type->value && $overlap > $bestOverlap) {
                    [$best, $bestOverlap] = [$index, $overlap];
                }
            }

            if ($best === null && ! $active) {
                continue;
            }

            $content = ['id' => $section->id, 'section_type' => $section->section_type->value,
                'start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time];

            if ($best === null) {
                $unplaced[] = $content;

                continue;
            }

            if ($active && isset($owners[$best])) {
                $unplaced[] = $owners[$best];
                $unplaced[] = $content;

                continue;
            }

            $history = [...($placed[$best][OutputEdgeAnswers::HISTORY_KEY] ?? []), ...($answers[OutputEdgeAnswers::HISTORY_KEY] ?? [])];
            $placed[$best] = [...($placed[$best] ?? []), ...$answers];

            if ($history !== []) {
                $placed[$best][OutputEdgeAnswers::HISTORY_KEY] = $history;
            }

            if ($active) {
                $owners[$best] = $content;
            }
        }

        if ($unplaced !== []) {
            throw UnplacedOutputEdgeAnswerException::forAnswers($unplaced);
        }

        return $placed;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $answers
     * @return array<string, mixed>
     */
    private function withOutputEdgeAnswers(array $payload, ?array $answers): array
    {
        /** @var array<string, mixed> $metadata */
        $metadata = $payload['metadata'];
        unset($metadata[OutputEdgeAnswers::METADATA_KEY]);

        if ($answers !== null) {
            $metadata[OutputEdgeAnswers::METADATA_KEY] = $answers;
        }

        $payload['metadata'] = $metadata;

        return $payload;
    }

    /**
     * @param  HeldContent  $held
     * @param  array<string, mixed>  $sectionData
     */
    private function coversHeldContent(array $held, array $sectionData): bool
    {
        return $sectionData['section_type'] === $held['section_type']
            && (float) $sectionData['start_time'] < $held['end_time']
            && (float) $sectionData['end_time'] > $held['start_time'];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return list<string>
     */
    private function reviewFlagsOf(array $metadata): array
    {
        return array_values(array_filter(
            is_array($metadata['review_flags'] ?? null) ? $metadata['review_flags'] : [],
            'is_string',
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function contentHoldsOf(ServiceSection $section): array
    {
        $holds = $section->metadata?->toArray()[HoldSectionForContentReview::METADATA_KEY] ?? [];

        return array_values(array_filter(is_array($holds) ? $holds : [], 'is_array'));
    }

    /**
     * Delete a removed section's working copies, never media it published or holds in quarantine.
     *
     * Publication points the section's own asset paths at the published files, so a published
     * section's "extracted" asset is the public copy; its handler demotes it instead. Quarantine
     * can hold a candidate's only durable copy while it awaits approval, and only custody steps
     * (publication, promotion) move bytes out of it. Deletion waits for the commit, so a sync that
     * rolls back restores a row whose files are still there.
     */
    private function cleanupExtractedAssets(ServiceSection $section): void
    {
        if ($this->holdsPublishedMedia($section)
            || $this->holdsQuarantinedMedia($section)
            || str_starts_with($section->extracted_video_path ?? '', 'sermons/songs/')) {
            return;
        }

        $disk = $section->extractedAssetDisk();
        $paths = [$section->extracted_video_path, $section->extracted_audio_path];

        DB::afterCommit(function () use ($disk, $paths): void {
            foreach ($paths as $path) {
                $this->deleteResolvedPath($disk, $path);
            }
        });
    }

    private function holdsQuarantinedMedia(ServiceSection $section): bool
    {
        $quarantine = config('media-processing.storage.historic_quarantine_disk');

        return is_string($quarantine) && $quarantine !== '' && $section->extractedAssetDisk() === $quarantine;
    }

    private function holdsPublishedMedia(ServiceSection $section): bool
    {
        return $section->publication_status === ServiceSectionPublicationStatus::Published
            || $section->published_sermon_id !== null
            || SongVideo::query()->where('service_section_id', $section->id)->exists();
    }

    private function deleteResolvedPath(string $disk, ?string $path): void
    {
        if (! is_string($path) || $path === '') {
            return;
        }

        try {
            if (Storage::disk($disk)->exists($path)) {
                Storage::disk($disk)->delete($path);
            }
        } catch (Throwable $throwable) {
            Log::warning('Failed to clean up extracted section asset on disk', $this->sanitizeArrayForLog([
                'disk' => $disk,
                'path' => $path,
                'error' => $throwable->getMessage(),
            ]));
        }
    }
}
