<?php

declare(strict_types=1);

namespace App\Livewire\Forms;

use App\Enums\RotaRole;
use App\Models\Preacher;
use App\Models\RotaServicePlan;
use App\Services\Scripture\ScriptureReferenceResolver;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class RotaServiceFormData extends Form
{
    public ?string $leader = null;

    public ?int $preacherId = null;

    /** A visitor's name, kept as text. Typing one never creates a preacher. */
    public ?string $visitingPreacher = null;

    public ?string $passage = null;

    public ?string $reader = null;

    public ?string $childrensTalkSpeaker = null;

    public ?string $childrensTalkSubject = null;

    public bool $communion = false;

    /** @var array<int, string> */
    public array $needsCover = [];

    public bool $notHeldHere = false;

    public ?string $notHeldReason = null;

    public function setPlan(RotaServicePlan $plan): void
    {
        $this->fill([
            'leader' => $plan->leader,
            'preacherId' => $plan->preacher_id,
            'visitingPreacher' => $plan->preacher_id === null ? $plan->preacher_name : null,
            'passage' => $plan->passage,
            'reader' => $plan->reader,
            'childrensTalkSpeaker' => $plan->childrens_talk_speaker,
            'childrensTalkSubject' => $plan->childrens_talk_subject,
            'communion' => $plan->communion,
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
            'communion' => ['boolean'],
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
            'notHeldReason' => 'reason',
        ];
    }

    /**
     * The checked values, as the plan stores them.
     *
     * @return array<string, mixed>
     */
    public function validatedAttributes(): array
    {
        $this->validate();

        $preacher = $this->preacherId === null ? null : Preacher::query()->find($this->preacherId);

        return [
            'leader' => $this->text($this->leader),
            'preacher_id' => $preacher?->id,
            'preacher_name' => $preacher->name ?? $this->text($this->visitingPreacher),
            'passage' => $this->normalisedPassage((string) $this->passage),
            'reader' => $this->text($this->reader),
            'childrens_talk_speaker' => $this->text($this->childrensTalkSpeaker),
            'childrens_talk_subject' => $this->text($this->childrensTalkSubject),
            'communion' => $this->communion,
            // In the enum's order, so ticking the same boxes in another order is no change.
            'needs_cover' => array_values(array_intersect(RotaRole::values(), $this->needsCover)),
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
