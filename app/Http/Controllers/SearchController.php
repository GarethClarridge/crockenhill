<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Seo\DocumentHead;
use Illuminate\View\View;

class SearchController extends Controller
{
    /**
     * The words searched for stay out of the canonical address, and the page out of search engines.
     */
    public function __invoke(): View
    {
        return view('search.index', [
            'heading' => 'Search',
            'description' => 'Search the sermons and pages of Crockenhill Baptist Church.',
            'canonical_url' => route('search'),
            'robots' => DocumentHead::SEARCH_RESULTS_ROBOTS,
        ]);
    }
}
