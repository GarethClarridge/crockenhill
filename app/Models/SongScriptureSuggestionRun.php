<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The last time the suggester read a song, and the words it read.
 *
 * @property int $id
 * @property int $song_id
 * @property string $batch_id
 * @property string $lyrics_hash
 * @property string $model
 * @property string $prompt_version
 * @property int $accepted
 * @property int $rejected
 *
 * @mixin \Eloquent
 */
class SongScriptureSuggestionRun extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'song_id',
        'batch_id',
        'lyrics_hash',
        'model',
        'prompt_version',
        'accepted',
        'rejected',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'song_id' => 'integer',
            'accepted' => 'integer',
            'rejected' => 'integer',
        ];
    }
}
