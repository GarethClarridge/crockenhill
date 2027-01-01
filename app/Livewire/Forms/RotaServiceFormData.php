<?php

declare(strict_types=1);

namespace App\Livewire\Forms;

use App\Enums\RotaRole;
use App\Enums\SermonService;
use App\Models\Preacher;
use App\Models\RotaServicePlan;
use App\Services\Scripture\ScriptureReferenceResolver;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Form;

class RotaServiceFormData extends Form
{
    #[Locked]
    public string $service = '';

    public ?int $leaderId = null;

    /** A name not on the list of preachers, kept as text. Typing one never creates a preacher. */
    public ?string $leader = null;

    public ?int $preacherId = null;

    public ?string $visitingPreacher = null;

    public ?string $sermonSeries = null;

    public ?string $sermonTitle = null;

    public ?string $passage = null;

    public ?string $reader = null;

    /** Off, nothing else about the talk is checked or saved, so what was there before is kept. */
    public bool $hasChildrensTalk = true;

    public ?int $childrensTalkSpeakerId = null;

    public ?string $childrensTalkSpeaker = null;

    public ?string $childrensTalkSeries = null;

    public ?string $childrensTalkTitle = null;

    /** Off works as it does for the children's talk. */
    public bool $hasMissionSlot = true;

    public ?string $missionSpeaker = null;

    public ?string $missionPartner = null;

    public ?string $prayerTopics = null;

    public bool $communion = false;

    public ?string $communionLeader = null;

    public ?string $communionPrayer = null;

    public ?string $communionDistribution = null;

    /** @var array<int, string> */
    public array $needsCover = [];

    public bool $notHeldHere = false;

    public ?string $notHeldReason = null;

