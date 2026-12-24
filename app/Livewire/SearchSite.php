<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Data\SiteSearchResults;
use App\Presenters\SermonViewPresenter;
use App\Services\Public\SiteSearchService;
use App\Support\SearchTerms;
use Illuminate\Database\QueryException;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

class SearchSite extends Component
{
    #[Url(as: 'q', except: '')]
    public string $q = '';

    /**
     * Livewire reads address values as JSON, so it would open "true" as "1". Take the words as
     * they were typed.
     */
    public function mount(): void
    {
        $this->q = SearchTerms::clean(request()->query('q'));
    }

    public function updatedQ(): void
    {
        $this->q = SearchTerms::clean($this->q);
    }

    public function render(SiteSearchService $siteSearch, SermonViewPresenter $sermonPresenter): View
    {
        $failed = false;

        try {
            $results = $siteSearch->search($this->q, includeMembersArea: $this->canSeeMembersArea());
        } catch (QueryException $exception) {
            report($exception);
            $failed = true;
            $results = SiteSearchResults::idle();
        }

        return view('livewire.search-site', [
            'results' => $results,
            'failed' => $failed,
            'searchText' => SearchTerms::from($this->q)->text(),
            'sermonPresenter' => $sermonPresenter,
        ]);
    }

    /**
     * Asked again on every request, as somebody can sign out with the page open. A members' page
     * itself also needs a verified email address, so its title does too.
     */
    private function canSeeMembersArea(): bool
    {
        return auth()->user()?->hasVerifiedEmail() ?? false;
    }
}
