<?php

declare(strict_types=1);

namespace App\Livewire\Sermons;

use App\Enums\TalkType;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Presenters\SermonViewPresenter;
use App\Seo\DocumentHead;
use App\Seo\SermonArchiveSeoPresenter;
use App\Seo\SermonItemListPresenter;
use App\Services\Public\PreacherListCache;
use App\Services\Public\SermonRepository;
use App\Services\Sermon\SermonExposurePolicy;
use App\Support\BibleCanon;
use App\Support\SearchTerms;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read Collection<int, string> $enabledBooks
 * @property-read Collection<int, int> $enabledChapters
 * @property-read list<array{id:int, name:string}> $preacherOptions
 * @property-read list<array{id:string, name:string}> $seriesOptions
 * @property-read LengthAwarePaginator<int, Sermon> $sermons
 * @property-read array<int, array<string, mixed>> $presentedSermons
 * @property-read string $seoTitle
 * @property-read string $seoDescription
 * @property-read string $seoCanonical
 */
class BrowseSermons extends Component
{
    use WithPagination;

    #[Url(as: 'type', except: 'sermon')]
    public string $typeFilter = 'sermon';

    #[Url(as: 'book', except: null)]
    public ?string $bookFilter = null;

    #[Url(as: 'chapter', except: null)]
    public ?int $chapterFilter = null;

    #[Url(as: 'preacher', except: null)]
    public ?int $preacherFilter = null;

    #[Url(as: 'series', except: null)]
    public ?string $seriesFilter = null;

    #[Url(as: 'q', except: '')]
    public string $q = '';

    public function mount(BibleCanon $bibleCanon): void
    {
        $this->typeFilter = $this->accessibleType($this->typeFilter)->value;

        // Livewire reads address values as JSON, so it would open "true" as "1". Take the
        // words as they were typed, as the controller does.
        $this->q = SearchTerms::clean(request()->query('q'));

        $normalized = $bibleCanon->normalizeArchiveFilters(
            $this->bookFilter,
            $this->chapterFilter,
            $this->preacherFilter,
            $this->seriesFilter,
        );

        $this->bookFilter = $normalized['book'];
        $this->chapterFilter = $normalized['chapter'];
        $this->preacherFilter = $normalized['preacherId'];
        $this->seriesFilter = $normalized['series'];

        if (! $this->talkType()->isSermon()) {
            $this->resetFilters();
        }
    }

    public function updatedTypeFilter(): void
    {
        $this->typeFilter = $this->accessibleType($this->typeFilter)->value;
        $this->resetFilters();
        $this->resetPage();
    }

    public function selectType(string $type): void
    {
        $this->typeFilter = $type;
        $this->updatedTypeFilter();
    }

    public function talkType(): TalkType
    {
        return TalkType::from($this->typeFilter);
    }

    /**
     * The types this viewer may browse, sermons first.
     *
     * @return list<TalkType>
     */
    public function accessibleTypes(): array
    {
        $exposurePolicy = app(SermonExposurePolicy::class);

        return array_values(array_filter(
            TalkType::cases(),
            fn (TalkType $type): bool => $exposurePolicy->canAccessType($type, auth()->user()),
        ));
    }

    /**
     * An unknown or members-only type falls back to sermons rather than erroring:
     * the controller has already sent a guest opening a members-only URL to login.
     */
    private function accessibleType(string $value): TalkType
    {
        $type = TalkType::tryFrom($value);

        return $type !== null && in_array($type, $this->accessibleTypes(), true) ? $type : TalkType::Sermon;
    }

    public function updatedBookFilter(): void
    {
        $this->chapterFilter = null;
        $this->resetPage();
    }

    public function updatedChapterFilter(): void
    {
        $this->resetPage();
    }

    public function updatedPreacherFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSeriesFilter(): void
    {
        $this->resetPage();
    }

    /**
     * Only the length is held here. Trimming too would take away a space somebody has just
     * typed and run their next word into this one.
     */
    public function updatedQ(): void
    {
        $this->q = SearchTerms::clean($this->q);
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->resetFilters();
        $this->resetPage();
    }

    /**
     * The search and the filters cover sermons only, so another type must never keep one unseen.
     */
    private function resetFilters(): void
    {
        $this->reset(['q', 'bookFilter', 'chapterFilter', 'preacherFilter', 'seriesFilter']);
    }

    public function removeFilter(string $filter): void
    {
        if ($filter === 'q') {
            $this->q = '';
        } elseif ($filter === 'book') {
            $this->bookFilter = null;
            $this->chapterFilter = null;
        } elseif ($filter === 'chapter') {
            $this->chapterFilter = null;
        } elseif ($filter === 'preacher') {
            $this->preacherFilter = null;
        } elseif ($filter === 'series') {
            $this->seriesFilter = null;
        }

        $this->resetPage();
    }

    public function render(BibleCanon $bibleCanon): View
    {
        $preacherOptions = $this->preacherOptions;
        $seriesOptions = $this->seriesOptions;
        $sermons = $this->sermons;

        $this->sendDocumentHead();

        return view('livewire.sermons.browse-sermons', [
            'bookOptions' => $bibleCanon->bookOptions($this->enabledBooks),
            'chapterOptions' => $this->bookFilter === null
                ? []
                : $bibleCanon->chapterOptions($this->bookFilter, $this->enabledChapters),
            'preacherOptions' => $preacherOptions,
            'seriesOptions' => $seriesOptions,
            'activeFilterLabels' => $this->activeFilterLabels($preacherOptions, $seriesOptions),
            'sermons' => $sermons,
            'hasActiveFilters' => $this->hasActiveFilters(),
            'hasFacetFilters' => $this->hasFacetFilters(),
            'hasSearch' => $this->hasSearch(),
            'talkType' => $this->talkType(),
            'typeOptions' => $this->accessibleTypes(),
        ]);
    }

