<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RotaMaterial;
use App\Enums\SermonService;
use Database\Factories\RotaSeriesFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An ordered run of children's talks or sermons in one of the Sunday services (#1603).
 *
 * The run is these rows, never a name. A service that happens to have the same series name is not in
 * it, and two runs may share a name. Speakers and dates belong to the services, not to the run.
 *
 * @property int $id
 * @property RotaMaterial $material
 * @property SermonService $service
 * @property string $name The run's label. Each service keeps its own copy of the series name, which an admin may reword
 * @property list<string> $skipped_dates Sundays somebody chose to leave out (Y-m-d), for later moves to respect
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, RotaSeriesItem> $items In order
 * @property-read int|null $items_count
 */
class RotaSeries extends Model
{
    /** @use HasFactory<RotaSeriesFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'skipped_dates' => '[]',
    ];

    /** @var list<string> */
    protected $fillable = [
        'material',
        'service',
        'name',
        'skipped_dates',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'material' => RotaMaterial::class,
            'service' => SermonService::class,
            'skipped_dates' => 'array',
        ];
    }

    /**
     * Without those taken out of the run, which only its history still knows.
     *
     * @return HasMany<RotaSeriesItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(RotaSeriesItem::class)->whereNull('removed_at')->orderBy('position');
    }

    /** Which one of the run an item is, from 1. Its position can be higher, once others are taken out. */
    public function placeOf(RotaSeriesItem $item): int
    {
        return $this->items->where('position', '<=', $item->position)->count();
    }

    /** What the run is, such as “Children’s talks, morning”, to tell apart two with the same name. */
    public function kind(): string
    {
        return $this->material->label().', '.lcfirst($this->service->label());
    }
}
