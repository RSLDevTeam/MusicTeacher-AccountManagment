<?php

namespace App\Providers;

use App\Auth\CognitoAccessPolicy;
use App\Auth\CognitoUserResolver;
use App\Models\User;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Services\Settings;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CognitoIdentityProviderClient::class, fn () => new CognitoIdentityProviderClient([
            'region' => app(Settings::class)->get('region'),
            'version' => 'latest',
            'credentials' => false,
            'retries' => 0,
            'http' => ['connect_timeout' => 3, 'timeout' => 6],
        ]));
        $this->app->bind(UserResolver::class, CognitoUserResolver::class);
        $this->app->bind(AccessPolicy::class, CognitoAccessPolicy::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('view-dashboard', fn (User $user): bool => $user->hasAnyRole('admin', 'administrator', 'super_admin'));

        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
