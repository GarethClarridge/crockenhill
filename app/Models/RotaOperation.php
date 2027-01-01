<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One saved change to several services at once, such as planning a series (#1603).
 *
 * @property int $id
 * @property string $token Made when the form is opened, so that sending it twice saves it once
 * @property int $rota_series_id
 * @property string $description In plain words, for the history of each service it changed
 * @property int|null $user_id
 * @property string $user_name
 * @property Carbon $created_at
 * @property-read RotaSeries $series
 * @property-read Collection<int, RotaOperationChange> $changes
 */
class RotaOperation extends Model
{
    public const null UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'token',
        'rota_series_id',
        'description',
        'user_id',
        'user_name',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_series_id' => 'integer',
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
}
