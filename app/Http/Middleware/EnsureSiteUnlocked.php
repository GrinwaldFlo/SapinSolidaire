<?php

namespace App\Http\Middleware;

use App\Services\SeasonService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lock of the site between two seasons (SITE_LOCKED in .env): only the home page is available.
 * Global middleware with a list of allowed paths, so any other route, present or future, is closed.
 */
class EnsureSiteUnlocked
{
    /**
     * Paths still served (GET / HEAD only): home page, its scripts and the health check.
     * The other Livewire endpoints (update, upload-file, preview-file) are closed.
     */
    private const ALLOWED_PATHS = [
        '/',
        'up',
        'flux/*',
        'livewire-*/livewire*',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! SeasonService::isSiteLocked()) {
            return $next($request);
        }

        $isRead = in_array($request->getRealMethod(), ['GET', 'HEAD'], true);

        if ($isRead && $request->is(self::ALLOWED_PATHS)) {
            return $next($request);
        }

        // A family opening an old access link finds the message of the home page
        if ($isRead && $request->is('cadeau/*')) {
            return redirect()->route('home');
        }

        abort(404);
    }
}
