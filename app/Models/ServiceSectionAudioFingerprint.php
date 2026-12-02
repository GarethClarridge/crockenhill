<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Media\Audio\LoudnessEnvelope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A song section's loudness envelope, one byte per 100 ms read from its run's RMS log, for telling
 * whether two song sections play the same recording (register S18). See {@see LoudnessEnvelope::fromRmsLog()}.
 *
 * @property int $id
 * @property int $service_section_id
 * @property int $version
 * @property string|null $rms_log_sha256
 * @property string $rms_log_path
 * @property float $start_time
 * @property float $end_time
 * @property string $envelope
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ServiceSectionAudioFingerprint extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['service_section_id', 'version', 'rms_log_path', 'rms_log_sha256', 'start_time', 'end_time', 'envelope'];

    protected function casts(): array
    {
        return [
            'service_section_id' => 'integer',
            'version' => 'integer',
            'start_time' => 'float',
            'end_time' => 'float',
        ];
    }

    /**
     * @return BelongsTo<ServiceSection, $this>
     */
    public function serviceSection(): BelongsTo
    {
        return $this->belongsTo(ServiceSection::class);
    }
}
