<?php

declare(strict_types=1);

namespace App\Livewire\Forms;

use App\Data\PlannedServiceItem;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Models\RotaServiceOrder;
use App\Models\Sermon;
use App\Models\Song;
use App\Support\SermonPointsText;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Form;

class RotaServiceOrderFormData extends Form
{
    /**
     * In order, each under a key of its own, so a box on the page keeps its item when they are moved.
     *
     * @var array<string, array{section_type: string, role: string|null, title: string|null, song_id: int|null}>
     */
    public array $items = [];

    /** One point on each line, with a dash before each sub-point. */
    public string $points = '';

    /** What is saved, or the usual order when nothing is. */
    public function setOrder(RotaServiceOrder $order): void
    {
        $this->items = [];
        $this->points = SermonPointsText::write($order->sermon_points ?? []);

        foreach ($order->items ?? RotaServiceOrder::usualItems($order->plan) as $item) {
            $this->addItem($item);
        }
    }

    /** Puts a new item before another, or at the end, and gives its key. */
    public function addItem(PlannedServiceItem $item, string $beforeKey = ''): string
    {
        // A letter first, as a key of digits alone would be sorted by the browser.
        $key = 'i'.Str::lower(Str::random(10));
        $place = $this->placeOf($beforeKey) ?? count($this->items);
        $this->items = [
            ...array_slice($this->items, 0, $place),
            $key => $item->toArray(),
            ...array_slice($this->items, $place),
        ];

        return $key;
    }

    /** Takes an item out, and gives the key of the one now in its place, or the last. */
    public function removeItem(string $key): ?string
    {
        $place = $this->placeOf($key);
        unset($this->items[$key]);

        return array_keys($this->items)[$place] ?? array_key_last($this->items);
    }

    /** @return bool Whether it had anywhere to go */
    public function moveItem(string $key, int $by): bool
    {
        $keys = array_keys($this->items);
        $from = $this->placeOf($key);
        $to = $from === null ? -1 : $from + $by;

        if ($from === null || ! array_key_exists($to, $keys)) {
            return false;
        }

        [$keys[$from], $keys[$to]] = [$keys[$to], $keys[$from]];
        $items = [];

        foreach ($keys as $moved) {
            $items[$moved] = $this->items[$moved];
        }

        $this->items = $items;

        return true;
    }

    public function chooseSong(string $key, ?Song $song): void
    {
        if (array_key_exists($key, $this->items)) {
            $this->items[$key]['title'] = $song?->title;
            $this->items[$key]['song_id'] = $song?->id;
        }
    }

    /**
     * What is typed in is not a chosen song, even over the title of one that has left the site. The last
     * of the typing can also arrive just after its item was removed, and must not bring part of it back.
     */
    public function titleTyped(string $key): void
    {
        if (PlannedServiceItem::fromArray($this->items[$key] ?? null) === null) {
            unset($this->items[$key]);
        } else {
            $this->items[$key]['song_id'] = null;
        }
    }

    /** Counted from 0. */
    public function placeOf(string $key): ?int
    {
        $place = array_search($key, array_keys($this->items), true);

        return is_int($place) ? $place : null;
    }

    /** @return array<string, PlannedServiceItem> What is on the page */
    public function plannedItems(): array
    {
        return array_filter(array_map(PlannedServiceItem::fromArray(...), $this->items));
    }

    public function differsFrom(RotaServiceOrder $order): bool
    {
        return array_values($this->plannedItems()) != $order->items
            || SermonPointsText::parse($this->points) !== ($order->sermon_points ?? []);
    }

    /**
     * The checked values, as the order stores them.
     *
     * @return array{items: list<PlannedServiceItem>, sermon_points: list<string|array{point: string, sub_points: list<string>}>|null}
     */
    public function validatedAttributes(): array
    {
        $this->validate();

        return [
            'items' => array_values($this->plannedItems()),
            'sermon_points' => SermonPointsText::parse($this->points) ?: null,
        ];
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'items' => ['required', 'array', 'max:60'],
            'items.*' => ['array:section_type,role,title,song_id'],
            'items.*.section_type' => ['required', Rule::enum(ServiceSectionType::class)],
            'items.*.role' => ['nullable', Rule::enum(RotaRole::class)],
            'items.*.title' => ['nullable', 'string', 'max:255'],
            ...array_map(static fn (): array => ['required', 'string', 'max:255'], $this->titlesNeeded()),
            'items.*.song_id' => ['nullable', 'integer', 'min:1'],
            'points' => ['string', 'max:20000', static function (string $attribute, mixed $value, Closure $fail): void {
                $rules = Arr::only(Sermon::validationRules(), ['points', 'points.*', 'points.*.point', 'points.*.sub_points', 'points.*.sub_points.*']);

                if (Validator::make(['points' => SermonPointsText::parse((string) $value)], $rules)->fails()) {
                    $fail('Use up to 255 characters for each point, 100 points, and 50 sub-points under each.');
                }
            }],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'items.required' => 'Add at least one item.',
            ...array_map(static fn (PlannedServiceItem $item): string => $item->type === ServiceSectionType::BibleReading ? 'Enter the passage.' : 'Say what this is.', $this->titlesNeeded('.required')),
        ];
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        return ['items' => 'order of service', 'items.*.title' => 'words', 'points' => 'sermon points'];
    }

    /** @return array<string, PlannedServiceItem> The items that must have words, by the name of their box */
    private function titlesNeeded(string $rule = ''): array
    {
        $needed = [];

        foreach ($this->plannedItems() as $key => $item) {
            if ($item->needsTitle()) {
                $needed["items.{$key}.title{$rule}"] = $item;
            }
        }

        return $needed;
    }
}
