<?php

declare(strict_types=1);

namespace App\Services\Public;

use App\Data\ScriptureSpan;
use App\Enums\SongScriptureSource;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Song\SongUsageQuery;
use App\Traits\EscapesLikeWildcards;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

class PublicSongCatalogService
{
    use EscapesLikeWildcards;

    public const RANGE_ALL = 'all';

    public const RANGE_RECENT = 'recent';

    public function __construct(
        private SongUsageQuery $usageQuery,
        private ScriptureReferenceResolver $scriptureResolver,
    ) {}

    /**
     * Build the catalogue query, optionally filtered and ordered by search.
     *
     * When no search is active: full catalogue (all range) or qualifying-only (year range),
     * ordered by usage count → last sung → title.
     *
     * When search is active: all tokens must match somewhere across title, alternate title,
     * authors, CCLI, or lyrics. Results are ordered in two buckets — title/alternate-title
     * matches first, then everything else — each bucket sorted by usage then date then title.
     *
     * When the search is a Bible passage, songs linked to it come first and the word matches follow.
     *
     * @return Builder<Song>
     */
    public function query(string $range = self::RANGE_RECENT, string $search = '', bool $notInPraise = false): Builder
    {
        $normalizedRange = $this->normalizeRange($range);
        $tokens = $this->tokenize($search);

        /**
         * Performance Optimization: Only include the large lyrics_plain column when
         * search tokens are present, as lyrics are only needed for snippet generation.
         * This reduces memory usage and DB I/O for the main catalog listing.
         */
        $columns = ['songs.id', 'songs.slug', 'songs.title', 'songs.alternate_title', 'songs.ccli_number'];
        if ($tokens->isNotEmpty()) {
            $columns[] = 'songs.lyrics_plain';
        }

        $query = Song::query()
            ->select($columns)
            ->with([
                'authors' => fn ($q) => $q->select(['id', 'display_name'])->orderBy('display_name'),
                'books' => fn ($q) => $q->select(['song_books.id', 'song_books.name'])->orderBy('song_books.name'),
            ])
            ->selectSub($this->qualifyingUsageSubquery($normalizedRange)->selectRaw('COUNT(*)'), 'usage_count')
            ->selectSub($this->qualifyingUsageSubquery($normalizedRange)->selectRaw('MAX(used_on)'), 'last_sung_date');

        $this->applyFilters($query, $normalizedRange, $notInPraise);

        $passages = $this->passages($search);

        if ($passages !== []) {
            $query
                ->with(['scriptureReferences' => fn ($q) => $q->shownToMembers()->inChaptersOf($passages)])
                ->where(fn (Builder $q) => $q
                    ->whereHas('scriptureReferences', fn (Builder $links) => $links->shownToMembers()->inChaptersOf($passages))
                    ->orWhere(fn (Builder $words) => $this->applyTokenFilters($words, $tokens)));
            $this->applyPassageOrdering($query, $passages);
            $this->applySearchOrdering($query, $tokens);
        } elseif ($tokens->isNotEmpty()) {
            $this->applyTokenFilters($query, $tokens);
            $this->applySearchOrdering($query, $tokens);
        } else {
            $query
                ->orderByDesc('usage_count')
                ->orderByDesc('last_sung_date')
                ->orderBy('songs.title');
        }

        return $query;
    }

    /**
     * The Bible passages a search names, or [] when it is an ordinary word search.
     *
     * @return list<ScriptureSpan>
     */
    public function passages(string $search): array
    {
        return config('songs.scripture.enabled') ? $this->scriptureResolver->spans($search) : [];
    }

    /**
     * How many songs the same filters leave that are linked to the passages.
     *
     * @param  list<ScriptureSpan>  $passages
     */
    public function countLinkedTo(array $passages, string $range, bool $notInPraise): int
    {
        $query = Song::query()
            ->whereHas('scriptureReferences', fn (Builder $links) => $links->shownToMembers()->inChaptersOf($passages));
        $this->applyFilters($query, $this->normalizeRange($range), $notInPraise);

        return $query->count();
    }

    /**
     * @param  Builder<Song>  $query
     */
    private function applyFilters(Builder $query, string $normalizedRange, bool $notInPraise): void
    {
        if ($normalizedRange === self::RANGE_RECENT) {
            $query->whereExists($this->qualifyingUsageSubquery($normalizedRange)->selectRaw('1'));
        }

        if ($notInPraise) {
            $query->where(fn (Builder $query) => $query
                ->whereNull('songs.praise_number')
                ->orWhere('songs.praise_number', ''));
        }
    }

