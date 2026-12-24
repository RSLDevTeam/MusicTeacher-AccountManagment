<?php

use App\Http\Controllers\AdminProfileController;
use App\Http\Controllers\ModerationHistoryController;
use App\Http\Controllers\Settings\TeacherAccountController;
use App\Http\Controllers\TeacherProfilePilotController;
use App\Http\Middleware\ViewTeacher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Http\Controllers\EmailVerificationNotificationController;
use Laravel\Fortify\Http\Controllers\EmailVerificationPromptController;
use Laravel\Fortify\Http\Controllers\VerifyEmailController;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;
use Symfony\Component\HttpFoundation\Response;

Route::get('/', fn (): Response => to_route('login'))->name('home');

Route::get('preview/dashboard', function (): \Inertia\Response {
    abort_unless(app()->environment('local'), 404);

    return Inertia::render('dashboard');
})->name('dashboard.preview');

Route::get('login', function (Request $request): Response {
    $destination = route(config('cognito.routes.name_prefix').'login');

    return $request->header('X-Inertia') ? Inertia::location($destination) : redirect($destination);
})->middleware('guest')->name('login');

Route::post('logout', [AuthenticationController::class, 'logout'])->block(120, 10)->name('logout');

Route::get('auth/musicteacher', function (Request $request): Response {
    abort_unless(config('cognito.frontend_home'), 404);
    $request->session()->put('url.intended', '/rsl-awards/');
    $request->session()->put('musicteacher.signup', $request->query('intent') === 'teacher');
    $forum = $request->query('forum');
    $request->session()->put('musicteacher.forum', is_string($forum) && preg_match('/^(index|compose|singing-compose|[1-9][0-9]{0,14})$/D', $forum) ? $forum : null);

    return redirect(route(config('cognito.routes.name_prefix').'login', absolute: false));
})->block(120, 10)->name('musicteacher.login');

Route::post('auth/musicteacher/logout', function (Request $request, AuthenticationController $authentication): Response {
    abort_unless(config('cognito.frontend_home'), 404);

    $response = $authentication->logout($request);
    $request->session()->put('musicteacher.signed_out', true);

    return $response->header('Cache-Control', 'no-store');
})->block(120, 10)->name('musicteacher.logout');

Route::get('api/v1/home', function (Request $request): Response {
    abort_unless(config('cognito.frontend_home'), 404);

    $admin = $request->user()->can('view-dashboard');
    $profile = $admin || $request->user()->account_type === 'community' ? null : DB::table('imported_teacher_profiles')
        ->where('user_id', $request->user()->id)
        ->first(['id', 'guid', 'wordpress_user_id', 'slug']);

    $setup = [];
    if (! $admin) {
        $user = $request->user();
        $type = $user->platformType((bool) $profile);
        $setup['accountType'] = $type;
        if ($user->onboarding_drafts && ! $profile) {
            $setup['onboardingDrafts'] = collect($user->onboarding_drafts)->map(function ($draft) {
                $draft['hasPhoto'] = isset($draft['photo']);
                unset($draft['photo']);
                return $draft;
            });
        }
        if (! $profile) {
            $identity = AdminProfileController::summary($user->id);
            $setup['memberProfile'] = ['handle' => $identity['handle'], 'hasPhoto' => $identity['hasPhoto'], 'hasName' => $user->hasCommunityName()];
            if (in_array($user->account_type, ['teacher', 'school'], true)) {
                $setup['chooseType'] = true;
                $setup['suggestion'] = $type;
            } elseif ($user->account_type === 'undecided' || ($user->account_type === null && $user->hasRole('teacher'))) {
                $setup['requiresChoice'] = true;
                $roles = DB::table('cognito_identities')->where('user_id', $user->id)->pluck('last_roles')
                    ->flatMap(fn ($claim) => json_decode($claim ?? '[]', true))->map(fn ($role) => strtolower($role));
                $setup['chooseType'] = true;
                $setup['suggestion'] = $user->hasRole('teacher') || $roles->contains('instructor')
                    ? 'teacher' : ($roles->isNotEmpty() ? 'community' : null);
            }
        } elseif ($profile->wordpress_user_id === null) {
            $setup['needsEssentials'] = ! DB::table('teacher_profile_reviews')->where('profile_id', $profile->id)
                ->whereIn('status', ['approved', 'pending', 'changes_requested'])->exists();
        }
    }

    if ($profile) {
        unset($profile->id);
    }

    return response()->json([
        ...$setup,
        'name' => $request->user()->name,
        'canViewAdministration' => $admin,
        ...($admin ? ['work' => \App\Services\AdminWork::waiting(), 'adminProfile' => AdminProfileController::summary($request->user()->id)] : []),
        'csrfToken' => $request->session()->token(),
        ...($request->attributes->has('teacherView') ? [
            'teacherView' => $request->attributes->get('teacherView'),
            'teacherId' => $request->user()->id,
        ] : []),
        'teacherProfile' => $profile,
        'forumImpact' => $admin ? null : \App\Services\ForumImpact::forUser($request->user()->id),
    ])->header('Cache-Control', 'private, no-store');
})->middleware(['auth', 'cognito', 'verified', ViewTeacher::class])->name('musicteacher.home');

Route::middleware(['auth', 'cognito'])->group(function () {
    Route::get('email/verify', EmailVerificationPromptController::class)->name('verification.notice');
    Route::get('email/verify/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')->name('verification.send');
});

Route::post('api/v1/admin-users/view-as', function (Request $request): Response {
    $data = $request->validate(['teacher' => 'present|nullable|integer|min:1']);
    if ($data['teacher'] === null) {
        ViewTeacher::stop($request);
    } else {
        ViewTeacher::start($request, (int) $data['teacher']);
    }

    return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
})->middleware(['auth', 'cognito', 'verified', 'can:view-dashboard', 'throttle:60,1'])->block(10, 5);

