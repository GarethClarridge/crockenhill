<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Data\SpeakerNamingVerdict;
use App\Enums\RotaRole;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\RotaServicePlan;
use App\Models\Sermon;
use App\Models\ServiceSection;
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
     * @param  int|null  $excludingPreacherId  Rank as if this speaker were not in the library (measurement only).
     * @return array{written: list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>, voice: list<array{preacher_id: int, similarity: float, recordings: int}>}
     */
    public function evidenceForSermon(Sermon $sermon, ?int $excludingPreacherId = null): array
    {
        return [
            'written' => $this->writtenEvidence($sermon->date->toDateString(), $sermon->service?->value, ['preaching'], ['preaching']),
            'voice' => $this->voiceEvidence(['sermon_id' => $sermon->id], $excludingPreacherId),
        ];
    }

    public function voiceLibraryFingerprint(): string
    {
        return $this->library->fingerprint();
    }

    public function verdictForSection(ServiceSection $section): SpeakerNamingVerdict
    {
        $evidence = $this->evidenceForSection($section);

        return $this->rule->decide($evidence['written'], $evidence['voice']);
    }

    /**
     * A talk's evidence: what its own service's order and email name for a talk, and its voice.
     *
     * A talk whose type is confirmed as a children's talk reads only children's-talk mentions;
     * any other talk reads the other-talk mentions as well, since the type is often not yet known.
     * The rota names a children's speaker only, so only a confirmed children's talk reads it (#1595).
     *
     * @param  int|null  $excludingPreacherId  Rank as if this speaker were not in the library (measurement only).
     * @return array{written: list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>, voice: list<array{preacher_id: int, similarity: float, recordings: int}>}
     */
    public function evidenceForSection(ServiceSection $section, ?int $excludingPreacherId = null): array
    {
        return [
            'written' => $this->writtenEvidenceForSection($section),
            'voice' => $this->voiceEvidence(['service_section_id' => $section->id], $excludingPreacherId),
        ];
    }

    /** @return list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}> */
    public function writtenEvidenceForSection(ServiceSection $section): array
    {
        $service = $section->churchServiceItem?->churchService;
        $isChildrensTalk = $section->publicationTalkType() === TalkType::ChildrensTalk;
        $mentionRoles = $isChildrensTalk ? ['childrens_talk'] : ['childrens_talk', 'other_talk'];
        $rotaRoles = $isChildrensTalk ? ['childrens_talk'] : [];

        return $service === null ? [] : $this->writtenEvidence($service->date->toDateString(), $service->service->value, $mentionRoles, $rotaRoles);
    }

    /**
     * Mentions of these roles bound to a date, from current extractions only. A mention with the
     * recording's own service is exact; one with no service is date-only. A mention naming the
     * other service that day is evidence about a different recording. The Sunday rota is one more
     * written source.
     *
     * @param  list<string>  $mentionRoles
     * @param  list<string>  $rotaRoles
     * @return list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>
     */
    private function writtenEvidence(string $date, ?string $service, array $mentionRoles, array $rotaRoles): array
    {
        $written = $this->rotaEvidence($date, $service, $rotaRoles);

        SpeakerNameMention::query()
            ->whereIn('role', $mentionRoles)
            ->whereDate('target_date', $date)
            ->whereHas('extraction', fn ($query) => $query->whereNull('superseded_at'))
            ->get()
            ->each(function (SpeakerNameMention $mention) use ($service, &$written): void {
                $exact = $mention->target_service !== null && $mention->target_service === $service;

                if ($mention->target_service !== null && ! $exact) {
                    return;
                }

                $written[] = [
                    'preacher_ids' => $this->candidateIds($mention->spoken_name),
                    'exact_service' => $exact,
                    'spoken_name' => $mention->spoken_name,
                ];
            });

        return $written;
    }

    /**
     * Who the Sunday rota says is due to speak (#1584).
     *
     * Read as it stands now rather than stored as mentions, so a name taken off the rota stops
     * counting at once. A service not held here, or a role still needing cover, names nobody.
     *
     * @param  list<string>  $roles
     * @return list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>
     */
    private function rotaEvidence(string $date, ?string $service, array $roles): array
    {
        $plan = RotaServicePlan::forService($date, SermonService::tryFrom((string) $service));

        if ($plan === null || $plan->not_held_here) {
            return [];
        }

        $written = [];
        if (in_array('preaching', $roles, true) && ! $plan->needsCover(RotaRole::Preacher) && filled($plan->plannedPreacher())) {
            $written[] = [
                'preacher_ids' => $plan->preacher_id === null ? $this->candidateIds($plan->plannedPreacher()) : [$plan->preacher_id],
                'exact_service' => true,
                'spoken_name' => $plan->plannedPreacher(),
            ];
        }
        if (in_array('childrens_talk', $roles, true) && ! $plan->needsCover(RotaRole::ChildrensTalk) && filled($plan->plannedChildrensTalkSpeaker())) {
            $written[] = [
                'preacher_ids' => $plan->childrens_talk_preacher_id === null ? $this->candidateIds($plan->plannedChildrensTalkSpeaker()) : [$plan->childrens_talk_preacher_id],
                'exact_service' => true,
                'spoken_name' => $plan->plannedChildrensTalkSpeaker(),
            ];
        }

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
    private function candidateIds(string $spokenName): array
    {
        $resolved = $this->resolver->preacher($spokenName);

        if ($resolved['preacher_id'] !== null) {
            return [$resolved['preacher_id']];
        }

        return $resolved['candidate_preacher_ids'] ?? [];
    }

    /**
     * @param  array<string, int>  $key  The sermon or talk section the embedding belongs to.
     * @return list<array{preacher_id: int, similarity: float, recordings: int}>
     */
    private function voiceEvidence(array $key, ?int $excludingPreacherId = null): array
    {
        $embedding = SpeakerEmbedding::query()
            ->where($key)
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->where('status', SpeakerEmbedding::STATUS_EMBEDDED)
            // Too little sound to judge: no voice evidence, so only a written name can propose.
            ->where('audible_share', '>=', (float) config('media-processing.speaker_identification.naming.subject_min_audible_share', 0.70))
            ->first();

        return $embedding instanceof SpeakerEmbedding ? $this->library->rank($embedding, excludingPreacherId: $excludingPreacherId) : [];
    }
}
