<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\BlockInProduction;
use App\Http\Middleware\CheckAnyRole;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureSessionNotRevoked;
use App\Http\Middleware\EnsureSiteUnlocked;
use App\Http\Middleware\RequireSecondFactor;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First, so that the answers of every other middleware get the headers
        $middleware->prepend(AddSecurityHeaders::class);
        $middleware->append(EnsureSiteUnlocked::class);
        $middleware->web(append: [SetLocale::class, EnsureSessionNotRevoked::class, RequireSecondFactor::class]);

        $middleware->alias([
            'role' => CheckRole::class,
            'any.role' => CheckAnyRole::class,
            'not.production' => BlockInProduction::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
