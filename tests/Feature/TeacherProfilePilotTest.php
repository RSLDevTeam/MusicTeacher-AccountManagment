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

    public function test_gallery_files_are_private_and_tags_and_space_survive_edits(): void
    {
        $this->withConfirmedCognitoSetup();
        $this->mock(TeacherProfileMedia::class)
            ->shouldReceive('put')->once()->andReturn('private-key')
            ->shouldReceive('response')->twice()->with('private-key')->andReturn(response()->stream(static fn () => null));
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
            'draft' => json_encode(['photo' => 'portrait-key']),
        ]);

        $photo = UploadedFile::fake()->createWithContent('portrait.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL1sAAAAASUVORK5CYII='
        ));
        $this->actingAsCognito($teacher);
        $id = (string) Str::uuid();
        $photos = ['portrait' => [], 'gallery' => [['id' => $id, 'space' => true, 'tags' => ['Guitar']]]];
        $base = [
            'terms_accepted' => true, 'pilot_acknowledgement' => true, 'instruments' => 'Guitar',
            'bio' => 'Guitar lessons', 'formats' => ['online'], 'currency' => 'GBP',
            'prices' => [['minutes' => 30, 'amount_minor' => 3000]],
        ];
        $this->post(route('teacher-profile.save'), $base + ['photos' => json_encode($photos), 'gallery_file' => $photo], ['Accept' => 'application/json'])->assertOk();
        $this->getJson(route('teacher-profile.edit'))->assertJsonMissingPath('draft.gallery_paths')
            ->assertJsonPath('draft.photos.gallery.0.space', true)
            ->assertJsonPath('draft.photos.gallery.0.id', $id)->assertJsonPath('draft.photos.gallery.0.tags.0', 'Guitar');
        $this->get(route('teacher-profile.photo', [$id]))->assertOk();
        $this->get(route('teacher-profile.photo', [(string) Str::uuid()]))->assertNotFound();
        $review = DB::table('teacher_profile_reviews')->value('id');
        $this->getJson(route('teacher-profile.review-photo', [$review, $id]))->assertForbidden();
        $invalid = $photos;
        $invalid['cover'] = (string) Str::uuid();
        $this->postJson(route('teacher-profile.save'), $base + ['photos' => $invalid])
            ->assertJsonValidationErrors('photos');
        $invalid = $photos;
        for ($i = 0; $i < 5; $i++) {
            $invalid['gallery'][] = ['id' => (string) Str::uuid(), 'tags' => [], 'space' => false];
        }
        $this->postJson(route('teacher-profile.save'), $base + ['photos' => $invalid])
            ->assertJsonValidationErrors('photos.gallery');
        $photos['cover'] = $id;
        $photos['gallery'][0]['position'] = 23;
        $this->postJson(route('teacher-profile.save'), $base + ['photos' => $photos])->assertOk();
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('draft.photos.cover', $id)
            ->assertJsonPath('draft.photos.gallery.0.position', 23);
        $photos['gallery'][0]['tags'] = ['Drums'];
        $this->postJson(route('teacher-profile.save'), $base + ['photos' => $photos])->assertUnprocessable();
        $photos['gallery'] = [];
        $photos['cover'] = null;
        $this->postJson(route('teacher-profile.save'), $base + ['photos' => $photos])->assertOk();
        $this->get(route('teacher-profile.photo', [$id]))->assertNotFound();

        // The prior submission must still show the original image to its reviewer.
        $this->actingAsCognito($reviewer);
        $this->get(route('teacher-profile.review-photo', [$review, $id]))->assertOk();
    }

    public function test_saves_queue_the_latest_version_and_preserve_completed_essentials(): void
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
            'bio' => 'I teach guitar.',
            'instruments' => 'Guitar',
            'formats' => ['online'],
            'terms_accepted' => true,
            'currency' => 'USD',
            'prices' => [['minutes' => 30, 'amount_minor' => 3500]],
            'pilot_acknowledgement' => true,
        ];

        $this->actingAsCognito($teacher);
        $this->postJson(route('teacher-profile.save'), array_replace($draft, [
            'primary_instrument' => 'Piano', 'terms_accepted' => false,
            'prices' => [['minutes' => 20, 'amount_minor' => 2000]],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['primary_instrument', 'terms_accepted', 'prices.0.minutes']);
        $this->postJson(route('teacher-profile.save'), [
            'submit' => false, 'instruments' => 'Bass, Guitar', 'primary_instrument' => 'Multiple Instruments',
            'terms_accepted' => true, 'pilot_acknowledgement' => true,
        ])->assertOk()->assertJsonPath('status', 'incomplete');
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('draft.visibility', 'show')
            ->assertJsonPath('draft.primary_instrument', 'Multiple Instruments')->assertJsonPath('draft.terms_accepted', true);
        $this->assertDatabaseCount('teacher_profile_reviews', 0);
        $this->postJson(route('teacher-profile.save'), ['terms_accepted' => true, 'instruments' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('instruments');
        $this->postJson(route('teacher-profile.save'), array_replace($draft, ['formats' => ['student_home']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['location', 'latitude', 'longitude']);
        $this->postJson(route('teacher-profile.save'), array_replace($draft, ['currency' => 'XDR']))
            ->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->postJson(route('teacher-profile.save'), array_replace($draft, [
            'formats' => ['online', 'teacher_venue'], 'location' => 'Abbey Road Studios',
            'latitude' => 91, 'longitude' => -181,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->postJson(route('teacher-profile.save'), array_replace($draft, [
            'formats' => ['teacher_venue'], 'location' => 'Abbey Road Studios',
            'latitude' => 51.5321771, 'longitude' => -0.1778452,
        ]))->assertOk();
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('draft.location', 'Abbey Road Studios')
            ->assertJsonPath('draft.latitude', 51.5321771)->assertJsonPath('draft.longitude', -0.1778452)
            ->assertJsonPath('draft.currency', 'USD');
        $photo = UploadedFile::fake()->createWithContent('portrait.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL1sAAAAASUVORK5CYII='
        ));
        $this->post(route('teacher-profile.save'), $draft + ['photo_file' => $photo], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson(route('teacher-profile.save'), array_replace($draft, [
            'formats' => ['online', 'teacher_venue'], 'location' => 'York',
            'bio' => '', 'prices' => [], 'currency' => '',
            'instruments' => 'Guitar, Bass',
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'latitude', 'longitude', 'bio', 'prices', 'currency',
        ]);
        $this->postJson(route('teacher-profile.save'), array_replace($draft, ['formats' => [], 'submit' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('formats');
        $first = DB::table('teacher_profile_reviews')->sole();
        $this->actingAsCognito($reviewer);
        $this->getJson(route('teacher-profile.reviews'))->assertJsonPath('reviews.0.complete', true);
        $this->actingAsCognito($teacher);
        $this->postJson(route('teacher-profile.save'), array_replace($draft, ['bio' => ' x ']))
            ->assertUnprocessable()->assertJsonValidationErrors('bio');
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('review.id', $first->id)
            ->assertJsonPath('draft.bio', $draft['bio']);
        foreach ([0, 22, 1.5] as $age) {
            $this->postJson(route('teacher-profile.save'), $draft + ['youngest_age' => $age])
                ->assertUnprocessable()->assertJsonValidationErrors('youngest_age');
        }
        $this->postJson(route('teacher-profile.save'), $draft + [
            'levels_taught' => ['Custom'], 'class_sizes' => ['Duo'], 'payment_methods' => ['Cash', 'Cash'],
            'exam_boards' => ["I don't teach grades to my students", 'Trinity College London'],
            'cancellation_policy' => '<img src=x>',
        ])->assertUnprocessable()->assertJsonValidationErrors(['levels_taught.0', 'class_sizes.0', 'payment_methods.1']);
        $this->postJson(route('teacher-profile.save'), $draft + [
            'exam_boards' => ["I don't teach grades to my students", 'Trinity College London'],
        ])->assertUnprocessable()->assertJsonValidationErrors('exam_boards');
        $this->postJson(route('teacher-profile.save'), $draft + ['cancellation_policy' => '<img src=x>'])
            ->assertUnprocessable()->assertJsonValidationErrors('cancellation_policy');
        $this->postJson(route('teacher-profile.save'), $draft + ['youngest_age' => 1, 'payment_plans' => ['Monthly'],
            'levels_taught' => ['Advanced (Grade 8 and above)'], 'class_sizes' => ['Trio (Three students)'],
            'lesson_frequency' => ['Weekly'], 'payment_methods' => ['Cash']])->assertOk();
        foreach (['<b>x</b>', '<p>&nbsp;<br></p>', '<i onclick="alert()">Hi</i>'] as $invalidBio) {
            $this->postJson(route('teacher-profile.save'), array_replace($draft, ['bio' => $invalidBio]))
                ->assertUnprocessable()->assertJsonValidationErrors('bio');
        }
        $locked = ['levels_taught', 'class_sizes', 'lesson_frequency', 'payment_plans', 'payment_methods'];
        foreach ([null, []] as $empty) {
            $this->postJson(route('teacher-profile.save'), $draft + array_fill_keys($locked, $empty))
                ->assertUnprocessable()->assertJsonValidationErrors($locked);
        }
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('draft.payment_plans', ['Monthly'])
            ->assertJsonPath('draft.youngest_age', 1);
        $bio = '<b>Hi</b>';
        unset($draft['pilot_acknowledgement']);
        $this->postJson(route('teacher-profile.save'), array_replace($draft, [
            'youngest_age' => 21, 'levels_taught' => ['Beginner (up to Grade 5)'],
            'class_sizes' => ['Duo (Two students)'], 'exam_boards' => ['Trinity College London'],
            'lesson_frequency' => ['Weekly', 'Monthly'], 'payment_plans' => ['Block Bookings'],
            'payment_methods' => ['Cash', 'Stripe'], 'cancellation_policy' => '<b>24 hours</b>',
            'bio' => $bio, 'visibility' => 'fully_booked', 'instruments' => 'Guitar, Drums',
        ]))
            ->assertOk()->assertJsonPath('status', 'pending');
        $review = DB::table('teacher_profile_reviews')->where('status', 'pending')->sole();
        $this->getJson(route('teacher-profile.edit'))->assertOk()->assertJsonPath('draft.bio', $bio)
            ->assertJsonPath('draft.youngest_age', 21)->assertJsonPath('draft.levels_taught.0', 'Beginner (up to Grade 5)')
            ->assertJsonPath('draft.payment_plans', ['Block Bookings'])
            ->assertJsonPath('draft.payment_methods', ['Cash', 'Stripe'])->assertJsonPath('draft.lesson_frequency', ['Weekly', 'Monthly'])
            ->assertJsonPath('draft.visibility', 'hide')->assertJsonPath('review.status', 'pending');
        $this->getJson(route('teacher-profile.reviews'))->assertForbidden();
        $this->getJson(route('teacher-profile.review-photo', $review->id))->assertForbidden();

        $this->actingAsCognito($reviewer);
        $this->postJson(route('teacher-profile.decide', $first->id), ['decision' => 'approved', 'checked' => true])->assertConflict();
        $this->getJson(route('teacher-profile.reviews'))->assertOk()->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.complete', true)
            ->assertJsonPath('reviews.0.snapshot.visibility', 'hide')
            ->assertJsonPath('reviews.0.snapshot.currency', 'usd')
            ->assertJsonMissingPath('reviews.0.snapshot.latitude')
            ->assertJsonPath('reviews.0.snapshot.account_name', $teacher->name)
            ->assertJsonPath('reviews.0.snapshot.cancellation_policy', '<b>24 hours</b>')
            ->assertJsonPath('reviews.0.snapshot.bio', $bio)
            ->assertJsonPath('reviews.0.snapshot.instruments', 'Guitar, Drums')
            ->assertJsonPath('reviews.0.snapshot.primary_instrument', null)
            ->assertJsonPath('reviews.0.snapshot.terms_accepted', true);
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
