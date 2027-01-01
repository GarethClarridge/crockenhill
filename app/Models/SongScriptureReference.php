<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\ScriptureSpan;
use App\Enums\SongScriptureSource;
use Database\Factories\SongScriptureReferenceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Bible passage linked to a song.
 *
 * @property int $id
 * @property int $song_id
 * @property string $reference
 * @property int $start_verse
 * @property int $end_verse
 * @property SongScriptureSource $source
 * @property float|null $confidence
 * @property-read Song $song
 *
 * @method static SongScriptureReferenceFactory factory(...$parameters)
 * @method static Builder<static> shownToMembers()
 * @method static Builder<static> inChaptersOf(list<ScriptureSpan> $spans)
 *
 * @mixin \Eloquent
 */
class SongScriptureReference extends Model
{
    /** @use HasFactory<SongScriptureReferenceFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'song_id',
        'reference',
        'start_verse',
        'end_verse',
        'source',
        'confidence',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'song_id' => 'integer',
            'start_verse' => 'integer',
            'end_verse' => 'integer',
            'source' => SongScriptureSource::class,
            'confidence' => 'float',
        ];
    }

    /**
     * Links added by hand, and suggestions only once the maintainer has switched them on.
     *
     * @param  Builder<static>  $query
     */
    public function scopeShownToMembers(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where('song_scripture_references.source', SongScriptureSource::Curated->value);

            if (config('songs.scripture.show_suggestions')) {
                $query->orWhere('song_scripture_references.confidence', '>=', (float) config('songs.scripture.minimum_confidence'));
            }
        });
    }

    /**
     * Passages in any chapter the spans touch.
     *
     * @param  Builder<static>  $query
     * @param  list<ScriptureSpan>  $spans
     */
    public function scopeInChaptersOf(Builder $query, array $spans): void
    {
        $query->where(function (Builder $query) use ($spans): void {
            foreach ($spans as $span) {
                $query->orWhere(fn (Builder $query) => $query
                    ->where('song_scripture_references.start_verse', '<=', $span->chapterEnd())
                    ->where('song_scripture_references.end_verse', '>=', $span->chapterStart()));
            }
        });
    }

    /**
     * Each passage once, in Bible order: a suggestion for a passage already added by hand says nothing new.
     *
     * @param  Collection<int, SongScriptureReference>  $references
     * @return Collection<int, SongScriptureReference>
     */
    public static function uniquePassages(Collection $references): Collection
    {
        return $references
            ->sortBy(fn (self $reference): int => $reference->source === SongScriptureSource::Curated ? 0 : 1)
            ->unique(fn (self $reference): string => $reference->start_verse.'-'.$reference->end_verse)
            ->sortBy([['start_verse', 'asc'], ['end_verse', 'asc']])
            ->values();
    }

    /**
     * @return BelongsTo<Song, $this>
     */
    public function song(): BelongsTo
    {
        return $this->belongsTo(Song::class);
    }
}
