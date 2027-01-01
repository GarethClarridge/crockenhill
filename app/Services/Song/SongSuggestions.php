<?php

declare(strict_types=1);

namespace App\Services\Song;

use App\Models\Song;
use App\Traits\EscapesLikeWildcards;
use Illuminate\Support\Collection;

/**
 * Songs on the site that what somebody typed may mean, best first.
 *
 * A raw LIKE over the typed title cannot see past the decoration an order of service
 * carries — "98 Sing to God" and "NIP 'Restore O Lord'" match no row on substring alone,
 * even though SongTitleResolver identifies both outright. So the resolver's answer leads
 * the list, and the LIKE that follows searches its cleaned probe rather than the raw line.
 */
class SongSuggestions
{
    use EscapesLikeWildcards;

    private const int MOST = 5;

    /** Built at most once, and only when there is a title to look up: it loads the whole catalogue. */
    private ?SongTitleResolver $resolver = null;

    /** @return Collection<int, Song> */
    public function for(string $title): Collection
    {
        $this->resolver ??= SongTitleResolver::fromDatabase();

        $resolvedSongId = $this->resolver->resolve($title)?->songId;
        $probe = $this->resolver->searchProbe($title);
        $escapedProbe = $this->escapeLike($probe === '' ? $title : $probe);

        $matches = Song::query()
            ->select(['id', 'title', 'praise_number'])
            ->where(function ($query) use ($escapedProbe): void {
                $query->where('title', 'like', "%{$escapedProbe}%")
                    ->orWhere('alternate_title', 'like', "%{$escapedProbe}%")
                    ->orWhere('canonical_key', 'like', "%{$escapedProbe}%");
            })
            ->when($resolvedSongId !== null, fn ($query) => $query->whereKeyNot($resolvedSongId))
            ->orderBy('title')
            ->limit(self::MOST)
            ->get();

        // Prepended rather than sorted into the LIKE results: the resolver's answer must
        // survive the limit even when the probe matches five other titles alphabetically first.
        $resolved = $resolvedSongId === null ? null : Song::query()->select(['id', 'title', 'praise_number'])->find($resolvedSongId);

        return ($resolved instanceof Song ? $matches->prepend($resolved) : $matches)->take(self::MOST)->values()->toBase();
    }
}