    /**
     * Sent from render(), after the page number is settled, so every way of changing
     * the listing (the browser's Back button included) sends the final state once.
     */
    private function sendDocumentHead(): void
    {
        $this->dispatch(
            DocumentHead::UPDATED_EVENT,
            title: DocumentHead::fullTitle($this->seoTitle),
            description: $this->seoDescription,
            canonical: $this->seoCanonical,
            robots: app(SermonArchiveSeoPresenter::class)->robots($this->talkType(), $this->q),
        );
    }

    public function hasActiveFilters(): bool
    {
        return $this->hasSearch() || $this->hasFacetFilters();
    }

    private function hasSearch(): bool
    {
        return ! SearchTerms::from($this->q)->isEmpty();
    }

    private function hasFacetFilters(): bool
    {
        return $this->bookFilter !== null
            || $this->chapterFilter !== null
            || $this->preacherFilter !== null
            || $this->seriesFilter !== null;
    }

    /**
     * @return Collection<int, string>
     */
    #[Computed]
    public function enabledBooks(): Collection
    {
        return app(SermonRepository::class)->getScriptureBooks(
            preacherId: $this->preacherFilter,
            series: $this->seriesFilter,
        );
    }

    /**
     * @return Collection<int, int>
     */
    #[Computed]
    public function enabledChapters(): Collection
    {
        if ($this->bookFilter === null) {
            return collect();
        }

        return app(SermonRepository::class)->getScriptureChapters(
            book: $this->bookFilter,
            preacherId: $this->preacherFilter,
            series: $this->seriesFilter,
        );
    }

    /**
     * @return list<array{id:int, name:string}>
     */
    #[Computed]
    public function preacherOptions(): array
    {
        return array_values(array_map(
            fn (Preacher $preacher): array => ['id' => $preacher->id, 'name' => $preacher->name],
            app(PreacherListCache::class)->forPublicList()->all()
        ));
    }

    /**
     * @return list<array{id:string, name:string}>
     */
    #[Computed]
    public function seriesOptions(): array
    {
        return array_values(array_map(
            fn (string $series): array => ['id' => $series, 'name' => $series],
            app(SermonRepository::class)->getSeriesForDisplay()
        ));
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function jsonLdData(): array
    {
        return app(SermonItemListPresenter::class)->toItemList(
            $this->sermons->getCollection()
        );
    }

    /**
     * Get presented data for the current page of sermons.
     *
     * Performance Optimization: Computes presented data once per request
     * and shares it between the Blade view and JSON-LD generation.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function presentedSermons(): array
    {
        return app(SermonViewPresenter::class)->presentCollection(
            $this->sermons->getCollection()
        );
    }

    /**
     * @return LengthAwarePaginator<int, Sermon>
     */
    #[Computed]
    public function sermons(): LengthAwarePaginator
    {
        $listing = app(SermonRepository::class)->publicBrowseQuery(
            book: $this->bookFilter,
            chapter: $this->chapterFilter,
            preacherId: $this->preacherFilter,
            series: $this->seriesFilter,
            type: $this->talkType(),
            q: $this->q,
        );

        $sermons = (clone $listing)->paginate(24);

        if ($sermons->isEmpty() && $sermons->currentPage() > 1) {
            $this->resetPage();

            $sermons = $listing->paginate(24);
        }

        return $sermons;
    }

    #[Computed]
    public function seoTitle(): string
    {
        return app(SermonArchiveSeoPresenter::class)->title($this->activeFilters(), $this->getPage(), $this->talkType());
    }

    #[Computed]
    public function seoDescription(): string
    {
        return app(SermonArchiveSeoPresenter::class)->description($this->activeFilters(), $this->getPage(), $this->talkType());
    }

    #[Computed]
    public function seoCanonical(): string
    {
        return app(SermonArchiveSeoPresenter::class)->canonical($this->activeFilters(), $this->getPage(), $this->talkType());
    }

    /**
     * @return array{book: string|null, chapter: int|null, preacherId: int|null, series: string|null, q: string}
     */
    private function activeFilters(): array
    {
        return [
            'book' => $this->bookFilter,
            'chapter' => $this->chapterFilter,
            'preacherId' => $this->preacherFilter,
            'series' => $this->seriesFilter,
            'q' => $this->q,
        ];
    }

    /**
     * @param  list<array{id:int, name:string}>  $preacherOptions
     * @param  list<array{id:string, name:string}>  $seriesOptions
     * @return array<string, string>
     */
    private function activeFilterLabels(array $preacherOptions, array $seriesOptions): array
    {
        $labels = [];

        if ($this->hasSearch()) {
            $labels['q'] = '“'.SearchTerms::from($this->q)->text().'”';
        }

        if ($this->bookFilter !== null) {
            $labels['book'] = $this->chapterFilter !== null
                ? $this->bookFilter.' '.$this->chapterFilter
                : $this->bookFilter;
        }

        if ($this->preacherFilter !== null) {
            $labels['preacher'] = $this->findOptionName($preacherOptions, $this->preacherFilter) ?? 'Selected preacher';
        }

        if ($this->seriesFilter !== null) {
            $labels['series'] = $this->findOptionName($seriesOptions, $this->seriesFilter) ?? $this->seriesFilter;
        }

        return $labels;
    }

    /**
     * @param  list<array{id:int|string, name:string}>  $options
     */
    private function findOptionName(array $options, int|string $id): ?string
    {
        foreach ($options as $option) {
            if ((string) $option['id'] !== (string) $id) {
                continue;
            }

            return $option['name'];
        }

        return null;
    }
}
