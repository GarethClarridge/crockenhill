<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SpeakerNameMentionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A source document naming someone in a speaking role at a service (W12 step 3, P9).
 *
 * Evidence only: it never assigns a preacher. `resolution` says how `spoken_name` matched
 * the preacher list, and an unmatched name is kept as said rather than guessed.
 *
 * @property int $id
 * @property int $speaker_name_extraction_id
 * @property ?Carbon $target_date
 * @property ?string $target_service
 * @property string $service_reference
 * @property string $role
 * @property string $spoken_name
 * @property ?string $organisation
 * @property string $quote
 * @property ?float $cue_start
 * @property string $resolution
 * @property ?int $preacher_id
 * @property list<int>|null $candidate_preacher_ids
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class SpeakerNameMention extends Model
{
    /** @use HasFactory<SpeakerNameMentionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'speaker_name_extraction_id',
        'target_date',
        'target_service',
        'service_reference',
        'role',
        'spoken_name',
        'organisation',
        'quote',
        'cue_start',
        'resolution',
        'preacher_id',
        'candidate_preacher_ids',
    ];

    protected function casts(): array
    {
        return [
            'speaker_name_extraction_id' => 'integer',
            'target_date' => 'date',
            'cue_start' => 'float',
            'preacher_id' => 'integer',
            'candidate_preacher_ids' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SpeakerNameExtraction, $this>
     */
    public function extraction(): BelongsTo
    {
        return $this->belongsTo(SpeakerNameExtraction::class, 'speaker_name_extraction_id');
    }

    /**
     * @return BelongsTo<Preacher, $this>
     */
    public function preacher(): BelongsTo
    {
        return $this->belongsTo(Preacher::class);
    }
}
