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

    public ?string $leader = null;

    public ?int $preacherId = null;

    /** A visitor's name, kept as text. Typing one never creates a preacher. */
    public ?string $visitingPreacher = null;

    public ?string $passage = null;

    public ?string $reader = null;

    public ?string $childrensTalkSpeaker = null;

    public ?string $childrensTalkSubject = null;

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
            'leader' => $plan->leader,
            'preacherId' => $plan->preacher_id,
            'visitingPreacher' => $plan->preacher_id === null ? $plan->preacher_name : null,
            'passage' => $plan->passage,
            'reader' => $plan->reader,
            'childrensTalkSpeaker' => $plan->childrens_talk_speaker,
            'childrensTalkSubject' => $plan->childrens_talk_subject,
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

        return [
            'leader' => $text,
            'preacherId' => ['nullable', 'integer', 'exists:preachers,id'],
            'visitingPreacher' => $text,
            'passage' => [...$text, function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && $this->normalisedPassage((string) $value) === null) {
                    $fail('Enter a Bible reference, such as John 3:16-21, or leave this blank.');
                }
            }],
            'reader' => $text,
            'childrensTalkSpeaker' => $text,
            'childrensTalkSubject' => $text,
            'missionSpeaker' => $text,
            'missionPartner' => $text,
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
            'visitingPreacher' => 'visiting preacher',
            'childrensTalkSpeaker' => 'children’s talk speaker',
            'childrensTalkSubject' => 'children’s talk subject',
            'missionSpeaker' => 'mission speaker',
            'missionPartner' => 'mission partner',
            'prayerTopics' => 'prayer topics',
            'communionLeader' => 'name for leading communion',
            'communionPrayer' => 'name for praying at communion',
            'communionDistribution' => 'names for distributing communion',
            'notHeldReason' => 'reason',
        ];
    }

    /**
     * The checked values, as the plan stores them. A slot this service doesn't have is left blank.
     *
     * @return array<string, mixed>
     */
    public function validatedAttributes(): array
    {
        $this->validate();

        $service = SermonService::from($this->service);
        $isMorning = $service === SermonService::Morning;
        $preacher = $this->preacherId === null ? null : Preacher::query()->find($this->preacherId);

        return [
            'leader' => $this->text($this->leader),
            'preacher_id' => $preacher?->id,
            'preacher_name' => $preacher->name ?? $this->text($this->visitingPreacher),
            'passage' => $this->normalisedPassage((string) $this->passage),
            'reader' => $this->text($this->reader),
            'childrens_talk_speaker' => $isMorning ? $this->text($this->childrensTalkSpeaker) : null,
            'childrens_talk_subject' => $isMorning ? $this->text($this->childrensTalkSubject) : null,
            'mission_speaker' => $isMorning ? $this->text($this->missionSpeaker) : null,
            'mission_partner' => $isMorning ? $this->text($this->missionPartner) : null,
            'prayer_topics' => $isMorning ? null : $this->text($this->prayerTopics),
            'communion' => $this->communion,
            'communion_leader' => $this->communion ? $this->text($this->communionLeader) : null,
            'communion_prayer' => $this->communion ? $this->text($this->communionPrayer) : null,
            'communion_distribution' => $this->communion ? $this->text($this->communionDistribution) : null,
            // In the enum's order, so ticking the same boxes in another order is no change.
            'needs_cover' => array_values(array_intersect(array_column(RotaRole::at($service, $this->communion), 'value'), $this->needsCover)),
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
