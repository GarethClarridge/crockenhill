<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SermonPublicationState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A sermon absorbed into another at release, and where its URLs now lead.
 *
 * @property int $id
 * @property int $from_sermon_id
 * @property int $to_sermon_id
 * @property int $historic_import_operation_id
 * @property string $release_batch_key
 * @property SermonPublicationState $prior_publication_state
 * @property string $reason
 * @property Carbon|null $rolled_back_at when the batch's rollback restored the absorbed sermon; the row is kept so a retry cannot apply it again
 * @property-read Sermon $fromSermon
 * @property-read Sermon $toSermon
 */
class SermonRedirect extends Model
{
    /** The second part of a two-part recording, joined into the first as one service. */
    public const string ReasonAbsorbedPart = 'absorbed_part';

    protected $fillable = [
        'from_sermon_id',
        'to_sermon_id',
        'historic_import_operation_id',
        'release_batch_key',
        'prior_publication_state',
        'reason',
        'rolled_back_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'prior_publication_state' => SermonPublicationState::class,
            'rolled_back_at' => 'datetime',
        ];
    }

    /**
     * The redirects in force: those no rollback has undone.
     *
     * @param  Builder<SermonRedirect>  $query
     * @return Builder<SermonRedirect>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('rolled_back_at');
    }

    /** @return BelongsTo<Sermon, $this> */
    public function fromSermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class, 'from_sermon_id');
    }

    /** @return BelongsTo<Sermon, $this> */
    public function toSermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class, 'to_sermon_id');
    }
}
