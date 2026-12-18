<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SpeakerNameExtractionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One reading of one source document for the names it gives speakers (W12 step 3, P9).
 *
 * The current extraction for a source is the one not superseded; a new input hash or
 * extractor version supersedes it rather than overwriting, so earlier readings stay
 * comparable.
 *
 * @property int $id
 * @property string $source_type `transcript` (a run) or `email` (an inbound email)
 * @property int $source_id
 * @property string $input_hash
 * @property string $extractor_version
 * @property ?Carbon $document_date
 * @property ?string $document_service
 * @property string $status `completed` or `failed`
 * @property int $mention_count
 * @property array<string, mixed>|null $provenance
 * @property ?Carbon $superseded_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class SpeakerNameExtraction extends Model
{
    /** @use HasFactory<SpeakerNameExtractionFactory> */
    use HasFactory;

    public const string SOURCE_TRANSCRIPT = 'transcript';

    public const string SOURCE_EMAIL = 'email';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'source_type',
        'source_id',
        'input_hash',
        'extractor_version',
        'document_date',
        'document_service',
        'status',
        'mention_count',
        'provenance',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'document_date' => 'date',
            'mention_count' => 'integer',
            'provenance' => 'array',
            'superseded_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<SpeakerNameMention, $this>
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(SpeakerNameMention::class);
    }

    /**
     * @param  Builder<SpeakerNameExtraction>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('superseded_at');
    }
}
