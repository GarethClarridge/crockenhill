<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;
use Illuminate\Http\Request;

/**
 * Deals with values in an address that would make any list fail, before a page reads them.
 *
 * Livewire cannot send broken text back to the browser, and a page number near the largest
 * integer overflows when the rows to skip are worked out. Both are treated as if they had not been
 * given, except that a search keeps its readable letters, so its box shows what was looked for.
 */
class TidyUnusableAddressValues extends TransformsRequest
{
    /** Far past the end of every list, and far below the point where skipping rows overflows. */
    private const int MAX_PAGE = 1_000_000;

    private const array SEARCH_NAMES = ['q', 'search'];

    /**
     * Only the address: what a form or an upload sends is checked where it is received.
     *
     * @param  Request  $request
     */
    protected function clean($request): void
    {
        $this->cleanParameterBag($request->query);
    }

    /**
     * @param  string  $key
     * @param  mixed  $value
     */
    protected function transform($key, $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if (! mb_check_encoding($value, 'UTF-8')) {
            return in_array($key, self::SEARCH_NAMES, true) ? mb_scrub($value, 'UTF-8') : null;
        }

        $isPastEveryList = $key === 'page'
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => self::MAX_PAGE + 1]]) !== false;

        return $isPastEveryList ? null : $value;
    }
}
