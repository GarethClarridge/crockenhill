<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\SaveRotaEntry;
use App\Enums\RotaMaterial;
use Database\Factories\RotaSeriesItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One talk or sermon in a series, and the service it is planned for.
 *
 * Its words are in one place. Once it has a service, that service's own series, title and passage
 * fields are the authority: the rota shows and edits those, and the title and passage here are blank
 * (the database checks this). Without a service, it waits here with its own title and passage.
 *
 * So rewording a service by hand rewords the item. If the edit puts something else there instead, or
 * takes the words away, the item goes back to waiting with the words it had, and nothing else moves.
 * {@see stillOn()} decides which it was, and {@see SaveRotaEntry} acts on it.
 *
 * @property int $id
 * @property int $rota_series_id
 * @property RotaMaterial $material The same as the series'
 * @property int $position Its place in the series. The gaps between numbers mean nothing
 * @property int|null $rota_service_plan_id
 * @property string|null $title Only while it has no service. Use {@see words()}
 * @property string|null $passage Only while it has no service. Use {@see words()}
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read RotaSeries $series
 * @property-read RotaServicePlan|null $plan
 */
class RotaSeriesItem extends Model
{
    /** @use HasFactory<RotaSeriesItemFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'rota_series_id',
        'material',
        'position',
        'rota_service_plan_id',
        'title',
        'passage',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_series_id' => 'integer',
            'material' => RotaMaterial::class,
            'position' => 'integer',
            'rota_service_plan_id' => 'integer',
        ];
    }

    /** @return BelongsTo<RotaSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(RotaSeries::class, 'rota_series_id');
    }

    /** @return BelongsTo<RotaServicePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(RotaServicePlan::class, 'rota_service_plan_id');
    }

    /** @return array{title: string|null, passage: string|null} From the service it is planned for, or its own */
    public function words(): array
    {
        $words = $this->plan?->material($this->material) ?? ['title' => $this->title, 'passage' => $this->passage];

        return ['title' => $words['title'], 'passage' => $words['passage']];
    }

    /** The title and passage on one line. */
    public function label(): string
    {
        return implode(' · ', array_filter($this->words()));
    }

    /**
     * Whether an edited service still has this item, reworded or not, rather than something else.
     *
     * It does while there is a title or passage, and the series, title or passage is as it was. So a
     * corrected title is the same item, and a new title in a new series is not.
     */
    public function stillOn(RotaServicePlan $before, RotaServicePlan $after): bool
    {
        $was = $before->material($this->material);
        $is = $after->material($this->material);

        return ($is['title'] !== null || $is['passage'] !== null)
            && array_intersect_assoc(array_filter($was), array_filter($is)) !== [];
    }
}
