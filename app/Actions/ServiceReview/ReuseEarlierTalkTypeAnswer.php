<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\AnsweredTalkPublication;
use App\Services\ChurchService\TalkTypeInputBuilder;

/**
 * Applies an operator's talk-type answer given on an earlier listening page, when the question it
 * answered is still the question the review page asks.
 *
 * The answer is reused only for the same run and section, the exact span the operator heard, the
 * same service transcript (SHA-256 of the stored file), and a choice whose meaning has not changed.
 * "None of four" predates church updates, so it cannot say "not a talk" and is never reused. Any
 * answer already on the section — operator, automatic or an earlier reuse with another value —
 * wins, so a later ruling is never overwritten and a repeat changes nothing.
 *
 * The answer settles the type only. Publication follows the same handoff as a fresh answer
 * ({@see AnsweredTalkPublication}), which grants no approval the talk still needs.
 */
class ReuseEarlierTalkTypeAnswer
{
    public const string SOURCE = 'earlier_answer';

    /** Choices on the November talk-type pages whose meaning is unchanged. */
    private const array REUSABLE_CHOICES = [
        'childrens_talk' => TalkType::ChildrensTalk,
        'partner_update' => TalkType::PartnerUpdate,
        'testimony' => TalkType::Testimony,
    ];

    private const float SPAN_TOLERANCE_SECONDS = 0.001;

    public function __construct(
        private readonly TalkTypeInputBuilder $inputs,
        private readonly AnsweredTalkPublication $publication,
    ) {}

    /**
     * @param  array<string, mixed>  $answer  One answer from an operator-answers file.
     * @return array{outcome: 'reusable'|'unchanged'|'refused', reason: string, section_id: int|null, value?: string}
     */
    public function assess(array $answer): array
    {
        $sectionId = is_numeric($answer['section_id'] ?? null) ? (int) $answer['section_id'] : null;
        $section = $sectionId === null ? null : ServiceSection::query()->with('processingLog')->find($sectionId);

        return $this->judge($section, $answer, $sectionId);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array{file: string}  $provenance
     * @return array{outcome: 'applied'|'unchanged'|'refused', reason: string, section_id: int|null, value?: string, publication_dispatched?: bool}
     */
    public function apply(array $answer, int $userId, array $provenance): array
    {
        $sectionId = is_numeric($answer['section_id'] ?? null) ? (int) $answer['section_id'] : null;

        return (new ServiceSection)->getConnection()->transaction(function () use ($answer, $sectionId, $userId, $provenance): array {
            $section = $sectionId === null ? null : ServiceSection::query()->with('processingLog')->lockForUpdate()->find($sectionId);
            $verdict = $this->judge($section, $answer, $sectionId);
            $value = $verdict['value'] ?? null;
            if ($verdict['outcome'] === 'refused' || $verdict['outcome'] === 'unchanged') {
                return $verdict;
            }
            if (! $section instanceof ServiceSection || $value === null) {
                return ['outcome' => 'refused', 'reason' => 'section_missing', 'section_id' => $sectionId];
            }

            $metadata = $section->metadata?->toArray() ?? [];
            $record = is_array($metadata['talk_type'] ?? null) ? $metadata['talk_type'] : ['proposed' => null];
            $record['reviewed'] = [
                'value' => $value,
                'source' => self::SOURCE,
                'user_id' => $userId,
                'at' => now()->toIso8601String(),
                'answered_at' => (string) ($answer['saved_at'] ?? ''),
                'answer_file' => $provenance['file'],
                'answer_choice' => (string) $answer['choice'],
                'transcript_sha256' => (string) $answer['transcript_sha256'],
            ];
            $metadata['talk_type'] = $record;
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $section->save();

            return ['outcome' => 'applied', 'reason' => $verdict['reason'], 'section_id' => $sectionId, 'value' => $value,
                'publication_dispatched' => $this->publication->afterAnswer($section)];
        });
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{outcome: 'reusable'|'unchanged'|'refused', reason: string, section_id: int|null, value?: string}
     */
    private function judge(?ServiceSection $section, array $answer, ?int $sectionId): array
    {
        $refuse = static fn (string $reason): array => ['outcome' => 'refused', 'reason' => $reason, 'section_id' => $sectionId];

        if (! $section instanceof ServiceSection) {
            return $refuse('section_missing');
        }
        if ($section->section_type !== ServiceSectionType::ShortTalk) {
            return $refuse('no_longer_a_short_talk');
        }
        if ((int) ($answer['run_id'] ?? 0) !== $section->media_processing_log_id) {
            return $refuse('run_changed');
        }
        if (! is_numeric($answer['start_seconds'] ?? null) || ! is_numeric($answer['end_seconds'] ?? null)
            || abs((float) $section->start_time - (float) $answer['start_seconds']) > self::SPAN_TOLERANCE_SECONDS
            || abs((float) $section->end_time - (float) $answer['end_seconds']) > self::SPAN_TOLERANCE_SECONDS) {
            return $refuse('span_changed');
        }

        $type = self::REUSABLE_CHOICES[(string) ($answer['choice'] ?? '')] ?? null;
        if (! $type instanceof TalkType) {
            return $refuse('choice_meaning_changed');
        }

        $reviewed = $section->metadata?->talkType?->reviewed;
        if (is_array($reviewed) && isset($reviewed['value'])) {
            return ($reviewed['value'] === $type->value && ($reviewed['source'] ?? null) === self::SOURCE)
                ? ['outcome' => 'unchanged', 'reason' => 'already_reused', 'section_id' => $sectionId, 'value' => $type->value]
                : $refuse('already_answered');
        }

        $hash = $this->inputs->build($section)->provenance['transcript']['content_hash'] ?? null;
        if (! is_string($hash) || ! is_string($answer['transcript_sha256'] ?? null)
            || ! hash_equals($hash, $answer['transcript_sha256'])) {
            return $refuse('transcript_changed');
        }

        return ['outcome' => 'reusable', 'reason' => 'same_question', 'section_id' => $sectionId, 'value' => $type->value];
    }
}
