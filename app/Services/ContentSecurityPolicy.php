<?php

namespace App\Services;

use Flux\AssetManager;
use Illuminate\Support\Facades\Vite;

/**
 * Content-Security-Policy of the HTML pages: what the browser may load and run.
 *
 * Inline scripts and on...="" attributes are refused, except the theme script of Flux, allowed by its hash
 * (a nonce would change at each wire:navigate while the browser keeps the policy of the first page).
 * 'unsafe-eval' is required by the Alpine expressions of Livewire and Flux.
 */
class ContentSecurityPolicy
{
    private const FONTS = 'https://fonts.bunny.net';

    public function header(): string
    {
        $dev = $this->viteDevServer();

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'unsafe-eval'", ...$this->inlineScriptHashes(), ...$dev],
            'style-src' => ["'self'", "'unsafe-inline'", self::FONTS, ...$dev],
            'font-src' => ["'self'", 'data:', self::FONTS, ...$dev],
            'img-src' => ["'self'", 'data:', 'blob:', ...$dev],
            'connect-src' => ["'self'", ...$dev],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
        ];

        return collect($directives)
            ->map(fn (array $sources, string $name): string => $name.' '.implode(' ', $sources))
            ->implode('; ');
    }

    /**
     * @return array<int, string>
     */
    private function inlineScriptHashes(): array
    {
        preg_match_all('/<script[^>]*>(.*?)<\/script>/s', AssetManager::fluxAppearance(), $scripts);

        return array_map(
            fn (string $script): string => "'sha256-".base64_encode(hash('sha256', $script, true))."'",
            $scripts[1],
        );
    }

    /**
     * Vite server during development (npm run dev), never in production. Any address: it is often
     * http://[::1]:5173, and a policy cannot name an IPv6 address.
     *
     * @return array<int, string>
     */
    private function viteDevServer(): array
    {
        return ! app()->isProduction() && Vite::isRunningHot() ? ['http:', 'https:', 'ws:', 'wss:'] : [];
    }
}
