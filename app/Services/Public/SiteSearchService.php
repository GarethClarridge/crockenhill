<?php

declare(strict_types=1);

namespace App\Services\Public;

use App\Data\SiteSearchResults;
use App\Enums\PageArea;
use App\Models\Page;
use App\Models\Preacher;
use App\Support\SearchTerms;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Finds sermons, pages, preachers and series by the words in them.
 *
 * It knows nothing about who is asking: the caller says whether the members' area is included.
 */
class SiteSearchService
{
    public const int MIN_LENGTH = 2;

    private const int MAX_SERMONS = 5;

    private const int MAX_PAGES = 10;

    private const int MAX_PREACHERS = 5;

    private const int MAX_SERIES = 5;

    public function __construct(
        private readonly SermonRepository $sermonRepository,
        private readonly PreacherListCache $preacherListCache,
    ) {}

    public function search(string $query, bool $includeMembersArea): SiteSearchResults
    {
        $terms = SearchTerms::from($query);

        if (mb_strlen($terms->text()) < self::MIN_LENGTH) {
            return SiteSearchResults::idle();
        }

        $sermons = $this->sermonRepository->publicBrowseQuery(q: $query);

        return new SiteSearchResults(
            searched: true,
            sermonTotal: (clone $sermons)->count(),
            sermons: $sermons->limit(self::MAX_SERMONS)->get(),
            pages: $this->pages($terms, $includeMembersArea),
            preachers: $this->preachers($terms),
            series: $this->series($terms),
        );
    }

    /**
     * Pages with the words in their heading come first, so that the limit never drops them for
     * pages that only mention the words. The page's own text is searched but never returned.
     *
     * @return list<array{name: string, url: string, snippet: string}>
     */
    private function pages(SearchTerms $terms, bool $includeMembersArea): array
    {
        $query = Page::query()
            ->public()
            ->select(['id', 'slug', 'heading', 'area', 'description'])
            ->with('meeting:id,page_id,slug')
            ->unless($includeMembersArea, fn (Builder $pages): Builder => $pages
                ->whereNot('area', PageArea::Members))
            // A community page is shown at its meeting's address, and has none without a meeting.
            ->where(fn (Builder $pages): Builder => $pages
                ->whereNot('area', PageArea::Community)
                ->orWhereColumn('slug', 'area')
                ->orWhereHas('meeting'));

        foreach ($terms->likePatterns() as $pattern) {
            $query->where(fn (Builder $word): Builder => $word
                ->where('heading', 'like', $pattern)
                ->orWhere('description', 'like', $pattern)
                ->orWhere('markdown', 'like', $pattern));
        }

        foreach ($terms->likePatterns() as $pattern) {
            $query->orderByRaw('heading like ? desc', [$pattern]);
        }

        return array_values($query
            ->orderBy('heading')
            ->orderBy('id')
            ->limit(self::MAX_PAGES)
            ->get()
            ->map(fn (Page $page): array => [
                'name' => $page->heading,
                'url' => $this->pageUrl($page),
                'snippet' => trim(strip_tags($page->description ?? '')),
            ])
            ->all());
    }

    private function pageUrl(Page $page): string
    {
        return match (true) {
            $page->slug === $page->area->value => '/'.$page->slug,
            $page->area === PageArea::Community && $page->meeting !== null => route('meetings.show', ['meeting' => $page->meeting->slug], false),
            default => (string) $page->route,
        };
    }

    /**
     * Somebody with no published sermon is left out: their page would be empty, and their name
     * may be known only from a recording that has not been released.
     *
     * @return list<array{name: string, url: string}>
     */
    private function preachers(SearchTerms $terms): array
    {
        return array_values($this->preacherListCache->forPublicList()
            ->filter(fn (Preacher $preacher): bool => $preacher->sermons_count > 0 && $terms->matches($preacher->name))
            ->take(self::MAX_PREACHERS)
            ->map(fn (Preacher $preacher): array => [
                'name' => $preacher->name,
                'url' => route('sermons.preacher', ['preacher' => $preacher->slug], false),
            ])
            ->all());
    }

    /**
     * Two names can share an address, so a series is listed only where its link leads back to it.
     *
     * @return list<array{name: string, url: string}>
     */
    private function series(SearchTerms $terms): array
    {
        $found = [];

        foreach ($this->sermonRepository->getSeriesForDisplay() as $name) {
            if (count($found) === self::MAX_SERIES) {
                break;
            }

            $slug = Str::slug($name);

            if ($slug === '' || ! $terms->matches($name) || $this->sermonRepository->resolveSeriesNameFromSlug($slug) !== $name) {
                continue;
            }

            $found[] = ['name' => $name, 'url' => route('sermons.series.show', ['series' => $slug], false)];
        }

        return $found;
    }
}
