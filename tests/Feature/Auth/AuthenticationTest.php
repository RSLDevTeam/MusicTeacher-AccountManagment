<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_redirects_to_cognito(): void
    {
        $this->get(route('login'))->assertRedirect(route('cognito.login'));
    }

    public function test_inertia_login_starts_a_full_browser_visit_to_cognito(): void
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/login'));

        $this->get(route('login'), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertConflict()->assertHeader('X-Inertia-Location', route('cognito.login'));
    }

    public function test_existing_local_credentials_cannot_authenticate(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertMethodNotAllowed();

        $this->assertGuest();
    }

    public function test_authenticated_users_skip_the_login_redirect(): void
    {
        $this->actingAs(User::factory()->create())->get(route('login'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_logout_ends_the_local_and_cognito_sessions(): void
    {
        config([
            'session.driver' => 'file',
            'cognito.domain' => 'test.auth.eu-west-2.amazoncognito.com',
            'cognito.client_id' => 'testclient',
            'cognito.logout_uri' => 'http://localhost/cognito/signed-out',
            'cognito.allow_local_http' => true,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['private' => 'value'])
            ->post(route('logout'), [], ['X-Inertia' => 'true'])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', 'https://test.auth.eu-west-2.amazoncognito.com/logout?client_id=testclient&logout_uri=http%3A%2F%2Flocalhost%2Fcognito%2Fsigned-out')
            ->assertSessionMissing('private');

        $this->assertGuest();
    }
}
