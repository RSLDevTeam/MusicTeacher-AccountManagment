<?php

namespace Tests;

use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\WebsiteSettings;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $directory = sys_get_temp_dir().'/musicteacher-storage-'.Str::uuid();
        (new Filesystem)->ensureDirectoryExists($directory);
        $this->app->useStoragePath($directory);
        $this->beforeApplicationDestroyed(fn (): bool => (new Filesystem)->deleteDirectory($directory));
    }

    protected function actingAsCognito(User $user): static
    {
        $guard = config('cognito.guard');

        return $this->actingAs($user, $guard)->withSession([
            'cognito.authenticated' => [
                'user' => (string) $user->getAuthIdentifier(),
                'guard' => $guard,
                'issuer' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
                'subject' => '11111111-1111-1111-1111-111111111111',
            ],
        ]);
    }

    protected function withConfirmedCognitoSetup(): void
    {
        $path = app(WebsiteSettings::class)->confirmationPath();
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, json_encode(['version' => app(RoleSetup::class)->version()], JSON_THROW_ON_ERROR));
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