    /**
     * Links added by hand before suggestions, then links sharing a verse with the search before
     * those only in the same chapter, then the surer suggestion. Songs with no link come last.
     *
     * @param  Builder<Song>  $query
     * @param  list<ScriptureSpan>  $passages
     */
    private function applyPassageOrdering(Builder $query, array $passages): void
    {
        $overlap = implode(' OR ', array_fill(0, count($passages), '(start_verse <= ? AND end_verse >= ?)'));
        $bindings = [SongScriptureSource::Curated->value];
        foreach ($passages as $passage) {
            array_push($bindings, $passage->endVerse, $passage->startVerse);
        }

        // $overlap is a fixed fragment repeated once per passage; every value goes through $bindings.
        $query->selectSub(
            SongScriptureReference::query()
                ->shownToMembers()
                ->inChaptersOf($passages)
                ->whereColumn('song_scripture_references.song_id', 'songs.id')
                ->selectRaw("MIN(IF(source = ?, 0, 20) + IF({$overlap}, 0, 10) - COALESCE(confidence, 0))", $bindings),
            'passage_rank',
        )->orderByRaw('passage_rank IS NULL')->orderBy('passage_rank');
    }

    public function normalizeRange(?string $range): string
    {
        return $range === self::RANGE_RECENT
            ? self::RANGE_RECENT
            : self::RANGE_ALL;
    }

    /**
     * Split a search string into distinct lowercase tokens, stripping empty parts.
     *
     * @return Collection<int, non-empty-string>
     */
    public function tokenize(string $search): Collection
    {
        /** @var list<string> $parts */
        $parts = preg_split('/\s+/', mb_strtolower(trim($search))) ?: [];

        return collect($parts)
            ->filter(fn (string $t): bool => $t !== '')
            ->unique()
            ->values();
    }

    /**
     * Require every token to appear in at least one of: title, alternate title,
     * author display name, CCLI number, or lyrics (fulltext MATCH AGAINST).
     *
     * Each token gets its own grouped WHERE clause so all tokens must be satisfied.
     * Lyrics are matched via MySQL full-text boolean mode to use the fulltext index.
     *
     * @param  Builder<Song>  $query
     * @param  Collection<int, non-empty-string>  $tokens
     */
    private function applyTokenFilters(Builder $query, Collection $tokens): void
    {
        foreach ($tokens as $token) {
            $escaped = $this->escapeLike($token);
            $pattern = "%{$escaped}%";

            // Boolean mode token: prefix with + to require the word, wrap in double-quotes
            // to treat it as a literal phrase rather than a full-text operator.
            $booleanToken = '+"'.str_replace('"', '', $this->comparableText($token)).'"';

            $query->where(function (Builder $q) use ($pattern, $booleanToken): void {
                $q->where('songs.title', 'like', $pattern)
                    ->orWhere('songs.alternate_title', 'like', $pattern)
                    ->orWhere('songs.ccli_number', 'like', $pattern)
                    ->orWhereHas('authors', fn (Builder $a) => $a->where('display_name', 'like', $pattern))
                    ->orWhereRaw('MATCH(songs.lyrics_plain) AGAINST(? IN BOOLEAN MODE)', [$booleanToken]);
            });
        }
    }

    /**
     * Two-bucket ordering: title/alternate-title matches (bucket 0) before all others (bucket 1),
     * then usage count → last sung → title within each bucket.
     *
     * @param  Builder<Song>  $query
     * @param  Collection<int, non-empty-string>  $tokens
     */
    private function applySearchOrdering(Builder $query, Collection $tokens): void
    {
        // Build one LIKE pattern per token for the title-match bucket check.
        // A song goes in bucket 0 if *any* token matches in title or alternate_title.
        $titleConditions = $tokens->map(function (string $token): array {
            return ['pattern' => '%'.$this->escapeLike($token).'%'];
        });

        $caseParts = $titleConditions->map(fn (array $t): string => 'songs.title LIKE ? OR songs.alternate_title LIKE ?')->implode(' OR ');

        $bindings = $titleConditions->flatMap(fn (array $t): array => [$t['pattern'], $t['pattern']])->all();

        // $caseParts is the same literal fragment joined with ' OR ' — no user input is interpolated; user input flows only through $bindings via ? placeholders.
        // @phpstan-ignore-next-line argument.type
        $query->orderByRaw("CASE WHEN ({$caseParts}) THEN 0 ELSE 1 END", $bindings)
            ->orderByDesc('usage_count')
            ->orderByDesc('last_sung_date')
            ->orderBy('songs.title');
    }

    private function qualifyingUsageSubquery(string $range): QueryBuilder
    {
        return $this->usageQuery->occurrences(publicOnly: true)
            ->whereColumn('song_usage_occurrences.song_id', 'songs.id')
            ->when(
                $range === self::RANGE_RECENT,
                fn (QueryBuilder $query): QueryBuilder => $query->where('used_on', '>=', now()->subYears(3)->startOfDay()),
            );
    }
}
