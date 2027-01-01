<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RotaEntry;
use App\Data\PlannedServiceItem;
use App\Data\PlannedServiceItemsCast;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Support\SermonPointsText;
use Database\Factories\RotaServiceOrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The order of service and sermon points planned for one service on the rota (#1587).
 *
 * A plan, not a record: for admins only, it never reaches a public or members' page, and saving it
 * creates no {@see ChurchService}. Who does what, the passage and the titles stay on the rota.
 *
 * @property int $id
 * @property int $rota_service_plan_id
 * @property list<PlannedServiceItem>|null $items Null until it is first saved
 * @property list<string|array{point: string, sub_points: list<string>}>|null $sermon_points As {@see Sermon::$points}
 * @property int $version 0 until it is first saved
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read RotaServicePlan $plan
 */
class RotaServiceOrder extends Model implements RotaEntry
{
    /** @use HasFactory<RotaServiceOrderFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 0];

    /** @var list<string> */
    protected $fillable = [
        'rota_service_plan_id',
        'items',
        'sermon_points',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_service_plan_id' => 'integer',
            'items' => PlannedServiceItemsCast::class,
            'sermon_points' => 'array',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<RotaServicePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(RotaServicePlan::class, 'rota_service_plan_id');
    }

    /** What is saved for a service, or an unsaved one with nothing in it yet. */
    public static function forPlan(RotaServicePlan $plan): self
    {
        $order = self::query()->whereBelongsTo($plan, 'plan')->first()
            ?? new self(['rota_service_plan_id' => $plan->id]);

        return $order->setRelation('plan', $plan);
    }

    /**
     * The usual order for a service, to start planning from, with a part for each thing the rota has.
     *
     * @return list<PlannedServiceItem>
     */
    public static function usualItems(RotaServicePlan $plan): array
    {
        $song = PlannedServiceItem::typed(ServiceSectionType::Song);
        $items = [
            PlannedServiceItem::typed(ServiceSectionType::Welcome),
            $plan->isMorning() ? PlannedServiceItem::typed(ServiceSectionType::Notices) : null,
            $song,
            PlannedServiceItem::typed(ServiceSectionType::Prayer),
            ...($plan->isMorning() ? [
                PlannedServiceItem::fromRota(RotaRole::ChildrensTalk),
                $song,
                PlannedServiceItem::fromRota(RotaRole::Mission),
            ] : []),
            PlannedServiceItem::fromRota(RotaRole::Reader),
            $song,
            PlannedServiceItem::fromRota(RotaRole::Preacher),
            PlannedServiceItem::fromRota(RotaRole::CommunionLeader),
            $song,
        ];

        return array_values(array_filter($items, static fn (?PlannedServiceItem $item): bool => $item?->isOn($plan) === true));
    }

    public function isSaved(): bool
    {
        return $this->version > 0;
    }

    /**
     * The chosen songs still on the site, by id. One that has since been removed leaves its title behind.
     *
     * @return Collection<int, Song>
     */
    public function songs(): Collection
    {
        $ids = array_filter(array_map(static fn (PlannedServiceItem $item): ?int => $item->songId, $this->items ?? []));

        return $ids === [] ? new Collection : Song::query()->findMany($ids)->keyBy('id')->toBase();
    }

    public function summary(): array
    {
        $songs = $this->songs();
        $items = array_map(static function (PlannedServiceItem $item) use ($songs): string {
            $song = $songs->get($item->songId ?? 0);
            $words = match (true) {
                $item->isSongToChoose() => 'to be chosen',
                $song !== null => $song->nameWithPraiseNumber(),
                $item->type === ServiceSectionType::Song => "{$item->title} (typed in)",
                default => $item->title,
            };

            return implode(': ', array_filter([$item->label(), $words]));
        }, $this->items ?? []);
        $points = SermonPointsText::write($this->sermon_points ?? []);

        return [
            'Order of service' => $items === [] ? null : implode('; ', $items),
            'Sermon points' => $points === '' ? null : str_replace("\n", '; ', $points),
        ];
    }

    public function meaningsOfBlank(): array
    {
        return [];
    }

    /** In the service's own history, beside changes to who does what. */
    public function changeKeys(): array
    {
        return $this->plan->changeKeys();
    }
}
