<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SermonPublicationState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'prior_publication_state' => SermonPublicationState::class,
        ];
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
