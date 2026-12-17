<?php

use App\Http\Middleware\LogoutDisabledAdmins;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        // A disabled admin loses an open session on the next request (T-04).
        $middleware->web(append: [LogoutDisabledAdmins::class]);

        // Meta keeps delivering webhooks during a deploy; they are only persisted (ADR-003, §10.3).
        $middleware->preventRequestsDuringMaintenance(except: ['webhooks/*']);

        // Webhooks are authenticated by signature, not by session + CSRF (T-14).
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('webhooks/*') || $request->expectsJson(),
        );
    })->create();
