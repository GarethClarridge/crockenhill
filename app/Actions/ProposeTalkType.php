<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ServiceSectionMetadata;
use App\Data\TalkTypeInput;
use App\Data\TalkTypeProposal;
use App\Models\ServiceSection;
use App\Services\ChurchService\TalkTypeAutomaticConfirmation;
use App\Services\ChurchService\TalkTypeInputBuilder;
use App\Services\Preacher\TalkSpeakerService;

/** Stores an already computed proposal; performs no classification or processing. */
class ProposeTalkType
{
    public function __construct(
        private readonly TalkTypeInputBuilder $inputs,
        private readonly TalkTypeAutomaticConfirmation $confirmation,
        private readonly TalkSpeakerService $speakers,
    ) {}

    /**
     * Applies automatic confirmation (T11–T15) to a section's stored proposal without a new proposal.
     * Serves the unchanged-proposal re-run; an operator's answer is never touched.
     */
    public function confirmStored(int $sectionId): void
    {
        $connection = (new ServiceSection)->getConnection();
        $connection->transaction(function () use ($sectionId): void {
            $section = ServiceSection::query()->lockForUpdate()->find($sectionId);
            if ($section !== null) {
                $this->storeConfirmation($section);
            }
        });
    }

    /** @return 'stored'|'unchanged'|'stale'|'ineligible' */
    public function persist(TalkTypeInput $input, TalkTypeProposal $proposal): string
    {
        $connection = (new ServiceSection)->getConnection();

        return $connection->transaction(function () use ($input, $proposal): string {
            $section = ServiceSection::query()->find($input->sectionId);
            if ($section === null || $input->ineligibleReasons !== []
                || ! is_string($input->versions['classifier'] ?? null) || trim($input->versions['classifier']) === '') {
                return 'ineligible';
            }
            $fresh = $this->inputs->build($section, $input->versions, lockForUpdate: true);
            if ($fresh->ineligibleReasons !== []) {
                return 'ineligible';
            }
            if (! hash_equals($input->inputHash(), $fresh->inputHash())) {
                return 'stale';
            }
            $section = ServiceSection::query()->lockForUpdate()->findOrFail($input->sectionId);
            $metadata = $section->metadata?->toArray() ?? [];
            $talk = is_array($metadata['talk_type'] ?? null) ? $metadata['talk_type'] : [];
            if (($talk['input_hash'] ?? null) === $fresh->inputHash() && in_array($talk['proposal_status'] ?? null, ['completed', 'unresolved'], true)) {
                $this->storeConfirmation($section);

                return 'unchanged';
            }
            $keys = array_merge(array_keys($proposal->toArray()), ['input_hash', 'versions', 'classifier_version', 'input_provenance', 'proposed_at']);
            if (isset($talk['input_hash'])) {
                $talk['proposal_history'][] = array_intersect_key($talk, array_flip($keys));
            }
            if (! array_key_exists('structure_proposed', $talk)) {
                $talk['structure_proposed'] = $fresh->structureProposed;
            }
            $metadata['talk_type'] = array_replace($talk, $proposal->toArray(), [
                'input_hash' => $fresh->inputHash(), 'versions' => $fresh->versions,
                'classifier_version' => $fresh->versions['classifier'] ?? null,
                'input_provenance' => $fresh->provenance, 'proposed_at' => now()->toIso8601String(),
            ]);
            unset($metadata['talk_type_assessment']);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $section->save();
            $this->storeConfirmation($section);

            return 'stored';
        });
    }

    /**
     * Records why a chain attempt could not assess the talk, and against which input, so a
     * refusal is visible on the section rather than only in a completed step.
     *
     * @param  list<string>  $reasons
     */
    public function recordRefusal(int $sectionId, array $reasons, string $inputHash): void
    {
        (new ServiceSection)->getConnection()->transaction(function () use ($sectionId, $reasons, $inputHash): void {
            $section = ServiceSection::query()->lockForUpdate()->find($sectionId);
            if ($section === null) {
                return;
            }
            $metadata = $section->metadata?->toArray() ?? [];
            $previous = $metadata['talk_type_assessment'] ?? null;
            if (is_array($previous) && ($previous['skipped_reasons'] ?? null) === $reasons && ($previous['input_hash'] ?? null) === $inputHash) {
                return;
            }
            $metadata['talk_type_assessment'] = ['skipped_reasons' => $reasons, 'input_hash' => $inputHash, 'at' => now()->toIso8601String()];
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $section->save();
        });
    }

    private function storeConfirmation(ServiceSection $section): void
    {
        $metadata = $section->metadata?->toArray() ?? [];
        if (! is_array($metadata['talk_type'] ?? null)) {
            return;
        }
        $transcript = $metadata['transcript'] ?? null;
        $applied = $this->confirmation->apply(
            $metadata['talk_type'],
            is_string($transcript) ? str_word_count($transcript) : null,
            (float) $section->end_time - (float) $section->start_time,
        );
        if ($applied !== $metadata['talk_type']) {
            $metadata['talk_type'] = $applied;
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        }
        $this->speakers->settleForWithheldTalk($section);
        if ($section->isDirty()) {
            $section->save();
        }
    }
}
