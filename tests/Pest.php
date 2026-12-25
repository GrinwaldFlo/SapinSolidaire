<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Browser\System\Support\SystemTestCase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// System tests (tests/Browser/System): real browser on the local development database, never refreshed (phpunit.system.xml)
pest()->extend(SystemTestCase::class)
    ->in('Browser');

// A missing element fails the step after 20 seconds instead of waiting forever
pest()->browser()->timeout(20000);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Livewire::test() skips persistent middleware, so the tests of the middleware post real
 * requests to the Livewire update endpoint with the snapshot rendered by the page.
 */
function callLivewireAction(object $test, string $html, string $method): TestResponse
{
    $snapshot = html_entity_decode((string) Str::of($html)->betweenFirst('wire:snapshot="', '"'), ENT_QUOTES);

    return $test->withHeaders(['X-Livewire' => '1'])
        ->postJson(app('livewire')->getUpdateUri(), [
            'components' => [
                ['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => $method, 'params' => [], 'path' => '']]],
            ],
        ]);
}
