<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TeacherProfileMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeacherProfilePilotTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_draft_and_admin_review_are_separate(): void
    {
        $this->withConfirmedCognitoSetup();
        $key = 'teacher-profiles/test/photo.png';
        $this->mock(TeacherProfileMedia::class)
            ->shouldReceive('put')->once()->andReturn($key)
            ->shouldReceive('response')->once()->with($key)->andReturn(response()->stream(static fn () => null));
        $teacher = User::factory()->create();
        $teacher->assignRole(Role::findOrCreate('teacher', 'web'));
        $reviewer = User::factory()->create();
        $reviewer->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('imported_teacher_profiles')->insert([
            'wordpress_user_id' => 128,
            'guid' => (string) Str::uuid(),
            'email' => $teacher->email,
            'slug' => 'guest-teacher',
            'user_id' => $teacher->id,
        ]);

        $draft = [
            'first_name' => 'Guest',
            'last_name' => 'Teacher',
            'bio' => 'I teach guitar.',
            'instruments' => 'Guitar',
            'formats' => ['online'],
            'visibility' => 'show',
            'currency' => 'USD',
            'prices' => [['minutes' => 30, 'amount_minor' => 3500]],
            'pilot_acknowledgement' => true,
            'submit' => true,
        ];

        $this->actingAsCognito($teacher);
        $this->postJson(route('teacher-profile.save'), $draft)->assertUnprocessable()->assertJsonValidationErrors('photo_file');
        $this->postJson(route('teacher-profile.save'), array_replace($draft, ['formats' => ['student_home']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['location', 'latitude', 'longitude']);
        $photo = UploadedFile::fake()->createWithContent('portrait.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL1sAAAAASUVORK5CYII='
        ));
        $this->post(route('teacher-profile.save'), $draft + ['photo_file' => $photo], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'pending');
        $review = DB::table('teacher_profile_reviews')->sole();

        $this->postJson(route('teacher-profile.save'), $draft)->assertUnprocessable()->assertJsonValidationErrors('submit');
        $this->postJson(route('teacher-profile.save'), array_replace($draft, ['bio' => 'Updated draft.', 'submit' => false]))
            ->assertOk()->assertJsonPath('status', 'draft_saved');
        $this->getJson(route('teacher-profile.edit'))->assertOk()->assertJsonPath('draft.bio', 'Updated draft.')->assertJsonPath('review.status', 'pending');
        $this->getJson(route('teacher-profile.reviews'))->assertForbidden();
        $this->getJson(route('teacher-profile.review-photo', $review->id))->assertForbidden();

        $this->actingAsCognito($reviewer);
        $this->getJson(route('teacher-profile.reviews'))->assertOk()
            ->assertJsonPath('reviews.0.snapshot.bio', 'I teach guitar.');
        $this->getJson(route('teacher-profile.review-photo', $review->id))->assertOk();
        $this->postJson(route('teacher-profile.decide', $review->id), ['decision' => 'changes_requested'])
            ->assertUnprocessable()->assertJsonValidationErrors('feedback');
        $this->postJson(route('teacher-profile.decide', $review->id), ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('checked');
        $this->postJson(route('teacher-profile.decide', $review->id), ['decision' => 'approved', 'checked' => true])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson(route('teacher-profile.decide', $review->id), ['decision' => 'approved', 'checked' => true])
            ->assertConflict();
        $this->assertDatabaseHas('teacher_profile_reviews', [
            'id' => $review->id, 'status' => 'approved', 'reviewer_id' => $reviewer->id,
        ]);
    }
}
