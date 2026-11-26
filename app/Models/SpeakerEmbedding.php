<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SpeakerEmbeddingFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A recording's voice embedding under one encoder version. Holds no name; see the migration.
 *
 * @property int $id
 * @property int|null $sermon_id
 * @property int|null $service_section_id
 * @property string $provider
 * @property string $model_version
 * @property string $audio_sha256
 * @property string $status
 * @property list<float>|null $embedding
 * @property int|null $window_count
 * @property float|null $duration_used
 * @property float|null $audible_share Share of the measured sound that is not silence; null is unmeasured
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SpeakerEmbedding extends Model
{
    /** @use HasFactory<SpeakerEmbeddingFactory> */
    use HasFactory;

    public const string STATUS_EMBEDDED = 'embedded';

    public const string STATUS_INSUFFICIENT_AUDIO = 'insufficient_audio';

    public const string STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sermon_id',
        'service_section_id',
        'provider',
        'model_version',
        'audio_sha256',
        'status',
        'embedding',
        'window_count',
        'duration_used',
        'audible_share',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'sermon_id' => 'integer',
            'service_section_id' => 'integer',
            'window_count' => 'integer',
            'duration_used' => 'float',
            'audible_share' => 'float',
        ];
    }

    /**
     * Stored as JSON, which writes 1.0 as 1; read back as floats so every component compares as one.
     *
     * @return Attribute<list<float>|null, list<float>|null>
     */
    protected function embedding(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?array => $value === null
                ? null
                : array_values(array_map(floatval(...), (array) json_decode($value, true, flags: JSON_THROW_ON_ERROR))),
            set: fn (?array $value): ?string => $value === null ? null : json_encode(array_values($value), JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return BelongsTo<Sermon, $this>
     */
    public function sermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class);
    }

    /**
     * @return BelongsTo<ServiceSection, $this>
     */
    public function serviceSection(): BelongsTo
    {
        return $this->belongsTo(ServiceSection::class);
    }
}
