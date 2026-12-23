<?php

namespace Tests\Feature;

use App\Models\User;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use Tests\TestCase;

class TeacherAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private MockHandler $aws;

    private const SUBJECT = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/', 'cognito.region' => 'eu-west-2',
            'cognito.pool_id' => 'eu-west-2_TEST', 'cognito.client_id' => 'testclient', 'cognito.client_secret' => null]);
        $this->teacher = User::factory()->create();
        DB::table('cognito_identities')->insert(['user_id' => $this->teacher->id, 'subject' => self::SUBJECT,
            'issuer' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST']);
        $this->aws = new MockHandler;
        $this->app->instance(CognitoIdentityProviderClient::class, new CognitoIdentityProviderClient([
            'version' => 'latest', 'region' => 'eu-west-2', 'credentials' => false, 'handler' => $this->aws,
        ]));
    }

    private function login(string $subject = self::SUBJECT): void
    {
        $this->aws->append(new Result(['AuthenticationResult' => ['AccessToken' => 'testToken']]),
            new Result(['UserAttributes' => [['Name' => 'sub', 'Value' => $subject]]]));
    }

    public function test_edited_name_survives_the_next_rsl_login(): void
    {
        $this->actingAsCognito($this->teacher)->postJson('/api/v1/account/name', ['first_name' => 'New', 'last_name' => 'Name'])->assertOk();
        $user = app(UserResolver::class)->resolve(new VerifiedIdentity([
            'iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST',
            'sub' => self::SUBJECT, 'email' => $this->teacher->email,
            'email_verified' => true, 'name' => 'Original Name',
        ]));
        $this->assertSame('New Name', $user->name);
    }

    public function test_account_updates_require_the_linked_identity(): void
    {
        $this->getJson('/api/v1/account')->assertUnauthorized();
        $this->actingAsCognito($this->teacher)->getJson('/api/v1/account')->assertExactJson($this->teacher->only('name', 'email', 'first_name', 'last_name'));
        $this->postJson('/api/v1/account/name', ['first_name' => 'Sam'])->assertJsonValidationErrors('last_name');
        $this->postJson('/api/v1/account/name', ['last_name' => 'Green'])->assertJsonValidationErrors('first_name');
        $this->postJson('/api/v1/account/name', ['first_name' => 'New', 'last_name' => 'Name'])->assertOk();
        $this->assertTrue((bool) $this->teacher->fresh()->has_local_name);
        $this->postJson('/api/v1/account/email', ['email' => 'test@example.com'])->assertJsonValidationErrors('current_password');
        $this->postJson('/api/v1/account/password', [])->assertJsonValidationErrors('current_password');
        $this->assertSame('New Name', $this->teacher->fresh()->name);
        $this->login();
        $this->aws->append(new Result);
        $this->postJson('/api/v1/account/password', ['current_password' => 'example', 'password' => 'New-Password123', 'password_confirmation' => 'New-Password123'])->assertOk();
        $this->assertSame('ChangePassword', $this->aws->getLastCommand()->getName());
    }

    public function test_email_requires_verification_and_deletion_requires_confirmation(): void
    {
        $this->actingAsCognito($this->teacher);
        $this->login();
        $this->aws->append(new Result);
        $this->postJson('/api/v1/account/email', ['current_password' => 'example', 'email' => 'new@example.com'])->assertOk();
        $this->assertNotSame('new@example.com', $this->teacher->fresh()->email);
        $this->aws->append(new Result, new Result(['UserAttributes' => [
            ['Name' => 'sub', 'Value' => self::SUBJECT], ['Name' => 'email', 'Value' => 'new@example.com'],
            ['Name' => 'email_verified', 'Value' => 'true'],
        ]]));
        $this->postJson('/api/v1/account/verify-email', ['code' => '123456'])->assertOk();
        $this->assertSame('new@example.com', $this->teacher->fresh()->email);
        $this->postJson('/api/v1/account/delete', ['current_password' => 'example'])->assertUnprocessable();
        $this->postJson('/api/v1/account/delete', ['confirmation' => 'DELETE', 'reasons' => ['other']])->assertOk();
        $this->assertDatabaseCount('account_exit_counts', 1);
        $this->assertModelMissing($this->teacher);
        $this->assertGuest();
    }

    public function test_deletion_keeps_the_sso_link_detached_and_counts_only_valid_feedback(): void
    {
        $this->actingAsCognito($this->teacher);
        $data = ['confirmation' => 'DELETE'];
        $this->postJson('/api/v1/account/delete', $data)->assertJsonValidationErrors('reasons');
        $this->postJson('/api/v1/account/delete', $data + ['reasons' => ['cost', 'cost']])->assertJsonValidationErrors('reasons.0');
        $this->postJson('/api/v1/account/delete', $data + ['reasons' => ['unrecognised']])->assertJsonValidationErrors('reasons.0');
        $this->postJson('/api/v1/account/delete', ['confirmation' => 'delete', 'current_password' => 'example'])->assertJsonValidationErrors('confirmation');
        $this->assertModelExists($this->teacher);
        $this->postJson('/api/v1/account/delete', $data + ['reasons' => ['fully_booked', 'cost']])->assertOk();
        $this->assertDatabaseHas('account_exit_counts', ['reason' => 'cost', 'total' => 1]);
        $this->assertNull($this->aws->getLastCommand());
        $this->assertDatabaseHas('cognito_identities', ['subject' => self::SUBJECT, 'user_id' => null]);
        $this->assertDatabaseHas('account_exit_counts', ['reason' => 'fully_booked', 'total' => 1]);
    }

    public function test_delegated_deletion_removes_only_the_selected_teacher_and_preserves_admin_login(): void
    {
        $this->teacher->assignRole(\Spatie\Permission\Models\Role::findOrCreate('teacher', 'web'));
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('administrator', 'web'));
        $subject = '22222222-2222-2222-2222-222222222222';
        DB::table('cognito_identities')->insert(['user_id' => $admin->id, 'subject' => $subject,
            'issuer' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST']);
        $this->actingAsCognito($admin)->withSession(['cognito.authenticated.subject' => $subject]);
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        $this->postJson('/api/v1/admin-users/view-as', ['teacher' => $this->teacher->id])->assertOk();
        $nonce = $this->getJson('/api/v1/home')->json('teacherView');
        $headers = ['X-Teacher-View' => $nonce];
        $this->postJson('/api/v1/account/name', ['first_name' => 'Guest', 'last_name' => 'Teacher'], $headers)->assertOk();
        $this->assertSame('Guest Teacher', $this->teacher->fresh()->name);
        $url = '/api/v1/account/delete';
        $data = ['teacher_id' => $this->teacher->id, 'confirmation' => 'DELETE', 'reasons' => ['other']];
        $this->postJson($url, $data)->assertConflict();
        $this->postJson($url, ['teacher_id' => $admin->id] + $data, $headers)->assertConflict();
        $this->postJson($url, ['confirmation' => ''] + $data, $headers)->assertUnprocessable();
        $this->assertModelExists($this->teacher);
        $this->postJson($url, $data, $headers)->assertOk()->assertJsonPath('returnToAdmin', true);
        $this->assertModelMissing($this->teacher);
        $this->assertModelExists($admin);
        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('cognito_identities', ['subject' => $subject, 'user_id' => $admin->id]);
        $this->assertDatabaseHas('cognito_identities', ['subject' => self::SUBJECT, 'user_id' => null]);
        $this->assertNull($this->aws->getLastCommand());
        $this->getJson('/api/v1/home')->assertJsonPath('canViewAdministration', true)->assertJsonPath('name', $admin->name);
        $this->postJson($url, $data, $headers)->assertConflict();
        $this->assertModelExists($admin);
    }

    public function test_a_different_sso_subject_cannot_delete_the_account(): void
    {
        $this->actingAsCognito($this->teacher)->withSession(['cognito.authenticated.subject' => 'other']);
        $this->postJson('/api/v1/account/delete', ['confirmation' => 'DELETE'])->assertForbidden();
        $this->assertModelExists($this->teacher);
    }

    public function test_workspace_redirects_to_the_website(): void
    {
        $this->get('/dashboard')->assertRedirect('http://localhost:3000/rsl-awards/');
        $this->get('/settings/security')->assertRedirect('http://localhost:3000/rsl-awards/account-settings');
        $this->actingAsCognito($this->teacher);
        $this->get('/settings/profile')->assertRedirect('http://localhost:3000/rsl-awards/account-settings');
        $this->get('/dashboard')->assertRedirect('http://localhost:3000/rsl-awards/');
        $this->get('/preview/dashboard')->assertRedirect('http://localhost:3000/rsl-awards/');
    }
}
