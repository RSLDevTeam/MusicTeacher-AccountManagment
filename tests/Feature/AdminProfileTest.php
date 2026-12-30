<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_commission_credentials_are_encrypted_and_admin_only(): void
    {
        $this->withConfirmedCognitoSetup();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $teacher = User::factory()->create();
        $url = '/api/v1/admin-users/credentials';
        $fields = ['username' => 'example', 'password' => 'fixture-password'];
        $data = ['user' => $teacher->id] + $fields;
        $this->actingAsCognito($admin)->postJson($url, $data)->assertForbidden();
        $teacher->assignRole(Role::findOrCreate('commission', 'web'));
        $this->postJson($url, $data)->assertExactJson(['saved' => true]);
        $this->assertStringNotContainsString('fixture-password', DB::table('community_credentials')->value('credentials'));
        $this->getJson($url.'?user='.$teacher->id)->assertExactJson(['fields' => $fields]);
        $this->actingAsCognito($teacher)->getJson($url.'?user='.$teacher->id)->assertForbidden();
        $this->postJson($url, $data)->assertForbidden();
    }

    public function test_switching_account_types_preserves_the_listing_without_granting_administrator_access(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $user = User::factory()->create();
        $id = DB::table('imported_teacher_profiles')->insertGetId([
            'guid' => (string) Str::uuid(), 'email' => $user->email, 'slug' => 'alex-piano',
            'user_id' => $user->id, 'draft' => json_encode(['bio' => 'Keep this', 'visibility' => 'show']),
        ]);
        $this->actingAsCognito($admin);
        $url = '/api/v1/admin-users/roles';
        $data = ['user' => $user->id, 'roles' => ['commission']];
        $this->postJson($url, $data + ['accountType' => 'school'])->assertJsonPath('accountType', 'school');
        $this->actingAsCognito($user->fresh())->getJson('/api/v1/home')->assertJsonMissingPath('needsSchoolName')->assertJsonPath('accountType', 'school');
        $this->actingAsCognito($admin)->postJson($url, $data + ['accountType' => 'community'])->assertJsonPath('canViewAs', true);
        $this->actingAsCognito($user->fresh())->getJson('/api/v1/home')->assertJsonPath('teacherProfile', null)
            ->assertJsonPath('accountType', 'community')->assertJsonPath('canViewAdministration', false);
        $this->getJson('/api/v1/teacher-profile')->assertNotFound();
        $draft = json_decode(DB::table('imported_teacher_profiles')->where('id', $id)->value('draft'), true);
        $this->assertSame('Keep this', $draft['bio']);
        $this->assertSame('hide', $draft['visibility']);
    }

    public function test_admin_can_view_each_verified_account_type_without_a_teaching_profile(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $this->actingAsCognito($admin);
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        $url = '/api/v1/admin-users/view-as';
        foreach (['community', 'teacher', 'school'] as $type) {
            $member = User::factory()->create(['account_type' => $type]);
            $this->getJson('/api/v1/admin-users?id='.$member->id)->assertJsonPath('users.0.canViewAs', true);
            $this->postJson($url, ['teacher' => $member->id])->assertOk();
            $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('accountType', $type)
                ->assertJsonPath('teacherId', $member->id)->assertJsonPath('teacherProfile', null)
                ->assertJsonPath('canViewAdministration', false);
            $this->getJson('/api/v1/admin-users')->assertForbidden();
            $this->postJson($url, ['teacher' => null])->assertOk();
            $this->getJson('/api/v1/home')->assertJsonPath('canViewAdministration', true);
        }

        $unverified = User::factory()->create(['account_type' => 'community', 'email_verified_at' => null]);
        $this->getJson('/api/v1/admin-users?id='.$unverified->id)->assertJsonPath('users.0.canViewAs', false);
        $this->postJson($url, ['teacher' => $unverified->id])->assertForbidden();
    }

    public function test_view_as_scopes_reads_and_writes_without_changing_the_cognito_actor(): void
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $teacher = User::factory()->create();
        $id = DB::table('imported_teacher_profiles')->insertGetId([
            'wordpress_user_id' => 15, 'guid' => (string) Str::uuid(), 'email' => $teacher->email,
            'slug' => 'guest-teacher', 'user_id' => $teacher->id,
            'draft' => json_encode(['bio' => 'My private draft', 'latitude' => 0, 'longitude' => 2, 'visibility' => 'hide']),
        ]);
        foreach (['approved', 'pending'] as $status) {
            DB::table('teacher_profile_reviews')->insert(['profile_id' => $id, 'snapshot' => '{}', 'status' => $status]);
        }
        $post = DB::table('forum_posts')->insertGetId([
            'board_id' => DB::table('forum_boards')->value('id'), 'status' => 'published', 'author' => 'Teacher',
            'title' => 'Practising scales', 'body' => 'Any good exercises?', 'category' => 'Piano', 'created_at' => now(),
        ]);
        DB::table('forum_actions')->insert(['user_id' => $teacher->id, 'post_id' => $post, 'kind' => 'save']);
        $url = '/api/v1/admin-users/view-as';
        $this->actingAsCognito($teacher)->postJson($url, ['teacher' => $teacher->id])->assertForbidden();
        $this->actingAsCognito($admin);
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        $this->getJson('/api/v1/admin-users?q=guest-teacher')->assertOk()
            ->assertJsonPath('users.0.directoryId', 15)->assertJsonMissingPath('users.0.latitude')
            ->assertJsonPath('users.0.canViewAs', true)->assertJsonMissingPath('users.0.instruments');
        DB::table('forum_posts')->where('id', $post)->update(['pending_edit' => '{}']);
        $ticket = DB::table('support_tickets')->insertGetId(['user_id' => $teacher->id, 'subject' => 'Help']);
        $this->getJson('/api/v1/home')->assertJsonPath('work.profiles', true)
            ->assertJsonPath('work.comments', true)->assertJsonPath('work.support', true);
        DB::table('forum_posts')->where('id', $post)->update(['pending_edit' => null]);
        DB::table('support_tickets')->where('id', $ticket)->update(['status' => 'answered']);
        $this->getJson('/api/v1/home')->assertJsonPath('work.comments', false)->assertJsonPath('work.support', false);
        $roles = '/api/v1/admin-users/roles';
        $this->postJson($roles, ['user' => $teacher->id, 'roles' => ['admin']])->assertUnprocessable();
        $this->postJson($roles, ['user' => $admin->id, 'roles' => []])->assertForbidden();
        $this->postJson($roles, ['user' => $teacher->id, 'accountType' => 'teacher', 'roles' => ['commission']])->assertOk();
        $this->assertTrue($teacher->fresh()->hasRole('commission'));
        $this->postJson($roles, ['user' => $teacher->id, 'accountType' => 'administrator', 'roles' => []])->assertUnprocessable();
        $this->assertFalse($teacher->fresh()->can('view-dashboard'));
        $this->postJson($roles, ['user' => $teacher->id, 'roles' => []])->assertJsonPath('roles', []);
        $this->postJson($url, ['teacher' => $admin->id])->assertForbidden();
        $this->postJson($url, ['teacher' => $teacher->id])->assertOk();
        $this->postJson($url, ['teacher' => $teacher->id])->assertConflict();
        $nonce = $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('name', $teacher->name)
            ->assertJsonPath('teacherProfile.slug', 'guest-teacher')->assertJsonPath('canViewAdministration', false)
            ->assertJsonPath('teacherId', $teacher->id)->json('teacherView');
        $this->getJson('/api/v1/teacher-profile')->assertOk()->assertJsonPath('draft.bio', 'My private draft');
        $this->getJson('/api/v1/forum?dashboard=1&view=saved')->assertOk()->assertJsonPath('posts.0.id', $post);
        $this->getJson('/api/v1/forum?view=review')->assertForbidden();
        $this->getJson('/api/v1/admin-users')->assertForbidden();
        $headers = ['X-Teacher-View' => $nonce];
        $this->postJson('/api/v1/account/delete')->assertConflict();
        $this->postJson('/api/v1/account/password', [], $headers)->assertForbidden();
        $this->postJson('/api/v1/feedback/status', [], $headers)->assertForbidden();
        $this->postJson('/api/v1/forum', ['action' => 'approve', 'post' => $post], $headers)->assertForbidden();
        $save = ['action' => 'save', 'post' => $post, 'enabled' => false];
        $this->postJson('/api/v1/forum', $save)->assertConflict();
        $this->postJson('/api/v1/forum', $save, $headers)->assertOk();
        $this->assertDatabaseMissing('forum_actions', ['user_id' => $teacher->id, 'post_id' => $post, 'kind' => 'save']);
        $this->assertAuthenticatedAs($admin);
        $this->postJson($url, ['teacher' => null])->assertOk();
        $this->getJson('/api/v1/forum?dashboard=1&view=saved')->assertOk()->assertJsonCount(0, 'posts');
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('name', $admin->name)->assertJsonMissingPath('teacherView');
        $this->postJson('/api/v1/forum', $save, $headers)->assertConflict();
        $this->postJson($url, ['teacher' => $teacher->id])->assertOk();
        $this->postJson('/api/v1/forum', $save, $headers)->assertConflict();
        $current = $this->getJson('/api/v1/home')->json('teacherView');
        $this->travel(21)->minutes();
        $this->postJson('/api/v1/forum', $save, ['X-Teacher-View' => $current])->assertConflict();
        $this->getJson('/api/v1/home')->assertJsonPath('canViewAdministration', true);
    }

    public function test_only_admins_can_edit_their_own_internal_profile_and_cannot_self_delete(): void
    {
        $this->withConfirmedCognitoSetup();
        Storage::fake('local');
        $url = '/api/v1/admin-profile';
        $admin = User::factory()->create();
        $this->actingAsCognito($admin)->postJson($url, ['handle' => 'piano'])->assertForbidden();
        $this->getJson('/api/v1/admin-users')->assertForbidden();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $this->getJson('/api/v1/admin-users?q='.urlencode($admin->email))->assertOk()
            ->assertJsonPath('users.0.admin', true)->assertJsonMissingPath('users.0.password')->assertJsonMissingPath('users.0.draft');
        config(['app.founder_id' => $admin->id]);
        $this->postJson($url, ['handle' => 'admin'])->assertUnprocessable();
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $this->postJson($url, ['handle' => 'piano', 'photo' => UploadedFile::fake()->createWithContent('photo.png', $image), 'cover' => UploadedFile::fake()->createWithContent('cover.png', $image)])
            ->assertOk()->assertJson(['handle' => 'piano', 'hasPhoto' => true, 'hasCover' => true, 'title' => 'Founder & CEO']);
        $this->get($url.'/photo')->assertOk();
        $this->getJson('/api/v1/teacher-profile')->assertForbidden();
        $this->postJson('/api/v1/account/delete')->assertForbidden();
        $this->deleteJson(route('profile.destroy'))->assertForbidden();
        $this->assertDatabaseCount('imported_teacher_profiles', 0);
        $other = User::factory()->create();
        $other->assignRole('administrator');
        $this->actingAsCognito($other)->get($url.'/photo')->assertNotFound();
        $this->postJson($url, ['handle' => 'piano'])->assertUnprocessable();
    }
}
