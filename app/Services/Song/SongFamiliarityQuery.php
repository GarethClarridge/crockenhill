<?php

declare(strict_types=1);

namespace App\Services\Song;

use App\Enums\SongFamiliarity;
use App\Models\Song;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Rates songs from their recorded uses up to and including today, so planned services do not count.
 * An admin planning aid: it reads evidence the public pages may not show yet.
 */
class SongFamiliarityQuery
{
    public function __construct(
        private SongUsageQuery $songUsageQuery,
    ) {}

    /**
     * Adds the two counts SongFamiliarity::fromCounts() needs, as `recent_uses` and `known_uses`.
     *
     * @param  Builder<Song>  $songs
     * @return Builder<Song>
     */
    public function addCounts(Builder $songs): Builder
    {
        return $songs
            ->selectSub($this->correlatedCount(SongFamiliarity::familiarWithinYears()), 'recent_uses')
            ->selectSub($this->correlatedCount(SongFamiliarity::knownWithinYears()), 'known_uses');
    }

    /**
     * Compares the counts in WHERE rather than HAVING, because the paginator's count query drops
     * the select list. The conditions mirror SongFamiliarity::fromCounts().
     *
     * @param  Builder<Song>  $songs
     * @return Builder<Song>
     */
    public function whereFamiliarity(Builder $songs, SongFamiliarity $familiarity): Builder
    {
        $minimum = SongFamiliarity::familiarMinOccurrences();
        $recentYears = SongFamiliarity::familiarWithinYears();
        $knownYears = SongFamiliarity::knownWithinYears();

        return match ($familiarity) {
            SongFamiliarity::Familiar => $this->whereUses($songs, $recentYears, '>=', $minimum),
            SongFamiliarity::Occasional => $this->whereUses(
                $this->whereUses($songs, $recentYears, '<', $minimum), $knownYears, '>', 0
            ),
            SongFamiliarity::NoRecordedUse => $this->whereUses(
                $this->whereUses($songs, $recentYears, '<', $minimum), $knownYears, '=', 0
            ),
        };
    }

    public function forSong(Song $song): SongFamiliarity
    {
        $uses = fn (int $years): int => $this->usesWithin($years)
            ->where('song_id', $song->id)
            ->distinct()
            ->count('service_identity');

        return SongFamiliarity::fromCounts(
            $uses(SongFamiliarity::familiarWithinYears()),
            $uses(SongFamiliarity::knownWithinYears()),
        );
    }

    /**
     * @param  Builder<Song>  $songs
     * @param  '<'|'='|'>'|'>='  $operator
     * @return Builder<Song>
     */
    private function whereUses(Builder $songs, int $years, string $operator, int $uses): Builder
    {
        return $songs->where($this->correlatedCount($years), $operator, $uses);
    }

    /** @return Closure(QueryBuilder): QueryBuilder */
    private function correlatedCount(int $years): Closure
    {
        return fn (QueryBuilder $query): QueryBuilder => $query
            ->fromSub($this->usesWithin($years), 'recorded_uses')
            ->whereColumn('recorded_uses.song_id', 'songs.id')
            ->selectRaw('COUNT(DISTINCT recorded_uses.service_identity)');
    }

    private function usesWithin(int $years): QueryBuilder
    {
        return $this->songUsageQuery->occurrences(publicOnly: false)
            ->whereBetween('used_on', [
                today()->subYearsNoOverflow($years)->toDateString(),
                today()->toDateString(),
            ]);
    }
}