    public function setPlan(RotaServicePlan $plan): void
    {
        $this->fill([
            'service' => $plan->service->value,
            'leaderId' => $plan->leader_preacher_id,
            'leader' => $plan->leader_preacher_id === null ? $plan->leader : null,
            'preacherId' => $plan->preacher_id,
            'visitingPreacher' => $plan->preacher_id === null ? $plan->preacher_name : null,
            'sermonSeries' => $plan->sermon_series,
            'sermonTitle' => $plan->sermon_title,
            'passage' => $plan->passage,
            'reader' => $plan->reader,
            'hasChildrensTalk' => $plan->has_childrens_talk,
            'childrensTalkSpeakerId' => $plan->childrens_talk_preacher_id,
            'childrensTalkSpeaker' => $plan->childrens_talk_preacher_id === null ? $plan->childrens_talk_speaker : null,
            'childrensTalkSeries' => $plan->childrens_talk_series,
            'childrensTalkTitle' => $plan->childrens_talk_subject,
            'hasMissionSlot' => $plan->has_mission_slot,
            'missionSpeaker' => $plan->mission_speaker,
            'missionPartner' => $plan->mission_partner,
            'prayerTopics' => $plan->prayer_topics,
            'communion' => $plan->communion,
            'communionLeader' => $plan->communion_leader,
            'communionPrayer' => $plan->communion_prayer,
            'communionDistribution' => $plan->communion_distribution,
            'needsCover' => $plan->needs_cover,
            'notHeldHere' => $plan->not_held_here,
            'notHeldReason' => $plan->not_held_reason,
        ]);
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        $text = ['nullable', 'string', 'max:255'];
        $preacher = ['nullable', 'integer', 'exists:preachers,id'];

        return [
            'leaderId' => $preacher,
            'leader' => $text,
            'preacherId' => $preacher,
            'visitingPreacher' => $text,
            'sermonSeries' => $text,
            'sermonTitle' => $text,
            'passage' => [...$text, function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && $this->normalisedPassage((string) $value) === null) {
                    $fail('Enter a Bible reference, such as John 3:16-21, or leave this blank.');
                }
            }],
            'reader' => $text,
            'hasChildrensTalk' => ['boolean'],
            ...($this->hasChildrensTalk ? [
                'childrensTalkSpeakerId' => $preacher,
                'childrensTalkSpeaker' => $text,
                'childrensTalkSeries' => $text,
                'childrensTalkTitle' => $text,
            ] : []),
            'hasMissionSlot' => ['boolean'],
            ...($this->hasMissionSlot ? [
                'missionSpeaker' => $text,
                'missionPartner' => $text,
            ] : []),
            'prayerTopics' => ['nullable', 'string', 'max:500'],
            'communion' => ['boolean'],
            'communionLeader' => $text,
            'communionPrayer' => $text,
            'communionDistribution' => $text,
            'needsCover' => ['array'],
            'needsCover.*' => [Rule::enum(RotaRole::class)],
            'notHeldHere' => ['boolean'],
            'notHeldReason' => $text,
        ];
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        return [
            'preacherId' => 'preacher',
            'leaderId' => 'leader',
            'visitingPreacher' => 'preacher',
            'sermonSeries' => 'sermon series',
            'sermonTitle' => 'sermon title',
            'childrensTalkSpeakerId' => 'children’s talk speaker',
            'childrensTalkSeries' => 'children’s talk series',
            'childrensTalkSpeaker' => 'children’s talk speaker',
            'childrensTalkTitle' => 'children’s talk title',
            'missionSpeaker' => 'mission slot speaker',
            'missionPartner' => 'partner organisation',
            'prayerTopics' => 'prayer topics',
            'communionLeader' => 'name for leading communion',
            'communionPrayer' => 'name for praying at communion',
            'communionDistribution' => 'names for distributing communion',
            'notHeldReason' => 'reason',
        ];
    }

    /** Whether the form still says what is saved, with nothing typed or ticked since. */
    public function matches(RotaServicePlan $plan): bool
    {
        $saved = new self($this->component, $this->propertyName);
        $saved->setPlan($plan);

        return array_filter($this->all()) == array_filter($saved->all());
    }

    /** The service as typed so far and never saved, to show who does what as usual. */
    public function draft(): RotaServicePlan
    {
        return new RotaServicePlan(['service' => $this->service, ...$this->planAttributes()]);
    }

    /**
     * The checked values, as the plan stores them.
     *
     * @return array<string, mixed>
     */
    public function validatedAttributes(): array
    {
        $this->validate();

        return $this->planAttributes();
    }

    /**
     * What was typed, as the plan stores it. A slot this service never has is left blank, and so is a
     * role left to whoever usually does it. A morning's slot that is switched off is left out, so its
     * saved details stay as they are.
     *
     * @return array<string, mixed>
     */
    private function planAttributes(): array
    {
        $service = SermonService::from($this->service);
        $isMorning = $service === SermonService::Morning;
        $preachers = Preacher::query()->findMany(array_filter([$this->leaderId, $this->preacherId, $this->childrensTalkSpeakerId]));
        $leader = $preachers->find($this->leaderId);
        $preacher = $preachers->find($this->preacherId);
        $hasTalk = $isMorning && $this->hasChildrensTalk;
        $hasMission = $isMorning && $this->hasMissionSlot;
        $talkSpeaker = $hasTalk ? $preachers->find($this->childrensTalkSpeakerId) : null;

        return [
            'leader' => $leader->name ?? $this->text($this->leader),
            'leader_preacher_id' => $leader?->id,
            'preacher_id' => $preacher?->id,
            'preacher_name' => $preacher->name ?? $this->text($this->visitingPreacher),
            'sermon_series' => $this->text($this->sermonSeries),
            'sermon_title' => $this->text($this->sermonTitle),
            'passage' => $this->normalisedPassage((string) $this->passage),
            'reader' => $this->text($this->reader),
            ...($isMorning ? ['has_childrens_talk' => $hasTalk, 'has_mission_slot' => $hasMission] : []),
            ...($hasTalk || ! $isMorning ? [
                'childrens_talk_speaker' => $hasTalk ? ($talkSpeaker->name ?? $this->text($this->childrensTalkSpeaker)) : null,
                'childrens_talk_preacher_id' => $talkSpeaker?->id,
                'childrens_talk_series' => $hasTalk ? $this->text($this->childrensTalkSeries) : null,
                'childrens_talk_subject' => $hasTalk ? $this->text($this->childrensTalkTitle) : null,
            ] : []),
            ...($hasMission || ! $isMorning ? [
                'mission_speaker' => $hasMission ? $this->text($this->missionSpeaker) : null,
                'mission_partner' => $hasMission ? $this->text($this->missionPartner) : null,
            ] : []),
            'prayer_topics' => $isMorning ? null : $this->text($this->prayerTopics),
            'communion' => $this->communion,
            'communion_leader' => $this->communion ? $this->text($this->communionLeader) : null,
            'communion_prayer' => $this->communion ? $this->text($this->communionPrayer) : null,
            'communion_distribution' => $this->communion ? $this->text($this->communionDistribution) : null,
            // In the enum's order, so ticking the same boxes in another order is no change.
            'needs_cover' => array_values(array_intersect(array_column(RotaRole::at($service, $this->communion, $hasTalk, $hasMission), 'value'), array_filter($this->needsCover, is_string(...)))),
            'not_held_here' => $this->notHeldHere,
            'not_held_reason' => $this->notHeldHere ? $this->text($this->notHeldReason) : null,
        ];
    }

    private function normalisedPassage(string $passage): ?string
    {
        return app(ScriptureReferenceResolver::class)->normalizeAll($passage);
    }

    private function text(?string $value): ?string
    {
        return trim((string) $value) ?: null;
    }
}
