<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\WebsiteSettings;
use Spatie\Permission\Models\Role;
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
            'cognito.broker_compatibility' => false,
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

    public function test_a_busy_session_returns_a_retry_response_until_its_lock_is_released(): void
    {
        config(['session.block_wait_seconds' => 0]);
        $this->withSession([]);
        $sessionId = $this->app['session']->getId();
        $this->withCookie(config('session.cookie'), $sessionId);
        $lock = Cache::store('file')->lock('session:'.$sessionId, 120);
        $this->assertTrue($lock->get());

        try {
            $this->get(route('login'))
                ->assertServiceUnavailable()
                ->assertHeader('Retry-After', '2')
                ->assertSee('This session is busy.');

            $this->withCredentials()->getJson(route('login'))
                ->assertServiceUnavailable()
                ->assertHeader('Retry-After', '2')
                ->assertJsonPath('message', 'This session is busy. Wait a moment, then try again.');
        } finally {
            $lock->release();
        }

        $this->get(route('login'))->assertRedirect(route('cognito.login'));
    }

    public function test_broker_compatibility_authenticates_without_a_nonce(): void
    {
        config([
            'cognito.broker_compatibility' => true,
            'cognito.client_secret' => 'broker-test-secret',
        ]);

        $this->completeLogin()->assertRedirect('/dashboard');

        $this->assertAuthenticated();
        $this->assertDatabaseCount('cognito_identities', 1);
        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://test.auth.eu-west-2.amazoncognito.com/oauth2/token'
            && ! array_key_exists('code_verifier', $request->data())
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('testclient:broker-test-secret')));
    }

    public function test_verified_cognito_login_creates_a_local_account_and_session(): void
    {
        $this->withConfirmedCognitoSetup();
        $oldSession = $this->app['session']->getId();

        $response = $this->completeLogin();

        $response->assertRedirect('/dashboard');
        $response->assertSessionHas('cognito.authenticated.user', (string) Auth::id());
        $response->assertSessionHas('cognito.authenticated.guard', 'web');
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

        $this->get(route('appearance.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.email', 'teacher@example.test'));
    }

    public function test_saving_cognito_settings_redirects_directly_to_the_dashboard(): void
    {
        $this->app->useEnvironmentPath($this->directory);
        $this->app->useBootstrapPath($this->directory);
        Gate::define('cognito-manage-settings', fn (User $user): bool => true);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $settings = app(WebsiteSettings::class);
        $values = array_replace($settings->values(), [
            'public_paths' => [],
            'public_routes' => [],
            'blocked_roles' => [],
        ]);

        $this->actingAsCognito($user)->post(route('cognito.settings.update'), $values)
            ->assertRedirectToRoute('dashboard')
            ->assertSessionHas('status');
        $this->assertFileExists($this->app->environmentFilePath());
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('auth.user.id', $user->id));
    }

    public function test_invalid_cognito_settings_return_to_the_settings_page(): void
    {
        Gate::define('cognito-manage-settings', fn (User $user): bool => true);

        $this->actingAsCognito(User::factory()->create())->post(route('cognito.settings.update'))
            ->assertRedirectToRoute('cognito.settings')
            ->assertSessionHasErrors('region');
    }

    public function test_login_preserves_a_same_app_intended_page(): void
    {
        config(['cognito.first_login_redirect' => '/settings/profile']);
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
        config(['cognito.first_login_redirect' => '/settings/profile']);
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

    public function test_returning_cognito_user_receives_the_mapped_local_role(): void
    {
        config([
            'cognito.roles.enabled' => true,
            'cognito.roles.map' => ['instructor' => ['teacher']],
            'cognito.frontend_teacher_profile' => 'http://localhost:3000',
        ]);
        $role = Role::findOrCreate('teacher', 'web');
        $user = User::factory()->create();
        $this->link($user);

        $this->withSession(['url.intended' => '/dashboard']);

        $this->completeLogin(['custom:user_role' => 'instructor'])
            ->assertRedirect('http://localhost:3000')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertDatabaseHas('cognito_identities', ['user_id' => $user->id, 'last_roles' => '["instructor"]']);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $role->id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
    }

    public function test_admin_login_goes_to_the_dashboard_even_when_the_user_also_teaches(): void
    {
        config(['cognito.frontend_teacher_profile' => 'http://localhost:3000']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'), Role::findOrCreate('teacher', 'web'));
        $this->link($user);
        $this->withSession(['url.intended' => '/settings/appearance']);

        $this->completeLogin()->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_sign_in_opens_profile_check_only_for_the_latest_requested_changes(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $user = User::factory()->create();
        $this->link($user);
        $profile = DB::table('imported_teacher_profiles')->insertGetId([
            'wordpress_user_id' => 991, 'guid' => (string) Str::uuid(), 'email' => $user->email,
            'slug' => 'teacher-guide', 'user_id' => $user->id,
        ]);
        $row = ['profile_id' => $profile, 'snapshot' => '{}'];
        DB::table('teacher_profile_reviews')->insert($row + ['status' => 'changes_requested']);
        $this->get(route('musicteacher.login', ['forum' => '42']));
        $this->completeLogin()->assertRedirect('http://localhost:3000/rsl-awards/profile-check?forum=42');
        $this->getJson(route('musicteacher.home'))->assertOk();
    }

    public function test_resubmitted_profile_skips_the_guide(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $user = User::factory()->create();
        $this->link($user);
        $profile = DB::table('imported_teacher_profiles')->insertGetId([
            'wordpress_user_id' => 991, 'guid' => (string) Str::uuid(), 'email' => $user->email,
            'slug' => 'teacher-guide', 'user_id' => $user->id,
        ]);
        $row = ['profile_id' => $profile, 'snapshot' => '{}'];
        DB::table('teacher_profile_reviews')->insert($row + ['status' => 'changes_requested']);
        DB::table('teacher_profile_reviews')->insert($row + ['status' => 'pending']);
        $this->get(route('musicteacher.login'));
        $this->completeLogin()->assertRedirect('http://localhost:3000/rsl-awards/');
    }

    public function test_teacher_registration_intent_survives_sign_in(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $this->get(route('musicteacher.login', ['intent' => 'teacher']))->assertRedirect('/cognito/login');
        $this->completeLogin(['custom:user_role' => 'instructor'])
            ->assertRedirect('http://localhost:3000/rsl-awards/onboarding?type=teacher');
        $this->getJson(route('musicteacher.home'))->assertJsonPath('chooseType', true)
            ->assertJsonPath('suggestion', 'teacher')->assertJsonPath('accountType', 'community');
        $this->assertDatabaseCount('imported_teacher_profiles', 0);
    }

    public function test_new_forum_member_must_choose_a_type_before_returning_to_the_thread(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $this->get(route('musicteacher.login', ['forum' => '42']));
        $this->completeLogin(['custom:user_role' => 'parent'])->assertRedirect('http://localhost:3000/rsl-awards/onboarding?forum=42');
        $this->getJson(route('musicteacher.home'))->assertJsonPath('requiresChoice', true);
    }

    public function test_forum_login_returns_to_the_requested_discussion(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $this->link(User::factory()->create());
        $this->get(route('musicteacher.login', ['forum'=>'42']))->assertRedirect('/cognito/login');
        $this->completeLogin()->assertRedirect('http://localhost:3000/forums/42');
    }

    public function test_musicteacher_sign_in_returns_administrators_to_the_frontend_home(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('administrator', 'web'));
        $this->link($user);

        $this->get(route('musicteacher.login'))->assertRedirect('/cognito/login');
        $this->completeLogin()->assertRedirect('http://localhost:3000/rsl-awards/');
        config(['app.founder_id' => null]);
        $this->assertNotNull(DB::table('cognito_identities')->where('user_id', $user->id)->value('last_login_at'));
        $this->getJson(route('musicteacher.home'))->assertExactJson([
            'name' => $user->fresh()->name,
            'canViewAdministration' => true,
            'csrfToken' => session()->token(),
            'teacherProfile' => null,
            'forumImpact' => null,
            'work' => ['profiles' => false, 'comments' => false, 'support' => false, 'features' => false],
            'adminProfile' => ['handle' => null, 'hasPhoto' => false, 'hasCover' => false, 'title' => 'MusicTeacher.com team'],
        ]);
    }

    public function test_imported_teacher_profile_links_once_and_survives_an_email_change(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $profile = [
            'wordpress_user_id' => 312,
            'email' => 'Teacher@example.test',
            'slug' => 'example-teacher',
        ];
        $file = $this->directory.'/teacher-import.json';
        file_put_contents($file, json_encode([$profile], JSON_THROW_ON_ERROR));
        $this->artisan('musicteacher:import-teacher-profiles', ['file' => $file])->assertSuccessful();
        $guid = DB::table('imported_teacher_profiles')->where('wordpress_user_id', 312)->value('guid');
        $this->assertTrue(Str::isUuid($guid));
        $this->artisan('musicteacher:import-teacher-profiles', ['file' => $file])->assertSuccessful();
        $this->assertDatabaseCount('imported_teacher_profiles', 1);

        $this->get(route('musicteacher.login'));
        $this->completeLogin()->assertRedirect('http://localhost:3000/rsl-awards/');
        $userId = auth()->id();
        $this->getJson(route('musicteacher.home'))->assertJsonPath('teacherProfile.guid', $guid)->assertJsonMissingPath('chooseType');

        $resolver = app(UserResolver::class);
        $claims = [
            'iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
            'sub' => '11111111-1111-1111-1111-111111111111',
            'email' => 'new-address@example.test',
            'email_verified' => true,
        ];
        $returningUser = $resolver->resolve(new VerifiedIdentity($claims));
        $this->assertSame($userId, $returningUser->getAuthIdentifier());

        $secondUser = $resolver->resolve(new VerifiedIdentity(array_replace($claims, [
            'sub' => '22222222-2222-2222-2222-222222222222',
            'email' => $profile['email'],
        ])));
        $this->assertDatabaseMissing('imported_teacher_profiles', ['user_id' => $secondUser->getAuthIdentifier()]);
        $this->assertDatabaseHas('imported_teacher_profiles', ['guid' => $guid, 'user_id' => $userId]);
    }

    public function test_musicteacher_logout_ends_the_shared_session_and_returns_to_the_public_site(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);

        $this->get(route('musicteacher.login'));
        $this->completeLogin();
        $this->post(route('musicteacher.logout'))
            ->assertRedirect('https://test.auth.eu-west-2.amazoncognito.com/logout?client_id=testclient&logout_uri=http%3A%2F%2Flocalhost%2Fcognito%2Fsigned-out');
        $this->assertGuest();
        $this->get(route('cognito.signed-out'))->assertRedirect('http://localhost:3000/');
        $this->getJson(route('musicteacher.home'))->assertUnauthorized();
    }

    public function test_musicteacher_home_requires_sign_in_and_supports_users_without_admin_access(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);

        $this->getJson(route('musicteacher.home'))->assertUnauthorized();
        $this->get(route('musicteacher.login'))->assertRedirect('/cognito/login');
        $this->completeLogin()->assertRedirect('http://localhost:3000/rsl-awards/');
        $this->getJson(route('musicteacher.home'))->assertJsonPath('canViewAdministration', false);
        $this->get(route('dashboard'))->assertRedirect('http://localhost:3000/rsl-awards/');
    }

    public function test_the_mapped_administrator_role_can_open_the_dashboard_after_login(): void
    {
        $this->withConfirmedCognitoSetup();
        config([
            'cognito.roles.enabled' => true,
            'cognito.roles.map' => ['administrator' => ['administrator']],
        ]);
        Role::findOrCreate('administrator', 'web');

        $this->completeLogin(['custom:user_role' => 'administrator'])->assertRedirectToRoute('dashboard');

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_teacher_login_reports_if_the_profile_url_is_unavailable(): void
    {
        config(['cognito.frontend_teacher_profile' => null]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('teacher', 'web'));
        $this->link($user);

        $this->completeLogin()->assertServiceUnavailable()->assertHeaderMissing('Location');
    }

    public function test_new_accounts_use_the_configured_first_login_redirect(): void
    {
        config(['cognito.first_login_redirect' => '/settings/profile']);

        $this->completeLogin()->assertRedirect('/settings/profile');

        $this->assertAuthenticated();
        $this->assertDatabaseCount('users', 1);
    }

    /** @return array<string, array{string}> */
    public static function blockedRoles(): array
    {
        return [
            'single role' => ['student'],
            'multiple roles' => ['staff, student'],
        ];
    }

    #[DataProvider('blockedRoles')]
    public function test_blocked_roles_cannot_provision_or_authenticate(string $role): void
    {
        config(['cognito.blocked_roles' => ['student']]);

        $this->completeLogin(['custom:user_role' => $role])->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('cognito_identities', 0);
    }

    public function test_role_blocking_is_case_sensitive(): void
    {
        config(['cognito.blocked_roles' => ['student']]);

        $this->completeLogin(['custom:user_role' => 'Student'])->assertRedirect('/dashboard');

        $this->assertAuthenticated();
    }

    /** @return array<string, array{string}> */
    public static function privatePages(): array
    {
        return [
            'dashboard' => ['/dashboard'],
            'settings' => ['/settings'],
            'profile' => ['/settings/profile'],
            'security' => ['/settings/security'],
            'appearance' => ['/settings/appearance'],
            'verification' => ['/email/verify'],
        ];
    }

    #[DataProvider('privatePages')]
    public function test_a_local_session_without_cognito_proof_cannot_access_private_pages(string $path): void
    {
        $this->actingAs(User::factory()->create())->get($path)
            ->assertRedirect(route('cognito.login'));
    }

    public function test_a_local_session_cannot_update_profile_information(): void
    {
        $user = User::factory()->create(['name' => 'Original name', 'email' => 'original@example.test']);

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => 'Changed', 'email' => 'changed@example.test',
        ])->assertRedirect(route('cognito.login'));

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Original name', 'email' => 'original@example.test']);
    }

    public function test_cognito_proof_cannot_be_reused_for_another_local_user(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAsCognito($owner)->actingAs($other)->getJson(route('dashboard'))
            ->assertUnauthorized()->assertExactJson(['error' => 'cognito_authentication_required']);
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
            ->assertConflict()->assertHeader('X-Inertia-Location', route('cognito.login'));

        $this->assertGuest();
    }

    public function test_browser_logout_redirects_to_login_without_remote_configuration(): void
    {
        config(['cognito.domain' => '']);
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('cognito.login'));

        $this->assertGuest();
    }

    public function test_signed_out_return_redirects_to_login(): void
    {
        $this->get(route('cognito.signed-out'))->assertRedirect(route('cognito.login'));

        $this->assertGuest();
        Http::assertNothingSent();
    }

    /** @return array<string, string> */
    private function beginLogin(): array
    {
        $response = $this->get(route('cognito.login'))->assertRedirect();
        $this->assertSame('/login', parse_url($response->headers->get('Location'), PHP_URL_PATH));
        $this->assertStringContainsString('scope=openid+email+profile', $response->headers->get('Location'));
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());

        $this->assertSame('testclient', $params['client_id']);

        if (config('cognito.broker_compatibility')) {
            $this->assertArrayNotHasKey('nonce', $params);
            $this->assertArrayNotHasKey('code_challenge', $params);
            $this->assertArrayNotHasKey('code_challenge_method', $params);
        } else {
            $this->assertArrayHasKey('nonce', $params);
            $this->assertSame('S256', $params['code_challenge_method']);
        }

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
        $tokenClaims = [
            'iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
            'sub' => '11111111-1111-1111-1111-111111111111',
            'aud' => 'testclient', 'token_use' => 'id',
            'iat' => now()->timestamp, 'exp' => now()->addMinutes(5)->timestamp,
            'email' => 'Teacher@example.test',
            'email_verified' => true, 'name' => 'Music Teacher',
        ];
        if (isset($params['nonce'])) {
            $tokenClaims['nonce'] = $params['nonce'];
        }
        $token = JWT::encode(array_replace($tokenClaims, $claims), $private, 'RS256', 'test-key');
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
