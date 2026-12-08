<?php

namespace Tests\Feature\API;

use App\Models\API\ApiUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Tymon\JWTAuth\JWT;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => str_repeat('a', 64),
            'cache.default' => 'database',
        ]);
    }

    public function test_registered_accounts_share_route_access_and_can_revoke_their_own_tokens(): void
    {
        $tokens = [];

        foreach (['first@example.test', 'second@example.test'] as $email) {
            $credentials = ['email' => $email, 'password' => 'sample'];

            $this->postJson('/api/register', $credentials)
                ->assertOk()
                ->assertJsonPath('message', 'API User created successfully')
                ->assertJsonPath('user.email', $email)
                ->assertJsonMissingPath('user.password');

            $user = ApiUser::query()->where('email', $email)->firstOrFail();
            $this->assertNotSame('sample', $user->password);
            $this->assertTrue(Hash::check('sample', $user->password));

            $tokens[$email] = $this->postJson('/api/login', $credentials)
                ->assertOk()
                ->assertExactJsonStructure(['access_token', 'token_type', 'expires_in'])
                ->assertJsonPath('token_type', 'bearer')
                ->assertJsonPath('expires_in', 172800)
                ->json('access_token');

            $this->resetApiAuthentication();
        }

        foreach ($tokens as $email => $token) {
            $headers = ['Authorization' => "Bearer {$token}"];

            $this->getJson('/api/me', $headers)
                ->assertOk()
                ->assertExactJsonStructure(['id', 'email', 'created_at', 'updated_at'])
                ->assertJsonPath('email', $email);

            $this->resetApiAuthentication();

            $this->postJson('/api/logout', [], $headers)
                ->assertOk()
                ->assertExactJson(['message' => 'Successfully logged out']);

            $this->resetApiAuthentication();

            $this->getJson('/api/me', $headers)->assertUnauthorized();

            $this->resetApiAuthentication();
        }
    }

    public function test_registration_returns_422_for_an_existing_email(): void
    {
        $user = ApiUser::factory()->create();

        $this->postJson('/api/register', ['email' => $user->email, 'password' => 'sample'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'The email has already been taken.');

        $this->assertDatabaseCount('api_users', 1);
    }

    #[TestWith([[], ['email' => 'The email field is required.', 'password' => 'The password field is required.']])]
    #[TestWith([['email' => 'invalid', 'password' => 'short'], ['email' => 'The email field must be a valid email address.', 'password' => 'The password field must be at least 6 characters.']])]
    #[TestWith([['email' => 'first@example.test', 'password' => ['sample']], ['password' => 'The password field must be a string.']])]
    public function test_registration_returns_422_for_invalid_input(array $credentials, array $errors): void
    {
        $response = $this->postJson('/api/register', $credentials)->assertUnprocessable();

        foreach ($errors as $field => $message) {
            $response->assertJsonPath("errors.{$field}.0", $message);
        }

        $this->assertDatabaseEmpty('api_users');
    }

    public function test_login_returns_401_for_incorrect_credentials(): void
    {
        $user = ApiUser::factory()->create();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'incorrect'])
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'Invalid credentials']);
    }

    public function test_login_returns_401_for_web_account_credentials(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'Invalid credentials']);
    }

    public function test_login_returns_401_for_malformed_credentials(): void
    {
        $this->postJson('/api/login', ['email' => ['first@example.test'], 'password' => 'sample'])
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'Invalid credentials']);
    }

    #[TestWith(['GET', '/api/me'])]
    #[TestWith(['POST', '/api/logout'])]
    public function test_protected_requests_return_401_without_a_token(string $method, string $path): void
    {
        $this->json($method, $path)->assertUnauthorized();
    }

    private function resetApiAuthentication(): void
    {
        // Feature tests reuse the application across requests.
        Auth::forgetGuards();
        app(JWT::class)->unsetToken();
    }
}
