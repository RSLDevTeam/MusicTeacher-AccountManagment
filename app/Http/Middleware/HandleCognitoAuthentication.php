<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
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

        if ($request->routeIs($prefix.'callback') && $response instanceof RedirectResponse) {
            $user = $request->user($request->session()->get('cognito.authenticated.guard'));

            if ($user instanceof User && $response->getTargetUrl() === '/rsl-awards/' && ($destination = config('cognito.frontend_home'))) {
                $forum = $request->session()->pull('musicteacher.forum');
                if ($forum) {
                    $destination = Str::beforeLast(rtrim($destination, '/'), '/rsl-awards').'/forums'.match ($forum) {
                        'compose' => '?compose=1',
                        'singing-compose' => '/singing?compose=1',
                        'index' => '',
                        default => '/'.$forum,
                    };
                }
                $response->setTargetUrl($destination);
            } elseif ($user instanceof User && Gate::forUser($user)->allows('view-dashboard')) {
                $response->setTargetUrl(route('dashboard'));
            } elseif ($user instanceof User && $user->hasRole('teacher')) {
                $destination = config('cognito.frontend_teacher_profile');

                abort_unless(
                    is_string($destination) && filter_var($destination, FILTER_VALIDATE_URL)
                        && in_array(parse_url($destination, PHP_URL_SCHEME), ['http', 'https'], true),
                    503,
                    'The teacher profile is currently unavailable.',
                    ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'],
                );

                $response->setTargetUrl($destination);
            }
        }

        if ($request->routeIs($prefix.'settings.update') && $response instanceof RedirectResponse && $response->isRedirect(url('/'))) {
            $response->setTargetUrl(route('dashboard'));
        }

        if ($request->routeIs($prefix.'signed-out', 'musicteacher.logout') && $response->isSuccessful()
            && $request->session()->pull('musicteacher.signed_out') && ($home = config('cognito.frontend_home'))) {
            return redirect(Str::beforeLast(rtrim($home, '/'), '/rsl-awards').'/')->header('Cache-Control', 'no-store');
        }

        if ($request->routeIs($prefix.'signed-out', $prefix.'logout', 'logout') && $response->isSuccessful()) {
            $response = to_route($prefix.'login');
        }

        if ($request->routeIs($prefix.'*', 'logout') && $request->header('X-Inertia') && $response instanceof RedirectResponse) {
            return Inertia::location($response->getTargetUrl());
        }

        return $response;
    }
}
