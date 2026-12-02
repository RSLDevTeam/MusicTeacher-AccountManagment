<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class HandleCognitoAuthentication
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $prefix = config('cognito.routes.name_prefix');

        if ($request->routeIs($prefix.'login')) {
            $intended = $request->session()->get('url.intended');
            $appUrl = rtrim(config('app.url'), '/');

            if (is_string($intended) && str_starts_with($intended, $appUrl.'/')) {
                $request->session()->put('url.intended', substr($intended, strlen($appUrl)));
            }
        }

        $response = $next($request);

        if ($request->routeIs($prefix.'*', 'logout') && $request->header('X-Inertia')) {
            if ($response instanceof RedirectResponse) {
                return Inertia::location($response->getTargetUrl());
            }

            if ($request->routeIs($prefix.'logout', 'logout') && $response->isSuccessful()) {
                return Inertia::location(route($prefix.'signed-out'));
            }
        }

        return $response;
    }
}
