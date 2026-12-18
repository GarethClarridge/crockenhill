<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Sermon;
use App\Models\SermonRedirect;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every URL that names an absorbed sermon leads to the sermon that absorbed it.
 *
 * Runs after route binding, on every route with a `sermon` parameter: the dated page, the slug
 * page, audio, video, transcript, thumbnails and the API. The same route is answered for the
 * survivor, so an old audio link reaches the survivor's audio and an old page its page.
 *
 * The redirect is temporary and uncached while the release can still be rolled back (review finding 11, 2026-11-23):
 * a browser or CDN that saw a 301 keeps following it after a rollback has restored the absorbed sermon. Make it 301
 * when the observation window has closed and the release tooling is deleted, so search engines carry the old address's
 * standing across. A rolled-back redirect leads nowhere.
 */
class RedirectAbsorbedSermon
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $sermon = $route instanceof Route ? $route->parameter('sermon') : null;

        if (! $route instanceof Route || ! $sermon instanceof Sermon || ! is_string($route->getName())) {
            return $next($request);
        }

        $survivor = SermonRedirect::query()
            ->active()
            ->where('from_sermon_id', $sermon->id)
            ->with('toSermon')
            ->first()
            ?->toSermon;

        if (! $survivor instanceof Sermon || $survivor->is($sermon)) {
            return $next($request);
        }

        $parameters = $route->parameters();
        $parameters['sermon'] = $survivor;

        if (array_key_exists('year', $parameters) && array_key_exists('month', $parameters)) {
            $parameters['year'] = $survivor->date->format('Y');
            $parameters['month'] = $survivor->date->format('m');
        }

        return redirect()->route($route->getName(), [...$parameters, ...$request->query()], 302)
            ->header('Cache-Control', 'no-store, private');
    }
}
