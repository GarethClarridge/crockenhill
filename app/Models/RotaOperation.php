<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RotaOperationKind;
use Database\Factories\RotaOperationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One saved change to several services at once, such as planning a series (#1603) or moving it (#1604).
 *
 * @property int $id
 * @property string $token Made when the form is opened, so that sending it twice saves it once
 * @property RotaOperationKind $kind
 * @property int $rota_series_id The first one, when a service that has two series changes both
 * @property int|null $undoes_id The operation this one put back as it was
 * @property string $description In plain words, for the history of each service it changed
 * @property int|null $user_id
 * @property string $user_name
 * @property Carbon $created_at
 * @property-read RotaSeries $series
 * @property-read RotaOperation|null $undoes
 * @property-read RotaOperation|null $undoneBy
 * @property-read Collection<int, RotaOperationChange> $changes
 */
class RotaOperation extends Model
{
    /** @use HasFactory<RotaOperationFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'token',
        'kind',
        'rota_series_id',
        'undoes_id',
        'description',
        'user_id',
        'user_name',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => RotaOperationKind::class,
            'rota_series_id' => 'integer',
            'undoes_id' => 'integer',
            'user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<RotaSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(RotaSeries::class, 'rota_series_id');
    }

    /** @return HasMany<RotaOperationChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(RotaOperationChange::class);
    }

    /** @return BelongsTo<self, $this> */
    public function undoes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undoes_id');
    }

    /** @return HasOne<self, $this> */
    public function undoneBy(): HasOne
    {
        return $this->hasOne(self::class, 'undoes_id');
    }

    /** The last move of a series that has not been undone, which is the one that can be. */
    public static function lastMoveOf(RotaSeries $series): ?self
    {
        return self::query()
            ->where('kind', RotaOperationKind::Move)
            ->whereDoesntHave('undoneBy')
            ->whereHas('changes', fn (Builder $query) => $query->whereIn('rota_series_item_id', RotaSeriesItem::query()->select('id')->where('rota_series_id', $series->id)))
            ->latest('id')
            ->first();
    }

    /** Who and when, in UK time. */
    public function byline(): string
    {
        return $this->user_name.', '.$this->created_at->copy()->setTimezone('Europe/London')->format('j M Y, H:i');
    }
}
