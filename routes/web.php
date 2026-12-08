<?php

use Illuminate\Http\Request;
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

Route::middleware(['auth', 'cognito'])->group(function () {
    Route::get('email/verify', EmailVerificationPromptController::class)->name('verification.notice');
    Route::get('email/verify/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')->name('verification.send');
});

Route::middleware(['auth', 'cognito', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
