<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $this->withConfirmedCognitoSetup();
        config(['cognito.frontend_home' => 'http://localhost:3000/rsl-awards/']);
        Storage::fake('local');
        $user = User::factory()->create(['account_type' => 'undecided']);
        $this->actingAsCognito($user);

        return $user;
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('face.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    }

    public function test_view_as_changes_only_the_selected_members_type_and_onboarding_draft(): void
    {
        $member = $this->member();
        $this->postJson('/api/v1/onboarding', ['type' => 'community', 'full_name' => 'Alex Jones',
            'handle' => 'alex-jones', 'photo' => $this->photo()])->assertOk();
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('administrator', 'web'));
        $this->actingAsCognito($admin);
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        $this->postJson('/api/v1/admin-users/view-as', ['teacher' => $member->id])->assertOk();
        $headers = ['X-Teacher-View' => $this->getJson('/api/v1/home')->json('teacherView')];
        $this->get('/api/v1/member-photo')->assertOk();
        $change = ['from' => 'community', 'type' => 'school'];
        $this->postJson('/api/v1/onboarding/type', $change)->assertConflict();
        $this->postJson('/api/v1/onboarding/type', $change, $headers)->assertOk()->assertJsonPath('next', 'setup');
        $this->postJson('/api/v1/onboarding/draft', ['type' => 'school', 'instruments' => 'Guitar',
            'photo' => $this->photo()], $headers)->assertOk();
        $this->get('/api/v1/onboarding/photo/school')->assertOk();
        $this->getJson('/api/v1/home')->assertJsonPath('accountType', 'school')
            ->assertJsonPath('onboardingDrafts.school.instruments', 'Guitar');
        $this->assertSame('school', $member->fresh()->account_type);
        $this->assertSame($admin->account_type, $admin->fresh()->account_type);
        $this->assertNull($admin->fresh()->onboarding_drafts);
        $this->postJson('/api/v1/admin-users/view-as', ['teacher' => null])->assertOk();
        $this->postJson('/api/v1/onboarding/type', ['from' => 'school', 'type' => 'teacher'], $headers)->assertConflict();
    }

    public function test_unfinished_identity_is_private_and_resumes_by_type_until_setup(): void
    {
        $user = $this->member();
        $this->postJson('/api/v1/onboarding/type', ['type' => 'teacher'])->assertOk();
        $this->postJson('/api/v1/onboarding/draft', [
            'type' => 'teacher', 'instruments' => 'Guitar, Acoustic guitar', 'profile' => '1', 'photo' => $this->photo(),
        ])->assertOk();
        $this->postJson('/api/v1/onboarding/draft', ['type' => 'teacher', 'handle' => 'alex-jones'])->assertOk();
        $this->postJson('/api/v1/onboarding/type', ['type' => 'school'])->assertOk();
        $this->getJson('/api/v1/home')->assertJsonPath('onboardingDrafts.school.handle', 'alex-jones')
            ->assertJsonPath('onboardingDrafts.school.profile', true)
            ->assertJsonPath('onboardingDrafts.school.instruments', 'Guitar, Acoustic guitar')
            ->assertJsonPath('onboardingDrafts.school.hasPhoto', true)->assertJsonMissingPath('onboardingDrafts.school.photo');
        $this->get('/api/v1/onboarding/photo/teacher')->assertNotFound();
        $this->get('/api/v1/onboarding/photo/school')->assertOk();
        $this->assertDatabaseCount('imported_teacher_profiles', 0);
        $this->actingAsCognito(User::factory()->create());
        $this->get('/api/v1/onboarding/photo/school')->assertNotFound();
        $this->actingAsCognito($user->fresh());
        $this->postJson('/api/v1/onboarding', ['type' => 'teacher', 'handle' => 'alex-jones'])->assertOk();
        $this->assertNull($user->fresh()->onboarding_drafts);
        $this->postJson('/api/v1/onboarding/draft', ['type' => 'teacher'])->assertStatus(409);
    }

    public function test_switching_type_reuses_identity_and_keeps_the_listing_private(): void
    {
        $user = $this->member();
        $path = $this->photo()->store('teacher-profiles/test', 'local');
        $this->mock(\App\Services\TeacherProfileMedia::class)->shouldReceive('put')->once()->andReturn($path);
        $this->postJson('/api/v1/onboarding', ['type' => 'teacher', 'instruments' => 'Guitar',
            'full_name' => 'Alex Jones', 'handle' => 'alex-jones', 'photo' => $this->photo()])->assertOk();
        $url = '/api/v1/onboarding/type';
        $this->postJson($url, ['from' => 'school', 'type' => 'community'])->assertStatus(409);
        $this->postJson($url, ['from' => 'teacher', 'type' => 'community'])->assertOk()->assertJsonPath('next', 'dashboard');
        $this->getJson('/api/v1/home')->assertJsonPath('accountType', 'community')
            ->assertJsonPath('teacherProfile', null)->assertJsonPath('memberProfile.handle', 'alex-jones')
            ->assertJsonPath('memberProfile.hasPhoto', true);
        $this->get('/api/v1/member-photo')->assertOk();
        $this->getJson('/api/v1/teacher-profile')->assertNotFound();
        $this->postJson($url, ['from' => 'community', 'type' => 'school'])->assertOk()->assertJsonPath('next', 'listing');
        $this->getJson('/api/v1/home')->assertJsonMissingPath('needsSchoolName')->assertJsonPath('accountType', 'school');
        $this->postJson($url, ['from' => 'school', 'type' => 'teacher'])->assertOk();
        $this->getJson('/api/v1/teacher-profile')->assertJsonMissingPath('draft.school_name')
            ->assertJsonPath('draft.instruments', 'Guitar')->assertJsonPath('draft.visibility', 'hide');
        $this->postJson($url, ['from' => 'teacher', 'type' => 'school'])->assertJsonPath('next', 'listing');
        $this->getJson('/api/v1/teacher-profile')->assertJsonMissingPath('draft.school_name');
        $this->assertDatabaseCount('imported_teacher_profiles', 1);
        $this->assertDatabaseCount('teacher_profile_reviews', 0);
        $this->assertFalse($user->fresh()->can('view-dashboard'));
    }

    public function test_community_switch_preserves_an_imported_listing_without_granting_a_role(): void
    {
        $user = $this->member();
        $this->postJson('/api/v1/onboarding', ['type' => 'teacher', 'handle' => 'alex-jones'])->assertOk();
        DB::table('imported_teacher_profiles')->where('user_id', $user->id)->update(['wordpress_user_id' => 891]);
        $this->postJson('/api/v1/onboarding/type', ['from' => 'teacher', 'type' => 'community'])
            ->assertOk()->assertExactJson(['accountType' => 'community', 'next' => 'setup']);
        $this->assertDatabaseHas('imported_teacher_profiles', ['user_id' => $user->id, 'wordpress_user_id' => 891]);
        $this->assertDatabaseCount('teacher_profile_reviews', 0);
        $this->assertFalse($user->fresh()->hasRole('teacher'));
    }

    public function test_choice_is_required_and_can_be_changed_before_profile_setup(): void
    {
        $user = $this->member();
        $this->getJson('/api/v1/home')->assertJsonPath('requiresChoice', true);
        $this->postJson('/api/v1/onboarding/type', ['type' => 'admin'])->assertUnprocessable();
        foreach (['teacher', 'school', 'community'] as $type) {
            $this->postJson('/api/v1/onboarding/type', compact('type'))->assertOk();
            $user->refresh();
            $this->getJson('/api/v1/home')->assertJsonMissingPath('requiresChoice')->assertJsonPath('accountType', $type);
        }
        $this->assertDatabaseCount('imported_teacher_profiles', 0);
        $this->assertFalse($user->fresh()->can('view-dashboard'));
    }

    public function test_member_needs_photo_and_handle_and_can_update_without_creating_a_listing(): void
    {
        $user = $this->member();
        $this->getJson('/api/v1/home')->assertJsonPath('chooseType', true);
        $data = ['type' => 'community', 'handle' => 'music-lover'];
        $this->postJson('/api/v1/onboarding', $data)->assertUnprocessable();
        $this->postJson('/api/v1/onboarding', $data + ['photo' => $this->photo()])->assertOk()->assertJsonMissingPath('title');
        $user->refresh();
        $this->getJson('/api/v1/home')->assertJsonMissingPath('chooseType')->assertJsonPath('memberProfile.hasPhoto', true);
        $this->get('/api/v1/member-photo')->assertOk();
        $this->postJson('/api/v1/onboarding/type', ['type' => 'school'])->assertStatus(409);
        $this->postJson('/api/v1/onboarding', ['type' => 'community', 'handle' => 'music-fan'])->assertOk();
        $this->assertDatabaseCount('imported_teacher_profiles', 0);
        $this->assertFalse($user->fresh()->can('view-dashboard'));
        $this->postJson('/api/v1/onboarding', ['type' => 'teacher', 'handle' => 'music-fan'])->assertOk();
        $this->get('/api/v1/member-photo')->assertOk();
        $this->getJson('/api/v1/teacher-profile')->assertJsonPath('hasPhoto', false);
    }

    public function test_forum_photo_follows_the_visibility_of_its_post(): void
    {
        $user = $this->member();
        $data = ['type' => 'community', 'handle' => 'piano-fan', 'photo' => $this->photo()];
        $this->postJson('/api/v1/onboarding', $data + ['full_name' => 'Alex'])->assertUnprocessable();
        $this->postJson('/api/v1/onboarding', $data + ['full_name' => 'Alex Jones'])->assertOk();
        $this->assertSame('Jones', $user->fresh()->last_name);
        $id = $this->postJson('/api/v1/forum', ['action' => 'start', 'tags' => ['Piano'],
            'title' => 'Piano practice', 'body' => 'Where should I start?'])->assertCreated()->json('id');
        $this->get('/api/v1/public-forum/avatar/'.$id)->assertNotFound();
        $this->get('/api/v1/forum/avatar/'.$id)->assertOk();
        DB::table('forum_posts')->where('id', $id)->update(['status' => 'published']);
        $this->get('/api/v1/public-forum/avatar/'.$id)->assertOk();
        $this->getJson('/api/v1/public-forum?topic='.$id)->assertJsonPath('posts.0.community', true)->assertJsonPath('posts.0.memberHandle', 'piano-fan')
            ->assertJsonPath('posts.0.author', 'Alex Jones');
    }

    public function test_school_uses_teacher_fields_and_switching_preserves_pending_review(): void
    {
        $this->mock(\App\Services\TeacherProfileMedia::class)->shouldReceive('put')->once()->andReturn('portrait');
        $user = $this->member();
        $data = ['type' => 'school', 'handle' => 'bristol-music'];
        $data['full_name'] = 'Alex Jones';
        $data['instruments'] = 'Piano';
        $this->postJson('/api/v1/onboarding', $data + ['photo' => $this->photo()])->assertOk();
        $user->refresh();
        $this->getJson('/api/v1/home')->assertJsonPath('accountType', 'school')->assertJsonPath('needsEssentials', true);
        $this->getJson('/api/v1/teacher-profile')->assertJsonPath('hasPhoto', true)->assertJsonMissingPath('draft.school_name')
            ->assertJsonPath('draft.instruments', 'Piano')->assertJsonPath('draft.visibility', 'show')->assertJsonMissingPath('draft.terms_accepted')
            ->assertJsonMissingPath('draft.pilot_acknowledgement');
        $this->postJson('/api/v1/teacher-profile', [
            'terms_accepted' => true, 'pilot_acknowledgement' => true, 'instruments' => 'Piano',
            'formats' => ['online'], 'bio' => str_repeat('We offer beginner piano classes in small groups. ', 30),
            'currency' => 'GBP', 'prices' => [['minutes' => 30, 'amount_minor' => 3000]],
        ])->assertOk()->assertJsonPath('status', 'pending');
        $this->getJson('/api/v1/home')->assertJsonPath('needsEssentials', false);
        $this->postJson('/api/v1/onboarding/type', ['type' => 'teacher', 'from' => 'school'])->assertJsonPath('next', 'dashboard');
        $this->assertDatabaseHas('teacher_profile_reviews', ['status' => 'pending']);
        $snapshot = json_decode(DB::table('teacher_profile_reviews')->value('snapshot'), true);
        $this->assertSame('Alex Jones', $snapshot['account_name']);
        $this->assertSame('show', $snapshot['visibility']);
    }

    public function test_first_listing_can_resume_a_complete_draft_until_explicit_submission(): void
    {
        $this->mock(\App\Services\TeacherProfileMedia::class)->shouldReceive('put')->once()->andReturn('portrait');
        $this->member();
        $this->postJson('/api/v1/onboarding', ['type' => 'teacher', 'handle' => 'alex-jones',
            'full_name' => 'Alex Jones', 'photo' => $this->photo()])->assertOk();
        $url = '/api/v1/teacher-profile';
        $this->postJson($url, ['setup_action' => 'draft', 'terms_accepted' => '1', 'pilot_acknowledgement' => '1',
            'bio' => '', 'currency' => '', 'instruments' => '', 'primary_instrument' => '', 'visibility' => 'show',
            'photos' => '{"portrait":[],"gallery":[],"cover":null}'])->assertOk()->assertJsonPath('status', 'draft');
        $start = ['instruments' => 'Piano'];
        $this->postJson($url, ['setup_action' => 'submit'] + $start)->assertUnprocessable();
        $this->postJson($url, ['setup_action' => 'draft'] + $start)->assertOk();
        $partial = ['setup_action' => 'draft', 'formats' => ['teacher_venue'], 'currency' => 'GBP',
            'setup_lengths' => [30], 'bio' => 'I', 'levels_taught' => ['Beginner (up to Grade 5)']];
        $this->postJson($url, $partial)->assertOk();
        $this->getJson($url)->assertJsonPath('draft.instruments', 'Piano')->assertJsonPath('draft.currency', 'GBP')
            ->assertJsonPath('draft.setup_lengths', [30])->assertJsonPath('draft.formats', ['teacher_venue']);
        $this->postJson($url, ['levels_taught' => ''] + $partial)->assertJsonValidationErrors('levels_taught');
        $this->postJson($url, ['setup_exams' => '1', 'exam_boards' => '', 'youngest_age' => 8] + $partial)->assertOk();
        $this->postJson($url, ['youngest_age' => null] + $partial)->assertJsonValidationErrors('youngest_age');
        $this->getJson($url)->assertJsonPath('draft.levels_taught', $partial['levels_taught'])->assertJsonPath('draft.setup_exams', '1');
        $data = $start + ['formats' => ['online'], 'bio' => 'I teach piano to beginners.',
            'currency' => 'GBP', 'prices' => [['minutes' => 30, 'amount_minor' => 3000]]];
        $this->postJson($url, ['setup_action' => 'draft'] + $data)->assertJsonPath('status', 'draft');
        $this->getJson('/api/v1/home')->assertJsonPath('needsEssentials', true);
        $this->assertDatabaseCount('teacher_profile_reviews', 0);
        $this->getJson($url)->assertJsonMissingPath('draft.terms_accepted')->assertJsonMissingPath('draft.pilot_acknowledgement');
        $this->postJson($url, ['setup_action' => 'submit'] + $data)->assertJsonValidationErrors(['terms_accepted', 'pilot_acknowledgement']);
        $data += ['terms_accepted' => true, 'pilot_acknowledgement' => true];
        $this->postJson($url, ['setup_action' => 'draft', 'levels_taught' => ['Beginner (up to Grade 5)']] + $data)->assertOk();
        $this->postJson($url, ['setup_action' => 'submit'] + $data)->assertJsonValidationErrors('exam_boards');
        $this->postJson($url, ['setup_action' => 'submit', 'visibility' => 'hide', 'exam_board_suggestion' => 'Local Music Board'] + $data)
            ->assertJsonPath('status', 'pending');
        $this->getJson($url)->assertJsonMissingPath('draft.setup_lengths')->assertJsonMissingPath('draft.setup_exams')
            ->assertJsonPath('draft.exam_board_suggestion', 'Local Music Board')->assertJsonPath('draft.exam_boards', null)
            ->assertJsonPath('draft.prices.0.amount_minor', 3000);
        $this->postJson($url, ['setup_action' => 'draft'] + $data)->assertConflict();
        $this->assertDatabaseCount('teacher_profile_reviews', 1);
        $this->assertSame('show', json_decode(DB::table('teacher_profile_reviews')->value('snapshot'), true)['visibility']);
        $this->getJson($url)->assertJsonPath('draft.visibility', 'show');
        $this->postJson($url, ['visibility' => 'hide'] + $data)->assertOk();
        $this->getJson($url)->assertJsonPath('draft.visibility', 'hide');
    }

    public function test_teaching_setup_cannot_claim_existing_profiles_or_staff_roles(): void
    {
        $this->member();
        $url = '/api/v1/onboarding';
        $this->postJson($url, ['type' => 'administrator', 'handle' => 'alex'])->assertUnprocessable();
        $this->postJson($url, ['type' => 'teacher', 'handle' => 'admin'])->assertUnprocessable();
        $this->postJson($url, ['type' => 'teacher', 'handle' => 'alex'])->assertOk();
        $this->getJson('/api/v1/home')->assertJsonPath('accountType', 'teacher')->assertJsonPath('needsEssentials', true);
        $this->postJson($url, ['type' => 'teacher', 'handle' => 'other'])->assertConflict();
        $this->actingAsCognito(User::factory()->create())->postJson($url, ['type' => 'community', 'handle' => 'alex', 'photo' => $this->photo()])->assertUnprocessable();
        $this->assertDatabaseCount('imported_teacher_profiles', 1);
        $this->assertDatabaseCount('teacher_profile_reviews', 0);
    }
}
