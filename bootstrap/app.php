<?php

use App\Exceptions\ApiExceptionRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Token-only API for mobile/admin clients — do not enable stateful
        // (cookie/session) Sanctum SPA middleware; it can pin the wrong user
        // across bearer-token requests in tests and multi-client use.
        // Keep raw `q` so whitespace-only searches can return 422 query_empty
        // instead of being TrimStrings'd to "" then ConvertEmptyStringsToNull'd.
        $middleware->trimStrings(except: ['q']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (\Throwable $e, Request $request) {
            return ApiExceptionRenderer::render($e, $request);
        });
    })->create();
