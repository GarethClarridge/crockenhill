<?php

declare(strict_types=1);

namespace App\Livewire\Church\Songs;

use App\Data\ScriptureSpan;
use App\Models\Song;
use App\Seo\DocumentHead;
use App\Seo\SongArchiveSeoPresenter;
use App\Seo\SongItemListPresenter;
use App\Services\Public\PublicSongCatalogService;
use App\Services\Song\SongLyricSnippetBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read string $seoTitle
 * @property-read string $seoDescription
 * @property-read string $seoCanonical
 * @property-read array<string, mixed> $jsonLdData
 * @property-read LengthAwarePaginator<int, Song> $songs
 */
class BrowseSongs extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public mixed $search = '';

    #[Url(except: 'recent')]
    public mixed $range = PublicSongCatalogService::RANGE_RECENT;

    #[Url(as: 'not-in-praise', except: false)]
    public mixed $notInPraise = false;

    public function updatedNotInPraise(): void
    {
        $this->notInPraise = filter_var($this->notInPraise, FILTER_VALIDATE_BOOLEAN);
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedRange(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function seoTitle(): string
    {
        return app(SongArchiveSeoPresenter::class)->title($this->search, $this->range, $this->getPage(), $this->notInPraise);
    }

    #[Computed]
    public function seoDescription(): string
    {
        return app(SongArchiveSeoPresenter::class)->description($this->search, $this->range, $this->getPage(), $this->notInPraise);
    }

    #[Computed]
    public function seoCanonical(): string
    {
        return app(SongArchiveSeoPresenter::class)->canonical($this->search, $this->range, $this->getPage(), $this->notInPraise);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function jsonLdData(): array
    {
        return app(SongItemListPresenter::class)->toItemList($this->songs->getCollection());
    }

    /**
     * @return LengthAwarePaginator<int, Song>
     */
    #[Computed]
    public function songs(): LengthAwarePaginator
    {
        $normalizedRange = app(PublicSongCatalogService::class)->normalizeRange($this->range);

        return app(PublicSongCatalogService::class)->query($normalizedRange, $this->search, $this->notInPraise)
            ->paginate(24)
            ->withQueryString();
    }

    public function mount(): void
    {
        $this->search = is_array($this->search) ? '' : (string) $this->search;
        $this->range = is_array($this->range) ? PublicSongCatalogService::RANGE_RECENT : (string) $this->range;
        $this->notInPraise = filter_var($this->notInPraise, FILTER_VALIDATE_BOOLEAN);
    }

    public function render(PublicSongCatalogService $catalogService, SongLyricSnippetBuilder $snippetBuilder): View
    {
        $normalizedRange = $catalogService->normalizeRange($this->range);
        $tokens = $catalogService->tokenize($this->search);

        /** @var LengthAwarePaginator<int, Song> $songs */
        $songs = $this->songs;

        $this->sendDocumentHead();

        // Build lyric snippets only when a search is active and only for songs
        // whose match may be in the lyrics (not already explained by title alone).
        $snippetsBySongId = [];

        if ($tokens->isNotEmpty()) {
            foreach ($songs as $song) {
                if ($song->lyrics_plain === null) {
                    continue;
                }

                // Show snippets whenever the lyrics contain a match for any token,
                // regardless of whether the title or authors also matched.
                // This covers lyric-only, author-only, and mixed title+lyric matches.
                if ($snippetBuilder->hasLyricMatch($song->lyrics_plain, $tokens)) {
                    $snippets = $snippetBuilder->buildSnippets($song->lyrics_plain, $tokens);

                    if ($snippets !== []) {
                        $snippetsBySongId[$song->id] = $snippets;
                    }
                }
            }
        }

        $passages = $catalogService->passages($this->search);

        return view('livewire.church.songs.browse-songs', [
            'passageLabel' => $passages === [] ? null : implode(', ', array_map(fn (ScriptureSpan $passage): string => $passage->reference, $passages)),
            'linkedCount' => $passages === [] ? 0 : $catalogService->countLinkedTo($passages, $normalizedRange, $this->notInPraise),
            'songs' => $songs,
            'selectedRange' => $normalizedRange,
            'snippetsBySongId' => $snippetsBySongId,
            'hasActiveSearch' => $tokens->isNotEmpty(),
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
            robots: DocumentHead::DEFAULT_ROBOTS,
        );
    }
}
