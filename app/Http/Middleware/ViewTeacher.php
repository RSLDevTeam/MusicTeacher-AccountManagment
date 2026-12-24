<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class ViewTeacher
{
    private static function key(Request $request): string
    {
        return 'view-teacher:'.$request->user(config('cognito.guard'))->id.':'.hash('sha256', $request->session()->getId());
    }

    private static function teacher(int $id): ?User
    {
        $user = User::find($id);
        if (! $user || $user->account_type === 'community' || ! $user->hasVerifiedEmail() || $user->can('view-dashboard')) {
            return null;
        }

        return $user->hasRole('teacher') || DB::table('imported_teacher_profiles')->where('user_id', $id)->exists()
            ? $user : null;
    }

    public static function start(Request $request, int $id): void
    {
        abort_unless(self::teacher($id), 403, 'Choose a verified teacher account.');
        abort_unless(Cache::add(self::key($request), ['id' => $id, 'nonce' => Str::random(40)], now()->addMinutes(20)), 409, 'Return to admin first.');
        Log::info('Teacher view started', ['admin' => $request->user()->id, 'teacher' => $id]);
    }

    public static function stop(Request $request): void
    {
        $view = Cache::pull(self::key($request));
        if ($view) {
            Log::info('Teacher view ended', ['admin' => $request->user(config('cognito.guard'))->id, 'teacher' => $view['id'] ?? $view]);
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $view = $actor->can('view-dashboard') ? Cache::get(self::key($request)) : null;
        $nonce = $request->header('X-Teacher-View');
        if (! is_array($view)) {
            abort_if($nonce !== null, 409, 'This teacher session has ended. Refresh the page.');

            return $next($request);
        }

        $write = $request->isMethod('POST');
        if ($write) {
            // A form from another tab, teacher or expired session must never run as the current user.
            abort_unless($nonce && hash_equals($view['nonce'], $nonce), 409, 'The active account has changed. Refresh the page.');
            abort_unless($request->is('api/v1/onboarding', 'api/v1/teacher-profile', 'api/v1/forum', 'api/v1/support',
                'api/v1/feedback', 'api/v1/account/name', 'api/v1/account/delete'), 403);
        } else {
            abort_unless($request->isMethod('GET') && $request->is(
                'api/v1/home', 'api/v1/teacher-profile', 'api/v1/teacher-profile/photo*',
                'api/v1/forum', 'api/v1/forum/*', 'api/v1/account', 'api/v1/support', 'api/v1/feedback'
            ), 403);
        }

        $teacher = self::teacher($view['id']);
        if (! $teacher) {
            self::stop($request);
            abort_unless($request->routeIs('musicteacher.home'), 403);

            return $next($request);
        }

        // Keep the Cognito guard on the actor. Teacher endpoints use the scoped request identity.
        $request->attributes->set('teacherView', $view['nonce']);
        $request->setUserResolver(fn ($guard = null) => $guard === null ? $teacher : $actor);
        $response = $next($request);
        if ($write && $response->isSuccessful()) {
            Log::info('Teacher action by administrator', [
                'admin' => $actor->id, 'teacher' => $teacher->id, 'path' => $request->path(),
                'action' => $request->is('api/v1/forum') ? $request->input('action') : null,
            ]);
        }

        return $response;
    }
}
