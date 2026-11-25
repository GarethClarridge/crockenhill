<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Data\SpeakerNamingVerdict;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use App\Models\SpeakerNameMention;

/**
 * Gathers a recording's written and voice evidence and hands it to the naming rule
 * (video plan §4.1f W12 step 5). Read-only: it never writes a name.
 */
class SpeakerNaming
{
    public function __construct(
        private readonly SpeakerNamingRule $rule,
        private readonly SpeakerVoiceLibrary $library,
        private readonly SpeakerNameMentionResolver $resolver,
    ) {}

    public function verdictForSermon(Sermon $sermon): SpeakerNamingVerdict
    {
        $evidence = $this->evidenceForSermon($sermon);

        return $this->rule->decide($evidence['written'], $evidence['voice']);
    }

    /**
     * The two kinds of evidence the rule reads, for a caller that also wants to score them
     * separately (the voice's closest speaker on its own, say).
     *
     * @return array{written: list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>, voice: list<array{preacher_id: int, similarity: float, recordings: int}>}
     */
    public function evidenceForSermon(Sermon $sermon): array
    {
        return [
            'written' => $this->writtenEvidence($sermon),
            'voice' => $this->voiceEvidence($sermon),
        ];
    }

    /**
     * Preaching mentions bound to this sermon's date, from current extractions only. A mention
     * with the sermon's own service is exact; one with no service is date-only. A mention
     * naming the other service that day is evidence about a different recording.
     *
     * @return list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>
     */
    private function writtenEvidence(Sermon $sermon): array
    {
        $date = $sermon->date->toDateString();
        $service = $sermon->service?->value;
        $written = [];

        SpeakerNameMention::query()
            ->where('role', 'preaching')
            ->whereDate('target_date', $date)
            ->whereHas('extraction', fn ($query) => $query->whereNull('superseded_at'))
            ->get()
            ->each(function (SpeakerNameMention $mention) use ($service, &$written): void {
                $exact = $mention->target_service !== null && $mention->target_service === $service;

                if ($mention->target_service !== null && ! $exact) {
                    return;
                }

                $written[] = [
                    'preacher_ids' => $this->candidateIds($mention),
                    'exact_service' => $exact,
                    'spoken_name' => $mention->spoken_name,
                ];
            });

        return $written;
    }

    /**
     * The preachers a written name could mean, resolved now rather than as stored.
     *
     * A mention's stored `preacher_id` is as old as its extraction. The preacher list has
     * changed since (name variants, merges, new aliases), and an old resolution is wrong in
     * both directions, so the spoken name goes through the resolver again.
     *
     * @return list<int>
     */
    private function candidateIds(SpeakerNameMention $mention): array
    {
        $resolved = $this->resolver->preacher($mention->spoken_name);

        if ($resolved['preacher_id'] !== null) {
            return [$resolved['preacher_id']];
        }

        return $resolved['candidate_preacher_ids'] ?? [];
    }

    /**
     * @return list<array{preacher_id: int, similarity: float, recordings: int}>
     */
    private function voiceEvidence(Sermon $sermon): array
    {
        $embedding = SpeakerEmbedding::query()
            ->where('sermon_id', $sermon->id)
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->where('status', SpeakerEmbedding::STATUS_EMBEDDED)
            ->first();

        return $embedding instanceof SpeakerEmbedding ? $this->library->rank($embedding) : [];
    }
}
