<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleCognitoAuthentication;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectTeacherWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(prepend: [RedirectTeacherWorkspace::class], append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            HandleCognitoAuthentication::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $shouldRenderJson = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();
        $exceptions->shouldRenderJsonWhen($shouldRenderJson);

        $exceptions->render(function (LockTimeoutException $exception, Request $request) use ($shouldRenderJson): Response {
            $message = 'This session is busy. Wait a moment, then try again.';
            $headers = ['Retry-After' => '2', 'Cache-Control' => 'no-store'];

            return $shouldRenderJson($request)
                ? response()->json(['message' => $message], 503, $headers)
                : response($message, 503, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        });
    })->create();
