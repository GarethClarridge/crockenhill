<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Actions\FlagPublishedReferenceContradictsSermon;
use App\Data\ServiceSectionMetadata;
use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Models\ChurchServiceItem;
use App\Models\ServiceSection;
use App\Services\ChurchService\ExtractedSectionMediaChecker;
use App\Services\ChurchService\SectionPublication\AnsweredTalkPublication;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Preacher\TalkSpeakerService;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Services\Song\SongVideoService;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveServiceSection
{
    public function __construct(
        private readonly TalkSpeakerService $speakerService,
        private readonly ConfirmServiceSection $confirmSection,
        private readonly ServiceSectionPublicationTransitionService $publicationTransitions,
        private readonly ExtractedSectionMediaChecker $mediaChecker,
        private readonly ReturnTalkCandidateForRecut $returnForRecut,
        private readonly SongVideoService $songVideos,
    ) {}

    /**
     * Validate and persist section type, title, and speaker corrections from the review dashboard.
     *
     * Throws ValidationException on invalid input; throws \RuntimeException if the section
     * is no longer a review candidate.
     *
     * @param  array<int, array{section_type:string,title:string,sermon_reference?:string,end_time?:string|int|float|null,talk_type?:string|null,talk_series?:string|null,church_service_item_id?:string|null}>  $sectionEdits
     * @param  array<int, array{preacher_id:string,speaker_name:string}>  $speakerEdits
     * @param  SectionReviewQuestion|null  $answering  The question on screen that this save answers. Only its flags
     *                                                 clear, and a talk's type or speaker is stored only when it is the
     *                                                 question; null saves corrections and answers nothing.
     *
     * @throws ValidationException
     */
    public function execute(
        ServiceSection $section,
        array $sectionEdits,
        array $speakerEdits,
        int $userId,
        ?SectionReviewQuestion $answering = null,
    ): void {
        if ($answering === SectionReviewQuestion::PreachedPassage) {
            $reference = $sectionEdits[$section->id]['sermon_reference'] ?? null;
            if ($section->section_type !== ServiceSectionType::Sermon || ! is_string($reference)
                || mb_strlen($reference) > 255 || app(ScriptureReferenceResolver::class)->normalizeAll($reference) === null) {
                throw ValidationException::withMessages(['sermon_reference' => 'Enter a Bible passage such as Luke 2:8–20.']);
            }

            $metadata = $section->metadata?->toArray() ?? [];
            $metadata['sermon_reference'] = trim($reference);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $this->confirmSection->apply($section, $answering, $userId);
            $section->save();
            app(FlagPublishedReferenceContradictsSermon::class)($section->processingLog);
            $section->refresh();

            return;
        }

        $section->loadMissing('churchServiceItem');

        $payload = array_merge([
            'section_type' => $section->section_type->value,
            'title' => (string) ($section->title ?? ''),
            'end_time' => (string) $section->end_time,
            'preacher_id' => '',
            'speaker_name' => '',
            'talk_type' => $section->metadata?->talkType?->reviewed['value'] ?? '',
            'talk_series' => $section->metadata?->talkType?->reviewed['series'] ?? '',
            'sermon_section_ids' => null,
            'sermon_composition_identity' => null,
            'church_service_item_id' => (string) ($section->church_service_item_id ?? ''),
        ], $sectionEdits[$section->id] ?? [], $speakerEdits[$section->id] ?? []);
        $churchServiceId = $section->processingLog->church_service_id;
        $itemChanged = (string) $payload['church_service_item_id'] !== (string) ($section->church_service_item_id ?? '');

        $originalSectionType = $section->section_type;
        $originalEndTime = (float) $section->end_time;
        $originalStartTime = (float) $section->start_time;

        $validator = Validator::make(
            $payload,
            [
                'section_type' => ['required', Rule::in(array_map(
                    static fn (ServiceSectionType $type): string => $type->value,
                    ServiceSectionType::cases()
                ))],
                'title' => ['required', 'string', 'max:255'],
                'sermon_section_ids' => ['nullable', 'string', 'regex:/^\d+(?:\s*,\s*\d+)*$/'],
                'sermon_composition_identity' => ['nullable', 'string', 'size:64'],
                'end_time' => ['required', 'numeric', 'min:0', 'max:9999999.999'],
                'preacher_id' => ['nullable', 'integer', 'exists:preachers,id'],
                'speaker_name' => ['nullable', 'string', 'max:255'],
                'talk_type' => ['nullable', Rule::in([
                    ...array_map(static fn (TalkType $type): string => $type->value, TalkType::nonSermon()),
                    'none',
                ])],
                'talk_series' => ['nullable', 'string', 'max:255'],
                'church_service_item_id' => $itemChanged
                    ? ['nullable', 'integer', Rule::exists('church_service_items', 'id')->where('church_service_id', $churchServiceId ?? 0)]
                    : ['nullable'],
            ],
            [
                'section_type.required' => 'Choose a section type.',
                'title.required' => 'Enter a title before saving.',
                'end_time.required' => 'Enter an end time.',
                'end_time.numeric' => 'The end time must be a number of seconds.',
                'talk_type.in' => 'Choose a talk type from the list.',
                'church_service_item_id.exists' => 'Choose an order-of-service item from this service.',
            ]
        );

        $validator->after(function (\Illuminate\Validation\Validator $validator) use (
            $payload,
            $section,
            $originalSectionType,
            $originalEndTime,
            $originalStartTime,
            $itemChanged,
            $answering,
        ): void {
            $targetType = ServiceSectionType::tryFrom($payload['section_type']);
            $item = ($itemChanged || $targetType !== $originalSectionType) && is_numeric($payload['church_service_item_id']) ? ChurchServiceItem::query()->find((int) $payload['church_service_item_id']) : null;

            if ($targetType instanceof ServiceSectionType && $item instanceof ChurchServiceItem
                && ! ServiceStructureValidator::sectionMayClaimItemOfType($targetType, $item->semanticSectionType())) {
                $validator->errors()->add('church_service_item_id', sprintf(
                    'A %s cannot be the order-of-service item "%s" (a %s). Choose its item again, or none.',
                    strtolower($targetType->label()),
                    $item->title,
                    strtolower($item->semanticSectionType()->label()),
                ));
            }

            if ($targetType === ServiceSectionType::ShortTalk && $answering === SectionReviewQuestion::Speaker) {
                $existingSpeaker = $section->publicationTalkSpeaker();
                $speakerName = trim($payload['speaker_name']);
                $preacherId = $payload['preacher_id'];
                $hasSpeakerInput = (is_numeric($preacherId) && (int) $preacherId > 0) || $speakerName !== '';

                if ($existingSpeaker === null && ! $hasSpeakerInput && $payload['talk_type'] !== 'none') {
                    $validator->errors()->add('speaker_name', 'Choose a preacher or enter a fallback speaker name for this short talk.');
                }
            }

            $endTime = $payload['end_time'] ?? null;

            if (! is_numeric($endTime)) {
                return;
            }

            $endTime = (float) $endTime;
            $endTimeChanged = abs($endTime - $originalEndTime) > 0.0005;

            if ($endTime <= $originalStartTime) {
                $validator->errors()->add('end_time', 'The end time must be after the start time.');
            }

            if (! $endTimeChanged) {
                return;
            }

            if ($targetType !== ServiceSectionType::ShortTalk) {
                $validator->errors()->add('end_time', 'Only short-talk candidates can be recut from this review panel.');

                return;
            }

            if ($originalSectionType !== ServiceSectionType::ShortTalk) {
                $validator->errors()->add('end_time', 'The inclusive short-talk candidate must be prepared before it can be recut.');

                return;
            }

            if ($endTime > $originalEndTime) {
                $validator->errors()->add('end_time', 'A reviewed recut may only shorten the current inclusive candidate.');
            }

            if ($section->publication_status === ServiceSectionPublicationStatus::Published) {
                $validator->errors()->add('end_time', 'Published sections cannot be recut here.');
            }
        });

        $validated = $validator->validate();
        $compositionChanged = $originalSectionType->value !== $validated['section_type']
            || abs((float) $validated['end_time'] - $originalEndTime) > 0.0005;

        $reviewingParts = $section->section_type === ServiceSectionType::Sermon && is_string($validated['sermon_section_ids'] ?? null);
        if ($reviewingParts) {
            try {
                $this->withSourceContext($section, fn () => app(SermonExtractionPlanResolver::class)->reviewComposition(
                    $section->processingLog,
                    array_map(static fn (string $id): int => (int) trim($id), explode(',', $validated['sermon_section_ids'])),
                    $validated['sermon_composition_identity'] ?? '',
                    $userId,
                ));
                $section->refresh();
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['sermon_section_ids' => $exception->getMessage()]);
            }
        }

        $targetEndTime = (float) $validated['end_time'];
        $boundaryChanged = $originalSectionType === ServiceSectionType::ShortTalk
            && ServiceSectionType::from($validated['section_type']) === ServiceSectionType::ShortTalk
            && abs($targetEndTime - $originalEndTime) > 0.0005;

        $section->section_type = ServiceSectionType::from($validated['section_type']);
        $section->title = trim($validated['title']);

        $metadata = $this->withItemLink($section, $validated['church_service_item_id'] ?? null, $section->metadata?->toArray() ?? [], $userId);
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);

        if ($boundaryChanged) {
            $metadata = $this->recordReviewedRecut(
                metadata: $metadata,
                originalStartTime: $originalStartTime,
                originalEndTime: $originalEndTime,
                newEndTime: $targetEndTime,
                userId: $userId,
            );
            $section->end_time = $targetEndTime;
            $section->duration = max(0.0, $targetEndTime - $originalStartTime);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        }

        if ($section->section_type === ServiceSectionType::ShortTalk && $answering === SectionReviewQuestion::Speaker) {
            $this->speakerService->storeManualReview(
                $section,
                $this->normalizeSpeakerPreacherId($validated['preacher_id']),
                $validated['speaker_name'],
                $userId
            );
        } elseif ($section->section_type !== ServiceSectionType::ShortTalk) {
            unset($metadata['talk_speaker']);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        }

        if ($section->section_type !== ServiceSectionType::ShortTalk || $answering === SectionReviewQuestion::TalkType) {
            $section->metadata = ServiceSectionMetadata::fromArray($this->withReviewedTalkType(
                $section->metadata?->toArray() ?? [],
                $section->section_type,
                $validated['talk_type'] ?? null,
                $userId,
                $validated['talk_series'] ?? null,
            ));
        }

        // One save answers one question: the one on screen. A content hold, a doubt about the
        // section's place or a speaker still to name stays open for its own turn (17 December 2026).
        if ($answering !== null) {
            $this->confirmSection->apply($section, $answering, $userId);
        }
        // "Not a talk" publishes nothing, so who gave it is no longer a question: it is withdrawn, not answered.
        if ($answering === SectionReviewQuestion::TalkType && $section->isWithheldTalk()) {
            $this->confirmSection->apply($section, SectionReviewQuestion::Speaker, $userId);
        }

        if ($boundaryChanged) {
            $this->returnForRecut->apply($section);
            $section->save();
            $this->updateSermonPlan($section, $compositionChanged, $reviewingParts || $answering !== null, $userId);
            $section->loadMissing('processingLog');
            PrepareSectionPublicationCandidates::dispatchStandalone($section->processingLog);

            return;
        }

        if (
            ! $this->publicationTransitions->isPublishableType($section)
            && $section->publication_status !== ServiceSectionPublicationStatus::NotApplicable
        ) {
            $this->publicationTransitions->transition($section, ServiceSectionPublicationStatus::NotApplicable);
        } elseif (
            $this->publicationTransitions->isPublishableType($section)
            && ! $section->needs_manual_review
            && $section->publication_status === ServiceSectionPublicationStatus::NotApplicable
        ) {
            $section->save();

            if ($this->mediaChecker->hasExtractedMedia($section)) {
                if ($section->extracted_at === null) {
                    $section->extracted_at = now();
                }

                if ($section->unpublished_expires_at === null) {
                    $retainHours = (int) config('media-processing.section_publishing.retain_unpublished_hours', 48);
                    $section->unpublished_expires_at = now()->addHours(max(1, $retainHours));
                }

                $this->publicationTransitions->transition($section, ServiceSectionPublicationStatus::PendingApproval);
                $section->save();
            } else {
                $section->loadMissing('processingLog');
                PrepareSectionPublicationCandidates::dispatchStandalone($section->processingLog);
            }

            $this->updateSermonPlan($section, $compositionChanged, $reviewingParts || $answering !== null, $userId);

            return;
        }

        $section->save();
        $this->updateSermonPlan($section, $compositionChanged, $reviewingParts || $answering !== null, $userId);
        if (! $section->needs_manual_review) {
            app(AnsweredTalkPublication::class)->afterAnswer($section);
        }
    }

    /**
     * Link the section to the item the reviewer chose, taking it from any other section of the run
     * that held it: one item is one section's (1363's split left the sermon's item on its prayer).
     * Either section's clip of a song it no longer holds is released (1378 kept "When I Was Lost").
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function withItemLink(ServiceSection $section, mixed $itemId, array $metadata, int $userId): array
    {
        $itemId = is_numeric($itemId) ? (int) $itemId : null;

        if ($itemId === $section->church_service_item_id) {
            return $metadata;
        }

        $holder = $itemId === null ? null : ServiceSection::query()
            ->where('media_processing_log_id', $section->media_processing_log_id)
            ->where('church_service_item_id', $itemId)
            ->whereKeyNot($section->id)
            ->first();
        $holder?->forceFill(['church_service_item_id' => null])->save();

        if ($holder instanceof ServiceSection) {
            $this->songVideos->releaseFromSection($holder->id, $holder->unsetRelation('churchServiceItem')->resolvedSongId());
        }

        $metadata['manual_item_link'] = [
            'from' => $section->church_service_item_id,
            'to' => $itemId,
            'taken_from_section_id' => $holder?->id,
            'by_user_id' => $userId,
            'at' => now()->toIso8601String(),
        ];
        $section->church_service_item_id = $itemId;
        $this->songVideos->releaseFromSection($section->id, $section->unsetRelation('churchServiceItem')->resolvedSongId());

        return $metadata;
    }

    private function updateSermonPlan(ServiceSection $section, bool $changed, bool $answered, int $userId): void
    {
        $run = $section->processingLog;
        if ($changed && (isset($run->processing_metadata?->raw['sermon_composition'])
            || $run->serviceSections()->where('section_type', ServiceSectionType::Sermon)->exists())) {
            $this->withSourceContext($section, fn () => app(SermonExtractionPlanResolver::class)->persistComposition($run->refresh()));
        }

        $sourcePath = $run->source_file_path;
        if ((! $changed && ! $answered) || $run->sermon_id !== null
            || ($run->manualReviewMetadata()['reason_code'] ?? null) !== ResumeAnsweredSermonComposition::REASON
            || ! is_string($sourcePath) || $sourcePath === '') {
            return;
        }

        if ($this->withSourceContext($section, fn () => app(VideoStorageService::class)->sourceVideoExistsForPath($sourcePath))) {
            app(ResumeAnsweredSermonComposition::class)->recheck($run, $userId);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function withSourceContext(ServiceSection $section, Closure $callback): mixed
    {
        $context = $section->processingLog->historicStagingContext();

        return $context === null ? $callback() : app(HistoricStagingContextRegistry::class)->within($context, $callback);
    }

    /**
     * Record the operator's talk type for a short talk, keeping who chose it and
     * when; a section retyped away from a short talk drops the whole record, as it
     * drops the speaker. Saving the same type again leaves the record untouched.
     *
     * The series the operator accepts is recorded beside the confirmed type, apart from the
     * proposed series: only a confirmed type carries one, a blank clears it, and a later
     * proposal never touches it.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function withReviewedTalkType(array $metadata, ServiceSectionType $sectionType, ?string $talkType, int $userId, ?string $series = null): array
    {
        if ($sectionType !== ServiceSectionType::ShortTalk) {
            unset($metadata['talk_type']);

            return $metadata;
        }

        if ($talkType === null || $talkType === '') {
            return $metadata;
        }

        $record = is_array($metadata['talk_type'] ?? null) ? $metadata['talk_type'] : ['proposed' => null];
        $series = $talkType === 'none' || $series === null || trim($series) === ''
            ? null
            : trim((string) preg_replace('/\s+/u', ' ', $series));

        if (($record['reviewed']['value'] ?? null) !== $talkType) {
            $record['reviewed'] = [
                'value' => $talkType,
                'user_id' => $userId,
                'at' => now()->toIso8601String(),
            ];
        }

        if (($record['reviewed']['series'] ?? null) !== $series) {
            if ($series === null) {
                unset($record['reviewed']['series'], $record['reviewed']['series_user_id'], $record['reviewed']['series_at']);
            } else {
                $record['reviewed']['series'] = $series;
                $record['reviewed']['series_user_id'] = $userId;
                $record['reviewed']['series_at'] = now()->toIso8601String();
            }
        }

        $metadata['talk_type'] = $record;

        return $metadata;
    }

    private function normalizeSpeakerPreacherId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function recordReviewedRecut(
        array $metadata,
        float $originalStartTime,
        float $originalEndTime,
        float $newEndTime,
        int $userId,
    ): array {
        $boundary = is_array($metadata['short_talk_boundary'] ?? null)
            ? $metadata['short_talk_boundary']
            : [];
        $reviewedRecuts = is_array($boundary['reviewed_recuts'] ?? null)
            ? $boundary['reviewed_recuts']
            : [];

        $reviewedRecuts[] = [
            'from' => [
                'start_time' => $originalStartTime,
                'end_time' => $originalEndTime,
            ],
            'to' => [
                'start_time' => $originalStartTime,
                'end_time' => $newEndTime,
            ],
            'decided_at' => now()->toIso8601String(),
            'decided_by_user_id' => $userId,
        ];
        $boundary['reviewed_recuts'] = array_values($reviewedRecuts);
        $metadata['short_talk_boundary'] = $boundary;

        return $metadata;
    }
}
