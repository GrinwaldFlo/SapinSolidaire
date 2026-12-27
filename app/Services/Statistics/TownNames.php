<?php

namespace App\Services\Statistics;

use App\Models\Setting;
use App\Services\GiftKeywordMatcher;
use Illuminate\Support\Str;

/**
 * One name per town whatever the spelling: « yverdon » is counted with « Yverdon-les-Bains ».
 */
class TownNames
{
    /** Minimum similarity, in percent, with a town of the settings to be considered as a typing error */
    private const SIMILARITY = 90;

    /** @var array<string, string> normalized name => name of the towns of the settings */
    private array $allowedTowns = [];

    /** @var array<string, string> normalized name => first spelling met, for the other towns */
    private array $otherTowns = [];

    public function __construct()
    {
        foreach (Setting::getAllowedCities() as $town) {
            $this->allowedTowns[$this->normalize($town)] = $town;
        }
    }

    public function name(?string $town): ?string
    {
        $normalized = $this->normalize((string) $town);

        if ($normalized === '') {
            return null;
        }

        return $this->allowedTowns[$normalized]
            ?? $this->startingWith($normalized)
            ?? $this->almost($normalized)
            ?? ($this->otherTowns[$normalized] ??= Str::ucfirst(trim((string) $town)));
    }

    private function normalize(string $town): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', GiftKeywordMatcher::normalize($town)));
    }

    /**
     * Shortened name, when a single town of the settings starts with it.
     */
    private function startingWith(string $normalized): ?string
    {
        $towns = array_filter(
            $this->allowedTowns,
            fn (string $name): bool => str_starts_with($name, $normalized.' '),
            ARRAY_FILTER_USE_KEY,
        );

        return count($towns) === 1 ? reset($towns) : null;
    }

    private function almost(string $normalized): ?string
    {
        foreach ($this->allowedTowns as $name => $town) {
            similar_text($normalized, $name, $percent);

            if ($percent >= self::SIMILARITY) {
                return $town;
            }
        }

        return null;
    }
}
