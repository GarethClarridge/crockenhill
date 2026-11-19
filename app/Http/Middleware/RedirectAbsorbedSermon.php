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
 * survivor, so an old audio link reaches the survivor's audio and an old page its page, with a
 * permanent redirect so search engines carry the old address's standing across.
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

        return redirect()->route($route->getName(), [...$parameters, ...$request->query()], 301);
    }
}
