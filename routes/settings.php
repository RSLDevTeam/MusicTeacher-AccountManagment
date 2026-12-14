<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Middleware\ShareCognitoAdministration;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Middleware\ProtectWebRoutes;

Route::middleware(['auth', 'cognito'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->middleware('verified')->name('profile.destroy');

    // Keep the settings menu available while Cognito settings are awaiting review.
    Route::middleware(ShareCognitoAdministration::class)->withoutMiddleware(ProtectWebRoutes::class)->group(function () {
        Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::inertia('settings/cognito', 'settings/cognito')->name('settings.cognito');

        Route::middleware('verified')->group(function () {
            Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');
            Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
        });
    });
});
