<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class CognitoAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00 UTC'));
        $this->directory = sys_get_temp_dir().'/musicteacher-cognito-'.Str::uuid();
        File::ensureDirectoryExists($this->directory.'/sessions');
        config([
            'app.url' => 'http://localhost',
            'inertia.ssr.enabled' => false,
            'cognito.region' => 'eu-west-2',
            'cognito.pool_id' => 'eu-west-2_TEST',
            'cognito.domain' => 'test.auth.eu-west-2.amazoncognito.com',
            'cognito.client_id' => 'testclient',
            'cognito.client_secret' => '',
            'cognito.callback_uri' => 'http://localhost/cognito/callback',
            'cognito.logout_uri' => 'http://localhost/cognito/signed-out',
            'cognito.allow_local_http' => true,
            'cognito.fallback' => '/dashboard',
            'cognito.cache_store' => 'file',
            'cache.stores.file.path' => $this->directory.'/cache',
            'cache.stores.file.lock_path' => $this->directory.'/locks',
            'session.driver' => 'file',
            'session.files' => $this->directory.'/sessions',
            'session.block_store' => 'file',
        ]);
        $this->app->instance(ClockInterface::class, new class implements ClockInterface
        {
            public function now(): \DateTimeImmutable
            {
                return CarbonImmutable::now();
            }
        });
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_login_redirects_to_cognito(): void
    {
        $this->get(route('login'))->assertRedirect(route('cognito.login'));
    }

    public function test_verified_cognito_login_creates_a_local_account_and_session(): void
    {
        $oldSession = $this->app['session']->getId();

        $response = $this->completeLogin();

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticated();
        $this->assertNotSame($oldSession, $this->app['session']->getId());
        $this->assertDatabaseHas('users', ['email' => 'teacher@example.test', 'name' => 'Music Teacher']);
        $this->assertDatabaseHas('cognito_identities', [
            'issuer' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
            'subject' => '11111111-1111-1111-1111-111111111111',
            'user_id' => Auth::id(),
        ]);
        $this->assertTrue(Auth::user()->hasVerifiedEmail());
        Http::assertSentCount(2);

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.email', 'teacher@example.test'));
    }

    public function test_login_preserves_a_same_app_intended_page(): void
    {
        $this->withSession(['url.intended' => 'http://localhost/settings/appearance']);

        $this->completeLogin()->assertRedirect('/settings/appearance');
    }

    public function test_login_rejects_an_external_intended_page(): void
    {
        $this->withSession(['url.intended' => 'http://localhost.evil.test/stolen']);

        $this->completeLogin()->assertRedirect('/dashboard');
    }

    public function test_repeat_login_updates_the_linked_profile_without_replacing_its_password(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test']);
        $password = $user->password;
        $this->link($user);

        $this->completeLogin()->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertSame($password, $user->fresh()->password);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'teacher@example.test', 'name' => 'Music Teacher']);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('cognito_identities', 1);
    }

    public function test_an_existing_email_cannot_be_claimed_by_cognito(): void
    {
        $user = User::factory()->create(['email' => 'Teacher@example.test']);

        $this->completeLogin()->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('cognito_identities', 0);
        $this->assertSame('Teacher@example.test', $user->fresh()->email);
    }

    public function test_a_linked_identity_cannot_take_another_users_email(): void
    {
        $user = User::factory()->create(['email' => 'original@example.test']);
        User::factory()->create(['email' => 'teacher@example.test']);
        $this->link($user);

        $this->completeLogin()->assertForbidden();

        $this->assertGuest();
        $this->assertSame('original@example.test', $user->fresh()->email);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidEmails(): array
    {
        return [
            'unverified' => [['email_verified' => false]],
            'missing verification' => [['email_verified' => null]],
            'invalid email' => [['email' => 'invalid']],
        ];
    }

    #[DataProvider('invalidEmails')]
    public function test_login_requires_a_verified_valid_email(array $claims): void
    {
        $this->completeLogin($claims)->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('cognito_identities', 0);
    }

    public function test_deleted_accounts_cannot_be_recreated_by_the_same_identity(): void
    {
        $user = User::factory()->create();
        $this->link($user);
        $user->delete();

        $this->completeLogin()->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('cognito_identities', ['user_id' => null]);
    }

    public function test_invalid_state_cannot_create_or_authenticate_a_user(): void
    {
        $this->beginLogin();

        $this->get(route('cognito.callback', ['state' => 'invalid', 'code' => 'secret-code']))
            ->assertForbidden()->assertDontSee('secret-code');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        Http::assertNothingSent();
    }

    public function test_unverifiable_token_cannot_create_a_user(): void
    {
        $this->completeLogin(['nonce' => 'wrong-nonce'])->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_inertia_logout_clears_the_session_and_visits_cognito(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['private' => 'value'])
            ->post(route('cognito.logout'), [], ['X-Inertia' => 'true'])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', 'https://test.auth.eu-west-2.amazoncognito.com/logout?client_id=testclient&logout_uri=http%3A%2F%2Flocalhost%2Fcognito%2Fsigned-out')
            ->assertSessionMissing('private');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_logout_still_ends_the_local_session_without_remote_configuration(): void
    {
        config(['cognito.domain' => '']);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('cognito.logout'), [], ['X-Inertia' => 'true'])
            ->assertConflict()->assertHeader('X-Inertia-Location', route('cognito.signed-out'));

        $this->assertGuest();
    }

    public function test_signed_out_page_does_not_automatically_start_login(): void
    {
        $this->get(route('cognito.signed-out'))->assertOk()->assertSee('Signed out');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    /** @return array<string, string> */
    private function beginLogin(): array
    {
        $response = $this->get(route('cognito.login'))->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());

        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame('testclient', $params['client_id']);

        return $params;
    }

    /** @param array<string, mixed> $claims
     * @return TestResponse<Response>
     */
    private function completeLogin(array $claims = []): TestResponse
    {
        $params = $this->beginLogin();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $token = JWT::encode(array_replace([
            'iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
            'sub' => '11111111-1111-1111-1111-111111111111',
            'aud' => 'testclient', 'token_use' => 'id',
            'iat' => now()->timestamp, 'exp' => now()->addMinutes(5)->timestamp,
            'nonce' => $params['nonce'], 'email' => 'Teacher@example.test',
            'email_verified' => true, 'name' => 'Music Teacher',
        ], $claims), $private, 'RS256', 'test-key');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://test.auth.eu-west-2.amazoncognito.com/oauth2/token' => Http::response(['id_token' => $token]),
            'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST/.well-known/jwks.json' => Http::response(['keys' => [[
                'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test-key',
                'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
            ]]]),
        ]);

        return $this->get(route('cognito.callback', ['state' => $params['state'], 'code' => 'valid-code']));
    }

    private function link(User $user): void
    {
        DB::table('cognito_identities')->insert([
            'issuer' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
            'subject' => '11111111-1111-1111-1111-111111111111',
            'user_id' => $user->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
