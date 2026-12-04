<?php

namespace App\SystemTests;

use App\Models\Role;
use App\Models\Season;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Prepares the development database for a system test run and restores it afterwards.
 *
 * - Settings: saved, then restored as they were (the tests change them freely).
 * - Seasons: real seasons that are active or in the future are moved 100 years back,
 *   so the test seasons are the only ones the application sees; their dates are restored.
 * - A test admin account (every role) is created; it is removed by the cleanup.
 */
class SystemTestEnvironment
{
    private const MOVED_SEASON_YEARS = 100;

    public function __construct(private readonly SystemTestCleaner $cleaner)
    {
        //
    }

    public function prepare(): void
    {
        SystemTestGuard::ensureAllowed();

        // A previous run that stopped before its cleanup is cleaned first
        $this->restore();

        SystemTestPaths::emptyFolder(SystemTestPaths::mails());
        SystemTestPaths::emptyFolder(SystemTestPaths::screenshots());
        SystemTestPaths::emptyFolder(dirname(SystemTestPaths::journal()));

        $snapshot = [
            'taken_at' => now()->toIso8601String(),
            'settings' => Setting::pluck('value', 'key')->all(),
            'seasons' => $this->moveRealSeasonsAway(),
        ];

        file_put_contents(SystemTestPaths::snapshot(), json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->createAdmin();
    }

    /**
     * Remove the test data and put back the saved settings and seasons. Safe to call when nothing was prepared.
     *
     * @return array<string, int> Number of removed records per kind
     */
    public function restore(): array
    {
        SystemTestGuard::ensureAllowed();

        $removed = $this->cleaner->purge();

        if (! is_file(SystemTestPaths::snapshot())) {
            return $removed;
        }

        $snapshot = json_decode((string) file_get_contents(SystemTestPaths::snapshot()), true);

        if (! is_array($snapshot) || ! isset($snapshot['settings'], $snapshot['seasons'])) {
            throw new RuntimeException('Instantané illisible : '.SystemTestPaths::snapshot());
        }

        $this->restoreSettings($snapshot['settings']);
        $this->restoreSeasons($snapshot['seasons']);

        unlink(SystemTestPaths::snapshot());

        return $removed;
    }

    /**
     * Move the active and future real seasons far in the past.
     *
     * @return array<string, array<string, ?string>> Original dates per season id
     */
    private function moveRealSeasonsAway(): array
    {
        $saved = [];
        $seasons = Season::where('end_date', '>=', now()->subDay()->toDateString())
            ->where('name', 'not like', config('system_tests.season_prefix').'%')
            ->get();

        foreach ($seasons as $season) {
            $saved[$season->id] = [
                'start_date' => $season->start_date?->toDateString(),
                'end_date' => $season->end_date?->toDateString(),
                'modification_deadline' => $season->modification_deadline?->toDateString(),
            ];

            $season->update([
                'start_date' => $season->start_date->subYears(self::MOVED_SEASON_YEARS),
                'end_date' => $season->end_date->subYears(self::MOVED_SEASON_YEARS),
                'modification_deadline' => $season->modification_deadline?->subYears(self::MOVED_SEASON_YEARS),
            ]);
        }

        return $saved;
    }

    /**
     * @param  array<string, array<string, ?string>>  $seasons
     */
    private function restoreSeasons(array $seasons): void
    {
        foreach ($seasons as $id => $dates) {
            Season::whereKey($id)->update($dates);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function restoreSettings(array $settings): void
    {
        $keys = array_unique(array_merge(array_keys($settings), Setting::pluck('key')->all()));

        Setting::whereNotIn('key', array_keys($settings))->delete();

        foreach ($settings as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        foreach ($keys as $key) {
            Cache::forget("setting_{$key}");
        }
    }

    private function createAdmin(): void
    {
        $admin = User::create([
            'name' => config('system_tests.admin.name'),
            'email' => config('system_tests.admin.email'),
            'password' => config('system_tests.admin.password'),
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();

        $admin->roles()->sync(
            Role::whereIn('name', [Role::ADMIN, Role::VALIDATOR, Role::FAMILY_VALIDATOR, Role::ORGANIZER, Role::RECEPTION])->pluck('id')
        );
    }
}
