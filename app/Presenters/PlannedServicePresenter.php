<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Enums\PreacherSource;
use App\Enums\RotaRole;
use App\Enums\ServiceOccasion;
use App\Enums\TalkType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\RotaServicePlan;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Preacher\SpeakerNameMentionResolver;
use App\Services\Scripture\ScriptureReferenceResolver;
use Illuminate\Support\Collection;

/**
 * What the Sunday rota planned for a service beside what its record says (#1584), for admins.
 *
 * A row differs only when both sides say something and they disagree: a blank on either side is
 * something not known, not a difference.
 *
 * @phpstan-type PlannedRow array{label: string, planned: string|null, recorded: string|null, differs: bool}
 */
class PlannedServicePresenter
{
    public function __construct(
        private readonly SpeakerNameMentionResolver $names,
        private readonly ScriptureReferenceResolver $references,
    ) {}

    /** @return list<PlannedRow> Empty when the rota says nothing about this service */
    public function rows(ChurchService $service, ?MediaProcessingLog $recording): array
    {
        $plan = RotaServicePlan::forService($service->date->toDateString(), $service->service);

        if ($plan === null || $plan->isEmpty()) {
            return [];
        }

        $sermons = Sermon::query()
            ->with('preacherProfile')
            ->whereDate('date', $service->date)
            ->where('service', $service->service)
            ->where('content_type', TalkType::Sermon)
            ->orderBy('id')
            ->get()
            ->toBase();
        $communionRecorded = $service->confirmedOccasion() === ServiceOccasion::Communion;

        $rows = [
            $this->row('Status', $plan->notHeldLabel(), $recording !== null && $plan->not_held_here ? 'There is a recording' : null, true),
            $this->row('Leader', $plan->plannedLeader()),
            $this->talkRow('Children’s talk', TalkType::ChildrensTalk, $plan->childrensTalk(), $plan->plannedChildrensTalkSpeaker(), $plan->childrens_talk_preacher_id, $recording),
            $this->talkRow('Mission slot', TalkType::PartnerUpdate, $plan->mission(), $plan->mission_speaker, null, $recording),
            $this->row('Prayer topics', $plan->prayer_topics),
            $this->row('Bible reader', $plan->reader),
            $this->preacherRow($plan, $sermons),
            // Shown side by side but never called different: the same title is often worded two ways.
            $this->row('Sermon', $plan->sermon(), $sermons->map(
                fn (Sermon $sermon): string => implode(' · ', array_filter([$sermon->series, $sermon->title])),
            )->filter()->implode(', ') ?: null),
            $this->passageRow($plan, $sermons),
            $this->row('Communion', $this->plannedCommunion($plan, $communionRecorded), $communionRecorded ? 'Yes' : null, ! $plan->communion),
        ];

        return array_values(array_filter($rows, static fn (array $row): bool => $row['planned'] !== null || $row['recorded'] !== null));
    }

    /**
     * @param  Collection<int, Sermon>  $sermons
     * @return PlannedRow
     */
    private function preacherRow(RotaServicePlan $plan, Collection $sermons): array
    {
        // The placeholder given to a sermon whose preacher nobody has named is not a name.
        $known = $sermons->filter(fn (Sermon $sermon): bool => $sermon->preacher_source !== PreacherSource::Default
            && filled($sermon->preacherProfile->name ?? $sermon->preacher));
        $recorded = $known->map(fn (Sermon $sermon): string => ($sermon->preacherProfile->name ?? $sermon->preacher)
            .($sermon->needs_preacher_review ? ' (not confirmed)' : ''))->unique()->implode(', ');
        $planned = $plan->plannedPreacher();

        return $this->row('Preacher', $planned, $recorded ?: null, ! $known->contains(
            fn (Sermon $sermon): bool => $this->samePerson($planned, $plan->preacher_id, $sermon->preacherProfile->name ?? $sermon->preacher, $sermon->preacher_id),
        ));
    }

    /**
     * @param  Collection<int, Sermon>  $sermons
     * @return PlannedRow
     */
    private function passageRow(RotaServicePlan $plan, Collection $sermons): array
    {
        $recorded = $sermons->pluck('reference')->filter()->unique();

        return $this->row('Passage', $plan->passage, $recorded->implode(', ') ?: null, ! $recorded->contains(
            fn (string $reference): bool => $this->references->referencesAgree((string) $plan->passage, $reference),
        ));
    }

    /** @return PlannedRow */
    private function talkRow(string $label, TalkType $type, ?string $planned, ?string $plannedSpeaker, ?int $plannedSpeakerId, ?MediaProcessingLog $recording): array
    {
        $speakers = collect($recording->serviceSections ?? [])
            ->filter(fn (ServiceSection $section): bool => $section->publicationTalkType() === $type)
            ->map(fn (ServiceSection $section): ?array => $section->publicationTalkSpeaker())
            ->filter();

        return $this->row(
            $label,
            $planned,
            $speakers->pluck('preacher_name')->unique()->implode(', ') ?: null,
            $plannedSpeaker !== null && ! $speakers->contains(
                fn (array $speaker): bool => $this->samePerson($plannedSpeaker, $plannedSpeakerId, $speaker['preacher_name'], $speaker['preacher_id']),
            ),
        );
    }

    private function plannedCommunion(RotaServicePlan $plan, bool $recorded): ?string
    {
        if (! $plan->communion) {
            return $recorded ? 'No' : null;
        }

        $people = array_filter(array_map(
            fn (RotaRole $role): ?string => $plan->planned($role) === null ? null : "{$role->label()}: {$plan->planned($role)}",
            RotaRole::communion(),
        ));

        return implode(' · ', ['Yes', ...$people]);
    }

    private function samePerson(?string $planned, ?int $plannedId, ?string $recorded, ?int $recordedId): bool
    {
        if ($planned === null || $recorded === null) {
            return false;
        }

        if ($plannedId !== null && $recordedId !== null) {
            return $plannedId === $recordedId;
        }

        return $this->names->tokens($planned) === $this->names->tokens($recorded)
            || ($recordedId !== null && in_array($recordedId, $this->names->preacher($planned)['candidate_preacher_ids'] ?? [], true));
    }

    /** @return PlannedRow */
    private function row(string $label, ?string $planned, ?string $recorded = null, bool $disagrees = false): array
    {
        return [
            'label' => $label,
            'planned' => $planned,
            'recorded' => $recorded,
            'differs' => $planned !== null && $recorded !== null && $disagrees,
        ];
    }
}
