<?php

declare(strict_types=1);

namespace App\Seo;

use Illuminate\Support\Str;

/**
 * The parts of a page's head that must always describe the address on show.
 *
 * The layout prints them on a full page load. A Livewire listing sends the same
 * values as an UPDATED_EVENT when its filters or page change, and
 * resources/js/document-head.js applies them.
 */
final class DocumentHead
{
    public const string SITE_NAME = 'Crockenhill Baptist Church';

    public const string DEFAULT_ROBOTS = 'max-image-preview:large';

    /** Kept out of search engines: the page is for signed-in members. */
    public const string MEMBERS_ONLY_ROBOTS = 'noindex';

    /** Search results are not worth listing, but the pages they link to are. */
    public const string SEARCH_RESULTS_ROBOTS = 'noindex, follow';

    public const string UPDATED_EVENT = 'document-head-updated';

    /**
     * The whole browser title. The church's name is added unless the title already has it.
     */
    public static function fullTitle(string $title): string
    {
        $title = trim($title);

        return match (true) {
            $title === '' => self::SITE_NAME,
            Str::contains($title, self::SITE_NAME) => $title,
            default => $title.' | '.self::SITE_NAME,
        };
    }
}
