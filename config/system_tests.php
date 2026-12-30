<?php

/*
|--------------------------------------------------------------------------
| System Tests
|--------------------------------------------------------------------------
|
| End-to-end browser tests (tests/System) run against the local development
| database. They only run when APP_ENV=local (see App\SystemTests\SystemTestGuard).
| Everything they create is recognised by the email domain and the season name
| prefix below, and removed by "php artisan system-test:cleanup".
|
*/

return [

    // Working folder of a run: mails, screenshots, journal, snapshot and report
    'path' => storage_path('app/system-tests'),

    // Copy of the last report (index.html, screenshots, mails) to share, served at APP_URL/rapport-tests
    'public_path' => public_path('rapport-tests'),

    // Subfolder of "path" holding the mails, screenshots and journal of a run that must not replace those
    // of the last test run (set by system-test:guide for its own process and for the Pest process)
    'run_folder' => env('SYSTEM_TESTS_RUN_FOLDER', ''),

    // Copy of the last illustrated guide (index.html, screenshots) to share, served at APP_URL/guide
    'guide_public_path' => public_path('guide'),

    // Every family and staff account created by the tests uses this domain
    'email_domain' => 'systemtest.invalid',

    // Every season created by the tests starts with this name
    'season_prefix' => '[Test système]',

    // Queue used by the tests: a normal "queue:listen" (default queue) never sends their mails
    'queue' => 'system-tests',

    // Staff account used by the tests (created by system-test:prepare, removed by system-test:cleanup)
    'admin' => [
        'name' => 'Admin Test Système',
        'email' => 'admin@systemtest.invalid',
        'password' => env('SYSTEM_TESTS_ADMIN_PASSWORD', 'Sapin-Test-Systeme-2026'),
    ],

];
