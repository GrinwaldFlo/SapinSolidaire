<?php

namespace Tests\Browser\System\Support;

use App\Models\Season;
use App\SystemTests\SystemTestCleaner;

/**
 * Test seasons (name prefix from config system_tests.season_prefix), dates relative to today.
 */
final class TestSeason
{
    public const PICKUP_ADDRESS = "Maison de paroisse\nRue Pestalozzi 6\n1400 Yverdon-les-Bains";

    public const RESPONSIBLE_NAME = 'Responsable Test';

    public const RESPONSIBLE_PHONE = '024 123 45 67';

    public const RESPONSIBLE_EMAIL = 'responsable@systemtest.invalid';

    public static function name(string $label): string
    {
        return config('system_tests.season_prefix').' '.$label;
    }

    /**
     * Only test season of the database: open since yesterday, registrations until +10 days,
     * pickup window (2 hours by default) in 20 days (2 families per 30-minute slot).
     *
     * @param  array<string, mixed>  $overrides  Season attributes
     */
    public static function createActive(string $label, array $overrides = [], int $pickupMinutes = 120): Season
    {
        app(SystemTestCleaner::class)->purgeTestSeasons();

        $season = Season::create([
            'name' => self::name($label),
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
            'modification_deadline' => now()->addDays(10)->toDateString(),
            'pickup_address' => self::PICKUP_ADDRESS,
            'family_limit_per_slot' => 2,
            'slot_duration_minutes' => 30,
            'responsible_name' => self::RESPONSIBLE_NAME,
            'responsible_phone' => self::RESPONSIBLE_PHONE,
            'responsible_email' => self::RESPONSIBLE_EMAIL,
            ...$overrides,
        ]);

        $pickupDay = now()->addDays(20)->setTime(14, 0);
        $season->pickupSlots()->create([
            'start_datetime' => $pickupDay,
            'end_datetime' => $pickupDay->addMinutes($pickupMinutes),
        ]);

        return $season;
    }

    /**
     * Past season of the given year (e.g. for the consecutive years limit).
     */
    public static function createPast(int $year): Season
    {
        return Season::create([
            'name' => self::name("ancienne {$year}"),
            'start_date' => "{$year}-11-01",
            'end_date' => "{$year}-12-20",
            'modification_deadline' => "{$year}-12-10",
        ]);
    }
}
