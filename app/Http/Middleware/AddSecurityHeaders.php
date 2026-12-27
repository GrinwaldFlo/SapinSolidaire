<?php

namespace App\Http\Middleware;

use App\Services\ContentSecurityPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers of every response of the application, error pages included.
 * A header already set by a page is kept (e.g. the Referrer-Policy of the invitation page).
 */
class AddSecurityHeaders
{
    private const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        // The addresses hold tokens (/cadeau/{token}): never sent to another site
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
    ];

    public function __construct(private ContentSecurityPolicy $policy) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = self::HEADERS;

        if ($this->isPage($response) && ! $this->isDebugPage($response)) {
            $headers['Content-Security-Policy'] = $this->policy->header();
        }

        // Ignored by the browsers over plain http
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age='.(int) config('app.hsts_max_age');
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * HTML only: the PDF viewer of the browser must not get the policy. No type yet means HTML.
     */
    private function isPage(Response $response): bool
    {
        $type = $response->headers->get('Content-Type');

        return $type === null ? $response->getContent() !== false : str_contains($type, 'text/html');
    }

    /**
     * Error page of the developers, made of inline scripts.
     */
    private function isDebugPage(Response $response): bool
    {
        return config('app.debug') && $response->isServerError();
    }
}
