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
 * something not known, not a difference. Nor is the person named for a role that needs cover, as
 * somebody else was being looked for.
 *
 * @phpstan-type PlannedRow array{label: string, planned: string|null, recorded: string|null, differs: bool, needs_cover: bool}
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

        // Nobody planned for a service that isn't held here is due to do anything.
        if ($plan->not_held_here) {
            $isRecorded = $recording !== null
                || Sermon::query()->whereDate('date', $service->date)->where('service', $service->service)->exists();

            return [$this->row('Status', $plan->notHeldLabel(), $isRecorded ? 'There is a recording' : null, true)];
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
            $this->roleRow($plan, RotaRole::Leader),
            $this->talkRow($plan, RotaRole::ChildrensTalk, TalkType::ChildrensTalk, $plan->childrens_talk_preacher_id, $recording),
            $this->talkRow($plan, RotaRole::Mission, TalkType::PartnerUpdate, null, $recording),
            $this->row('Prayer topics', $plan->prayer_topics),
            $this->roleRow($plan, RotaRole::Reader),
            $this->preacherRow($plan, $sermons),
            // Shown side by side but never called different: the same title is often worded two ways.
            $this->row('Sermon', $plan->sermon(), $sermons->map(
                fn (Sermon $sermon): string => implode(' · ', array_filter([$sermon->series, $sermon->title])),
            )->filter()->implode(', ') ?: null),
            $this->passageRow($plan, $sermons),
            $this->row('Communion', $this->plannedCommunion($plan, $communionRecorded), $communionRecorded ? 'Yes' : null, ! $plan->communion),
        ];

        return array_values(array_filter($rows, static fn (array $row): bool => $row['planned'] !== null || $row['recorded'] !== null || $row['needs_cover']));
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
        $settled = $plan->settledPerson(RotaRole::Preacher);

        return $this->roleRow($plan, RotaRole::Preacher, $recorded ?: null, $settled !== null && ! $known->contains(
            fn (Sermon $sermon): bool => $this->samePerson($settled, $plan->preacher_id, $sermon->preacherProfile->name ?? $sermon->preacher, $sermon->preacher_id),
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
    private function talkRow(RotaServicePlan $plan, RotaRole $role, TalkType $type, ?int $plannedSpeakerId, ?MediaProcessingLog $recording): array
    {
        $talks = collect($recording->serviceSections ?? [])
            ->filter(fn (ServiceSection $section): bool => $section->publicationTalkType() === $type);
        $speakers = $talks->map(fn (ServiceSection $section): ?array => $section->publicationTalkSpeaker())
            ->filter();
        $recorded = $speakers->pluck('preacher_name')->unique()->implode(', ') ?: null;

        // A talk that was recorded stays a fact, whether or not its speaker is known.
        if ($plan->omits($role)) {
            return $this->row($role->label(), 'None this morning', $recorded ?? ($talks->isEmpty() ? null : 'There is a recording'), true);
        }

        $settled = $plan->settledPerson($role);

        return $this->roleRow(
            $plan,
            $role,
            $recorded,
            $settled !== null && ! $speakers->contains(
                fn (array $speaker): bool => $this->samePerson($settled, $plannedSpeakerId, $speaker['preacher_name'], $speaker['preacher_id']),
            ),
        );
    }

    private function plannedCommunion(RotaServicePlan $plan, bool $recorded): ?string
    {
        if (! $plan->communion) {
            return $recorded ? 'No' : null;
        }

        $people = array_filter(array_map(
            function (RotaRole $role) use ($plan): ?string {
                $person = $plan->duty($role)->label();

                return match (true) {
                    ! $plan->needsCover($role) => $person === null ? null : "{$role->label()}: {$person}",
                    $person === null => "{$role->label()}: needs cover",
                    default => "{$role->label()}: {$person} (needs cover)",
                };
            },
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
    private function roleRow(RotaServicePlan $plan, RotaRole $role, ?string $recorded = null, bool $disagrees = false): array
    {
        return $this->row($role->label(), $plan->planned($role) ?? $plan->duty($role)->label(), $recorded, $disagrees, $plan->needsCover($role));
    }

    /** @return PlannedRow */
    private function row(string $label, ?string $planned, ?string $recorded = null, bool $disagrees = false, bool $needsCover = false): array
    {
        return [
            'label' => $label,
            'planned' => $planned,
            'recorded' => $recorded,
            'differs' => $planned !== null && $recorded !== null && $disagrees,
            'needs_cover' => $needsCover,
        ];
    }
}
