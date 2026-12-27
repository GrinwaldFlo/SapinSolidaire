<?php

namespace Tests\Browser\System\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pest's in-process server reuses the application between requests: the session store (a singleton
 * that merges each loaded session into its previous data) and the auth guard would keep the user of
 * one browser tab logged in for every other tab (a family tab, another staff member...).
 * Rebuilding them at each request makes the session and the user come from the cookie of the tab only,
 * as on a real server. Registered (before StartSession) by SystemTestCase only.
 */
final class IsolateSessionPerRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        // The redirector keeps the session of the first request: the page requested by one tab (url.intended)
        // would open in another one. Same instance kept, other services hold it.
        app('redirect')->setSession(app('session.store'));
        Auth::forgetGuards();

        // Routes keep their controller, and Fortify's 2FA controller the guard of the first login
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        return $next($request);
    }
}
