<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Media\Audio\LoudnessEnvelope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A sermon's loudness envelope, one byte per 100 ms, for telling whether two sermons hold the same
 * audio. See {@see LoudnessEnvelope}.
 *
 * @property int $id
 * @property int $sermon_id
 * @property int $version
 * @property string $audio_sha256
 * @property int $seconds
 * @property string $envelope
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SermonAudioFingerprint extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['sermon_id', 'version', 'audio_sha256', 'seconds', 'envelope'];

    protected function casts(): array
    {
        return [
            'sermon_id' => 'integer',
            'version' => 'integer',
            'seconds' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Sermon, $this>
     */
    public function sermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class);
    }
}
