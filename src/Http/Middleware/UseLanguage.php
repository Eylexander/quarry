<?php

declare(strict_types=1);

namespace Quarry\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Quarry\Language;
use Symfony\Component\HttpFoundation\Response;

/** The panel only does this for its pages, not for its API. */
final class UseLanguage
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(Language::of($request));

        return $next($request);
    }
}
