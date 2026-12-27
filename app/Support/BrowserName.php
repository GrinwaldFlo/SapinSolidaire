<?php

namespace App\Support;

/**
 * Short name of a browser from its user agent (e.g. "Firefox (Windows)"), only shown to help the user
 * recognize it.
 */
class BrowserName
{
    /**
     * Order matters: Edge and Opera also contain "Chrome", Chrome also contains "Safari", Android "Linux"...
     */
    private const BROWSERS = [
        'Edg' => 'Edge',
        'OPR/' => 'Opera',
        'SamsungBrowser/' => 'Samsung Internet',
        'Firefox/' => 'Firefox',
        'FxiOS/' => 'Firefox',
        'CriOS/' => 'Chrome',
        'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ];

    private const SYSTEMS = [
        'iPhone' => 'iPhone',
        'iPad' => 'iPad',
        'Android' => 'Android',
        'Windows' => 'Windows',
        'Macintosh' => 'Mac',
        'CrOS' => 'ChromeOS',
        'Linux' => 'Linux',
    ];

    public static function fromUserAgent(?string $userAgent): string
    {
        $browser = self::find(self::BROWSERS, (string) $userAgent) ?? 'Navigateur inconnu';
        $system = self::find(self::SYSTEMS, (string) $userAgent);

        return $system === null ? $browser : "{$browser} ({$system})";
    }

    /**
     * @param  array<string, string>  $names
     */
    private static function find(array $names, string $userAgent): ?string
    {
        foreach ($names as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                return $name;
            }
        }

        return null;
    }
}
