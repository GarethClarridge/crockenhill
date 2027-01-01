<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RotaEntry;
use App\Enums\SermonService;
use Database\Factories\RotaSundayFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One Sunday on the rota, with the details its services share.
 *
 * @property int $id
 * @property Carbon $date
 * @property string|null $notes
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, RotaServicePlan> $servicePlans
 * @property-read RotaChange|null $latestChange
 */
class RotaSunday extends Model implements RotaEntry
{
    /** @use HasFactory<RotaSundayFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'version' => 1,
    ];

    /** @var list<string> */
    protected $fillable = [
        'date',
        'notes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'version' => 'integer',
        ];
    }

    /** @return HasMany<RotaServicePlan, $this> */
    public function servicePlans(): HasMany
    {
        return $this->hasMany(RotaServicePlan::class);
    }

    public function planFor(SermonService $service): ?RotaServicePlan
    {
        return $this->servicePlans->firstWhere('service', $service);
    }

    /** Whether somebody still has to be found for either service. */
    public function hasGap(): bool
    {
        return $this->servicePlans->contains(fn (RotaServicePlan $plan): bool => $plan->hasGap());
    }

    /**
     * The last change to the Sunday's own details, not to its services or notices.
     *
     * @return HasOne<RotaChange, $this>
     */
    public function latestChange(): HasOne
    {
        return $this->hasOne(RotaChange::class)->ofMany(['id' => 'max'], fn ($query) => $query->whereNull('rota_service_plan_id')->where('is_notice', false));
    }

    public function summary(): array
    {
        return [
            'Notes' => $this->notes,
        ];
    }

    public function meaningsOfBlank(): array
    {
        return [];
    }

    public function changeKeys(): array
    {
        return ['rota_sunday_id' => $this->id, 'rota_service_plan_id' => null, 'is_notice' => false];
    }
}
