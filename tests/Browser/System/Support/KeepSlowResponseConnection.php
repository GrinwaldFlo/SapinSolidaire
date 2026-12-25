<?php

namespace Tests\Browser\System\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function Amp\delay;

/**
 * Pest's in-process server cannot update its clock (every second) while the application handles a request.
 * After a slow request (e.g. the duplicate scan on a large local database), the 15 seconds connection timeout
 * set when sending the answer is computed from the old time: it has already expired and a large answer is cut
 * ("Failed to fetch" in the browser). Pausing before the answer lets the server update its clock.
 * Registered by SystemTestCase only.
 */
final class KeepSlowResponseConnection
{
    /**
     * Below the 15 seconds connection timeout of the server.
     */
    private const SLOW_REQUEST_SECONDS = 10;

    private const CLOCK_UPDATE_SECONDS = 1.1;

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $response = $next($request);

        if ((hrtime(true) - $startedAt) / 1e9 >= self::SLOW_REQUEST_SECONDS) {
            delay(self::CLOCK_UPDATE_SECONDS);
        }

        return $response;
    }
}
