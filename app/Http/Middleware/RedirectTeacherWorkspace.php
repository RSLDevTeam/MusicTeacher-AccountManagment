<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectTeacherWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        // The account service still owns SSO and administration, but the teacher UI lives on the website.
        $frontend = rtrim((string) config('cognito.frontend_home'), '/');
        if ($frontend && $request->routeIs('profile.update', 'profile.destroy')) {
            abort(404);
        }
        if ($frontend && in_array($request->method(), ['GET', 'HEAD'], true)) {
            if ($request->is('/', 'dashboard', 'preview/dashboard')) {
                return redirect()->away($frontend.'/');
            }
            if ($request->is('settings', 'settings/profile', 'settings/security', 'settings/appearance')) {
                return redirect()->away($frontend.'/account-settings');
            }
        }

        return $next($request);
    }
}
