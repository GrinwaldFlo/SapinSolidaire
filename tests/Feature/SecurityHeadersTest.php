<?php

use App\Models\Role;
use App\Models\User;
use App\Services\ContentSecurityPolicy;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

function csp($response): array
{
    return collect(explode('; ', (string) $response->headers->get('Content-Security-Policy')))
        ->mapWithKeys(fn (string $directive): array => [explode(' ', $directive)[0] => array_slice(explode(' ', $directive), 1)])
        ->all();
}

test('every page has the security headers, error pages included', function (string $path, int $status) {
    $response = $this->get($path)->assertStatus($status)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Permissions-Policy');

    expect(csp($response))
        ->toHaveKeys(['default-src', 'script-src', 'form-action', 'base-uri', 'frame-ancestors'])
        ->and(csp($response)['script-src'])->not->toContain("'unsafe-inline'")
        ->and(csp($response)['object-src'])->toBe(["'none'"]);
})->with(['home' => ['/', 200], 'login' => ['/login', 200], 'not found' => ['/nothing-here', 404]]);

test('the headers are also sent while the site is locked', function () {
    config(['app.site_locked' => true]);

    foreach (['/' => 200, '/login' => 404] as $path => $status) {
        $response = $this->get($path)->assertStatus($status)->assertHeader('Content-Security-Policy');
        expect(csp($response))->toHaveKey('script-src');
    }
});

test('every inline script of the pages is allowed by its hash', function (string $page) {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Role::ADMIN);

    $response = ($page === 'login' ? $this : $this->actingAsVerified($admin))->get(route($page))->assertOk();
    preg_match_all('/<script(?![^>]*\ssrc=)[^>]*>(.*?)<\/script>/s', $response->getContent(), $scripts);

    expect($scripts[1])->not->toBeEmpty();
    foreach ($scripts[1] as $script) {
        expect(csp($response)['script-src'])->toContain("'sha256-".base64_encode(hash('sha256', $script, true))."'");
    }
})->with(['login', 'admin.validation', 'admin.labels', 'admin.dashboard']);

test('no view uses inline scripts or on... attributes, refused by the policy', function () {
    $offending = collect(File::allFiles(resource_path('views')))
        ->reject(fn ($file) => str_starts_with($file->getRelativePathname(), 'system-tests') // Static file
            || str_starts_with($file->getRelativePathname(), 'pdf')) // Converted on the server, never opened by a browser
        ->filter(fn ($file) => preg_match('/<script(?![^>]*\ssrc=)|\s(?<![:@-])on[a-z]+\s*=\s*"/', $file->getContents()) === 1)
        ->map(fn ($file) => $file->getRelativePathname())->values()->all();

    expect($offending)->toBe([]);
});

test('https is enforced only on https answers', function () {
    $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000');

    config(['app.hsts_max_age' => 0]);
    $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=0');
});

test('a page keeps its own stricter header', function () {
    $this->get(route('invitation.show', 'unknown'))->assertHeader('Referrer-Policy', 'no-referrer');
});

test('files and JSON answers do not get the page policy', function () {
    Route::get('/_pdf', fn () => response('%PDF', 200, ['Content-Type' => 'application/pdf']));
    Route::get('/_json', fn () => ['ok' => true]);

    foreach (['/_pdf', '/_json'] as $path) {
        $this->get($path)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Content-Security-Policy');
    }
});

test('the Vite development server is allowed, never in production', function () {
    $hotFile = tempnam(sys_get_temp_dir(), 'hot');
    file_put_contents($hotFile, 'http://[::1]:5173');
    Vite::useHotFile($hotFile);

    expect(app(ContentSecurityPolicy::class)->header())->toContain('ws:');

    app()->detectEnvironment(fn () => 'production');
    expect(app(ContentSecurityPolicy::class)->header())->not->toContain('ws:');

    unlink($hotFile);
});
