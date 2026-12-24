<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SermonService;
use App\Services\Public\PodcastFeedService;
use Illuminate\Http\Response;

class PodcastFeedController extends Controller
{
    public function __construct(
        private PodcastFeedService $feedService
    ) {}

    /**
     * Display the podcast RSS feed for a given service type
     */
    public function show(string $service): Response
    {
        $serviceEnum = SermonService::tryFrom($service);
        if ($serviceEnum === null || ! in_array($serviceEnum, [SermonService::Morning, SermonService::Evening], true)) {
            abort(404, 'Feed not found');
        }

        $feedItems = $this->feedService->getSermonsForFeed($serviceEnum);
        $metadata = $this->feedService->getFeedMetadata($service);

        $content = view('rss.feed', [
            'feedItems' => $feedItems,
            'metadata' => $metadata,
        ])->render();

        // HTTP freshness must not exceed the origin cache's fresh TTL, or
        // clients keep serving old XML long after the origin has moved on
        // (including zero-length enclosures the origin has already healed).
        $maxAge = (int) config('podcast.cache.ttl', 300);

        return response($this->withoutForbiddenCharacters($content), 200, [
            'Content-Type' => 'application/rss+xml; charset=UTF-8',
            'Cache-Control' => "public, max-age={$maxAge}",
        ]);
    }

    /**
     * XML 1.0 allows no form, escaped or not, of most control characters, and one pasted into a title
     * would stop podcast apps reading the whole feed. Each becomes a space, because the likeliest is
     * the line break that word processors copy as a vertical tab.
     */
    private function withoutForbiddenCharacters(string $xml): string
    {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', ' ', $xml) ?? $xml;
    }
}
