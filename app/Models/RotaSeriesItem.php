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
 * @property int $position Orders the series. Use {@see RotaSeries::placeOf()} to show it
 * @property string|null $series_name The series as its service had it, only while it has no service
 * @property int|null $rota_service_plan_id
 * @property string|null $title Only while it has no service. Use {@see words()}
 * @property string|null $passage Only while it has no service. Use {@see words()}
 * @property Carbon|null $removed_at When it was taken out of the run. It has no service from then on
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
        'series_name',
        'rota_service_plan_id',
        'title',
        'passage',
        'removed_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_series_id' => 'integer',
            'material' => RotaMaterial::class,
            'position' => 'integer',
            'rota_service_plan_id' => 'integer',
            'removed_at' => 'datetime',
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

    /** @return array{series: string|null, title: string|null, passage: string|null} From the service it is planned for, or its own */
    public function allWords(): array
    {
        return $this->plan?->material($this->material) ?? ['series' => $this->series_name, 'title' => $this->title, 'passage' => $this->passage];
    }

    /** @return array{title: string|null, passage: string|null} The same without the series */
    public function words(): array
    {
        ['title' => $title, 'passage' => $passage] = $this->allWords();

        return ['title' => $title, 'passage' => $passage];
    }

    /**
     * With no service, holding the words a service had.
     *
     * @param  array{series: string|null, title: string|null, passage: string|null}  $words
     * @return array<string, null|string>
     */
    public static function waitingWith(array $words): array
    {
        return ['rota_service_plan_id' => null, 'series_name' => $words['series'], 'title' => $words['title'], 'passage' => $words['passage']];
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

    /**
     * Whether an edited service that {@see stillOn()} accepts may have something else there after all: its
     * title or passage is new, and nothing like the old one. Only a person can tell, so they are asked.
     */
    public function mayBeReplaced(RotaServicePlan $before, RotaServicePlan $after): bool
    {
        $was = $before->material($this->material);
        $is = $after->material($this->material);

        if (! $this->stillOn($before, $after) || ($was['title'] !== null && $was['title'] === $is['title']) || ($was['passage'] !== null && $was['passage'] === $is['passage'])) {
            return false;
        }

        [$was, $is] = array_map(static fn (array $words): string => mb_strtolower($words['title'].' '.$words['passage']), [$was, $is]);
        similar_text($was, $is, $percent);

        return $percent < 70 && array_intersect(self::longWords($was), self::longWords($is)) === [];
    }

    /** @return list<string> Those that say what it is about, not “the” or “and” */
    private static function longWords(string $text): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}]+/u', $text) ?: [], static fn (string $word): bool => mb_strlen($word) > 3));
    }
}