Route::match(['get', 'post'], 'api/v1/admin-users/credentials', [\App\Http\Controllers\AdminUsersController::class, 'credentials'])
    ->middleware(['auth', 'cognito', 'verified', ViewTeacher::class, 'can:view-dashboard', 'throttle:30,1'])->block(10, 5);

Route::post('api/v1/admin-users/roles', [\App\Http\Controllers\AdminUsersController::class, 'saveRoles'])
    ->middleware(['auth', 'cognito', 'verified', ViewTeacher::class, 'can:view-dashboard', 'throttle:30,1'])->block(10, 5);

Route::get('api/v1/admin-users', \App\Http\Controllers\AdminUsersController::class)
    ->middleware(['auth', 'cognito', 'verified', ViewTeacher::class, 'can:view-dashboard', 'throttle:60,1']);

Route::middleware(['auth', 'cognito', 'verified', ViewTeacher::class, 'can:view-dashboard'])->prefix('api/v1/admin-profile')->group(function () {
    Route::post('/', [AdminProfileController::class, 'save'])->middleware('throttle:12,1')->block(30, 5);
    Route::get('{field}', [AdminProfileController::class, 'image'])->whereIn('field', ['photo', 'cover']);
});

Route::middleware(['auth', 'cognito', 'verified', ViewTeacher::class])->prefix('api/v1/account')->group(function () {
    Route::get('/', [TeacherAccountController::class, 'show']);
    Route::post('{action}', [TeacherAccountController::class, 'update'])
        ->whereIn('action', ['name', 'email', 'verify-email', 'password', 'delete'])
        ->middleware('throttle:6,1,account-changes:')->block(30, 5);
});

Route::middleware(['auth', 'cognito', 'verified', ViewTeacher::class])->prefix('api/v1')->controller(TeacherProfilePilotController::class)->group(function () {
    Route::post('onboarding/draft', 'saveOnboardingDraft')->middleware('throttle:90,1,onboarding-draft:')->block(30, 5);
    Route::get('onboarding/photo/{type}', 'onboardingPhoto')->whereIn('type', ['teacher', 'school', 'community']);
    Route::post('onboarding/type', 'chooseType')->middleware('throttle:12,1')->block(30, 5);
    Route::post('onboarding', 'setup')->middleware('throttle:12,1')->block(30, 5);
    Route::get('member-photo', fn (Request $request) => app(AdminProfileController::class)->image($request, 'photo'));
    Route::get('teacher-profile', 'edit')->name('teacher-profile.edit');
    Route::post('teacher-profile', 'save')->name('teacher-profile.save');
    Route::get('teacher-profile/photo/{image?}', 'photo')->whereUuid('image')->name('teacher-profile.photo');

    Route::get('moderation-history/{queue}', [ModerationHistoryController::class, 'index'])
        ->whereIn('queue', ['profiles', 'comments'])->middleware('can:view-dashboard');

    Route::middleware('can:view-dashboard')->prefix('teacher-profile-reviews')->group(function () {
        Route::post('remove', 'removeFromSearch')->middleware('throttle:30,1');
        Route::get('/', 'queue')->name('teacher-profile.reviews');
        Route::get('{review}/photo/{image?}', 'reviewPhoto')->whereUuid('image')->whereNumber('review')->name('teacher-profile.review-photo');
        Route::post('{review}', 'decide')->whereNumber('review')->name('teacher-profile.decide');
    });
});

Route::inertia('dashboard', 'dashboard')
    ->middleware(['auth', 'cognito', 'verified', 'can:view-dashboard'])
    ->name('dashboard');

require __DIR__.'/settings.php';

Route::prefix('api/v1')->controller(\App\Http\Controllers\ForumController::class)->group(function () {
    Route::get('public-forum/avatar/{id}', 'avatar')->whereNumber('id');
    Route::get('public-forum/image/{id}/{index}', 'image')->whereNumber(['id','index']);
    Route::get('public-forum', 'index');
    Route::get('public-forum/sitemap', 'sitemap');
    Route::middleware(['auth', 'cognito', 'verified', ViewTeacher::class])->group(function () {
        Route::get('insights/forum', \App\Http\Controllers\ForumInsightsController::class)->middleware('can:view-dashboard');
        Route::get('forum/avatar/{id}', 'avatar')->whereNumber('id')->name('forum.avatar');
        Route::get('forum/image/{id}/{index}', 'image')->whereNumber(['id','index'])->name('forum.image');
        Route::get('forum/mentions', 'mentions')->middleware('throttle:60,1');
        Route::get('forum', 'index')->name('forum.member');
        Route::post('forum', 'store')->middleware('throttle:20,1');
    });
});

Route::middleware(['auth', 'cognito', 'verified', ViewTeacher::class])->prefix('api/v1/support')
    ->controller(\App\Http\Controllers\SupportController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:12,1');
        Route::middleware('can:view-dashboard')->group(function () {
            Route::get('admin', 'index')->name('support.admin.index');
            Route::post('admin', 'store')->middleware('throttle:30,1')->name('support.admin.store');
        });
    });

Route::middleware(['auth', 'cognito', 'verified', ViewTeacher::class])->prefix('api/v1/feedback')
    ->controller(\App\Http\Controllers\FeedbackController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:15,1');
        Route::get('avatar/{id}', 'avatar')->whereNumber('id');
        Route::post('review', 'review')->middleware('throttle:30,1');
        Route::post('status', 'status')->middleware(['can:view-dashboard', 'throttle:30,1']);
    });
