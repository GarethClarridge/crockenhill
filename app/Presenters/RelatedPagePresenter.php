<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Models\CalendarEvent;
use App\Models\Page;
use App\Services\Public\PageListCache;
use App\Support\ChristmasEvents;
use Illuminate\Support\Collection;

class RelatedPagePresenter
{
    /**
     * Policy pages whose slugs do not end in "-policy".
     *
     * @var list<string>
     */
    private const array POLICY_SLUGS = [
        'policies',
        'privacy-notice',
        'data-protection-complaints-process',
    ];

    /**
     * Pages offered to visitors only while they have a date still to come.
     *
     * @var list<string>
     */
    private const array SEASONAL_SLUGS = [
        'buzz-club',
        'carols-in-the-chequers',
    ];

    /**
     * The pages a visitor is most likely to want next, in order. Pages not named follow by slug.
     *
     * @var array<string, list<string>>
     */
    private const array VISITOR_ORDER = [
        'church' => [
            'find-us',
            'what-we-believe',
            'pastor',
            'leadership',
            'statement-of-faith',
            'history',
        ],
        'community' => [
            'sunday-mornings',
            'coffee-cup',
            'bible-study',
            'baby-talk',
            'family-talk',
            'sunday-evenings',
            'christianity-explored',
        ],
    ];

    public function __construct(
        private readonly PageListCache $pageListCache,
        private readonly PageCardPresenter $pageCardPresenter,
    ) {}

    /**
     * @param  list<string>  $extraExcludedSlugs
     * @return Collection<int, array{area: string, description: string|null, heading: string, image_url: string, slug: string, url: string}>
     */
    public function ordered(
        string $linkArea,
        ?string $slugToExclude,
        ?string $secondSlugToExclude,
        bool $excludeAdminPages = false,
        array $extraExcludedSlugs = [],
    ): Collection {
        return $this->presentCollection($this->filteredLinks(
            linkArea: $linkArea,
            slugToExclude: $slugToExclude,
            secondSlugToExclude: $secondSlugToExclude,
            excludeAdminPages: $excludeAdminPages,
            extraExcludedSlugs: $extraExcludedSlugs,
        )->sortBy('slug')->values());
    }

    /**
     * Related pages for someone who is not signed in to the members area: the same answer every
     * time, without admin pages, policies or seasonal pages that are over.
     *
     * @return Collection<int, array{area: string, description: string|null, heading: string, image_url: string, slug: string, url: string}>
     */
    public function forVisitors(string $area, ?string $currentSlug = null, ?int $limit = 5): Collection
    {
        $pages = $this->filteredLinks(
            linkArea: $area,
            slugToExclude: $currentSlug,
            secondSlugToExclude: null,
            excludeAdminPages: true,
            extraExcludedSlugs: self::POLICY_SLUGS,
        )->reject(fn (Page $page): bool => str_ends_with($page->slug, '-policy'));

        $pages = $this->withoutFinishedSeasonalPages($pages);

        $preferred = array_flip(self::VISITOR_ORDER[$area] ?? []);
        $pages = $pages->sortBy(
            fn (Page $page): array => [$preferred[$page->slug] ?? count($preferred), $page->slug],
        );

        return $this->presentCollection($limit === null ? $pages : $pages->take($limit));
    }

    /**
     * @param  list<string>  $extraExcludedSlugs
     * @return Collection<int, array{area: string, description: string|null, heading: string, image_url: string, slug: string, url: string}>
     */
    public function random(
        string $linkArea,
        ?string $slugToExclude,
        ?string $secondSlugToExclude,
        bool $excludeAdminPages = false,
        array $extraExcludedSlugs = [],
        int $limit = 5,
    ): Collection {
        return $this->presentCollection($this->filteredLinks(
            linkArea: $linkArea,
            slugToExclude: $slugToExclude,
            secondSlugToExclude: $secondSlugToExclude,
            excludeAdminPages: $excludeAdminPages,
            extraExcludedSlugs: $extraExcludedSlugs,
        )->shuffle()->take($limit));
    }

    /**
     * @param  list<string>  $extraExcludedSlugs
     * @return Collection<int, Page>
     */
    private function filteredLinks(
        string $linkArea,
        ?string $slugToExclude,
        ?string $secondSlugToExclude,
        bool $excludeAdminPages,
        array $extraExcludedSlugs,
    ): Collection {
        if ($linkArea === '') {
            return new Collection;
        }

        return $this->pageListCache->getAllLinksForArea($linkArea)
            ->filter(function (Page $page) use ($slugToExclude, $secondSlugToExclude, $excludeAdminPages, $extraExcludedSlugs): bool {
                if ($slugToExclude !== null && $page->slug === $slugToExclude) {
                    return false;
                }

                if ($secondSlugToExclude !== null && $page->slug === $secondSlugToExclude) {
                    return false;
                }

                if ($excludeAdminPages && $page->isAdminOnly()) {
                    return false;
                }

                return ! in_array($page->slug, $extraExcludedSlugs, true);
            });
    }

    /**
     * Applied after the cached page list is read, so that a date passing takes effect at once.
     *
     * @param  Collection<int, Page>  $pages
     * @return Collection<int, Page>
     */
    private function withoutFinishedSeasonalPages(Collection $pages): Collection
    {
        $seasonal = $pages->pluck('slug')->intersect(self::SEASONAL_SLUGS);

        if ($seasonal->isEmpty()) {
            return $pages;
        }

        $dated = CalendarEvent::query()
            ->upcoming()
            ->confirmed()
            ->whereIn('meeting_slug', $seasonal->values()->all())
            ->pluck('meeting_slug')
            ->merge(array_column(ChristmasEvents::upcoming(), 'meeting'));

        return $pages->reject(fn (Page $page): bool => $seasonal->containsStrict($page->slug)
            && ! $dated->containsStrict($page->slug));
    }

    /**
     * @param  Collection<int, Page>  $pages
     * @return Collection<int, array{area: string, description: string|null, heading: string, image_url: string, slug: string, url: string}>
     */
    private function presentCollection(Collection $pages): Collection
    {
        return $this->pageCardPresenter->presentCollection($pages);
    }
}
