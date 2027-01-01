<?php

declare(strict_types=1);

namespace App\Livewire\Forms;

use App\Data\RotaDateRange;
use App\Data\RotaSeriesRequest;
use App\Data\RotaSeriesSchedule;
use App\Enums\RotaMaterial;
use App\Enums\SermonService;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Services\Scripture\ScriptureReferenceResolver;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Form;

/** What an admin asks for when planning a series on the rota. */
class RotaSeriesFormData extends Form
{
    /** New titles, typed or pasted. */
    public const string NEW = 'new';

    /** Talks or sermons already on the rota. */
    public const string LINKED = 'linked';

    private const int MOST_ITEMS = 200;

    public string $material = 'childrens_talk';

    public string $service = 'morning';

    public string $source = self::NEW;

    public string $name = '';

    public string $firstSunday = '';

    /** One on each line. */
    public string $titles = '';

    /** For sermons: one on each line, in the same order as the titles. A blank line is a sermon with none. */
    public string $passages = '';

    /** @var array<int, string> Services to link, by ID */
    public array $chosen = [];

    public function material(): RotaMaterial
    {
        return RotaMaterial::tryFrom($this->material) ?? RotaMaterial::ChildrensTalk;
    }

    /** A children's talk is always in the morning, whatever was chosen for a sermon before. */
    public function service(): SermonService
    {
        $services = $this->material()->services();
        $chosen = SermonService::tryFrom($this->service);

        return in_array($chosen, $services, true) ? $chosen : $services[0];
    }

    /** @return list<string> The coming Sundays with this service on the rota, as Y-m-d */
    public function sundays(): array
    {
        return array_values(RotaSeriesRequest::comingPlans($this->service())
            ->map(static fn (RotaServicePlan $plan): string => $plan->sunday->date->toDateString())
            ->all());
    }

    /** @return Collection<int, RotaServicePlan> Coming services that could be linked */
    public function linkable(): Collection
    {
        return RotaSeriesRequest::comingPlans($this->service())
            ->filter(fn (RotaServicePlan $plan): bool => RotaSeriesSchedule::canJoin($plan, $this->material()));
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'material' => [Rule::enum(RotaMaterial::class)],
            'service' => [Rule::enum(SermonService::class)->only(RotaServicePlan::SERVICES)],
            'source' => [Rule::in([self::NEW, self::LINKED])],
            'name' => ['required', 'string', 'max:255'],
            ...($this->source === self::LINKED ? [
                'chosen' => ['required', 'array'],
                'chosen.*' => [Rule::in($this->linkable()->modelKeys())],
            ] : [
                'firstSunday' => ['required', Rule::in($this->sundays())],
                'titles' => ['required', 'string', $this->checkTitles(...)],
                'passages' => ['string', $this->checkPassages(...)],
            ]),
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'name.required' => 'Give the series a name.',
            'firstSunday.required' => 'Choose the first Sunday.',
            'firstSunday.in' => 'Choose a coming Sunday that is on the rota.',
            'titles.required' => 'Enter at least one title.',
            'chosen.required' => 'Choose at least one Sunday.',
            'chosen.*.in' => 'One of these has changed since you chose it. Check the list and choose again.',
        ];
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        return ['name' => 'series name'];
    }

    /**
     * What was asked for, checked.
     *
     * @param  list<string>  $leftOut  Sundays left out in the preview, as Y-m-d
     */
    public function validatedRequest(array $leftOut): RotaSeriesRequest
    {
        $this->validate();

        return $this->request($leftOut);
    }

    /**
     * What was asked for. Only for a form that has been checked and not touched since.
     *
     * @param  list<string>  $leftOut
     */
    public function request(array $leftOut): RotaSeriesRequest
    {
        $isLinked = $this->source === self::LINKED;

        return new RotaSeriesRequest(
            $this->material(),
            $this->service(),
            trim($this->name),
            $isLinked ? RotaDateRange::today() : CarbonImmutable::parse($this->firstSunday, 'UTC'),
            $isLinked ? [] : $this->items(),
            $leftOut,
            $isLinked ? array_values(array_map(intval(...), $this->chosen)) : null,
        );
    }

    /** @return list<RotaSeriesItem> */
    private function items(): array
    {
        $passages = $this->passageLines();

        return array_map(fn (string $title, int $index): RotaSeriesItem => new RotaSeriesItem([
            'material' => $this->material(),
            'position' => $index + 1,
            'title' => $title,
            'passage' => $this->normalised($passages[$index] ?? ''),
        ]), $titles = $this->titleLines(), array_keys($titles));
    }

    private function checkTitles(string $attribute, mixed $value, Closure $fail): void
    {
        $titles = $this->titleLines();

        if ($titles === []) {
            $fail('Enter at least one title.');
        } elseif (count($titles) > self::MOST_ITEMS) {
            $fail('Enter '.self::MOST_ITEMS.' titles or fewer.');
        } elseif ($long = array_find($titles, static fn (string $title): bool => mb_strlen($title) > 255)) {
            $fail('This title is too long: “'.mb_substr($long, 0, 40).'…”');
        }
    }

    private function checkPassages(string $attribute, mixed $value, Closure $fail): void
    {
        $titles = $this->titleLines();
        $passages = $this->passageLines();

        if (count($passages) > count($titles)) {
            $fail('There are more passages than titles.');
        }

        foreach (array_slice($passages, 0, count($titles)) as $index => $passage) {
            if ($passage !== '' && mb_strlen($this->normalised($passage) ?? str_repeat('x', 256)) > 255) {
                $fail("“{$passage}” for “{$titles[$index]}” is not a Bible reference. Enter one such as John 3:16-21, or leave the line blank.");
            }
        }
    }

    /** @return list<string> */
    private function titleLines(): array
    {
        return array_values(array_filter($this->lines($this->titles), static fn (string $line): bool => $line !== ''));
    }

    /** @return list<string> Blank lines count, except at the end. Children's talks have none */
    private function passageLines(): array
    {
        return $this->material() === RotaMaterial::Sermon && trim($this->passages) !== '' ? $this->lines(rtrim($this->passages)) : [];
    }

    /** @return list<string> */
    private function lines(string $text): array
    {
        return array_map(trim(...), preg_split('/\R/', $text) ?: []);
    }

    private function normalised(string $passage): ?string
    {
        return $passage === '' ? null : app(ScriptureReferenceResolver::class)->normalizeAll($passage);
    }
}
