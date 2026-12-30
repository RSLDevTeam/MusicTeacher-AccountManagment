<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TeacherProfileMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeacherProfilePilotTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_search_matches_the_teacher_across_review_dates_without_returning_email(): void
    {
        $this->withConfirmedCognitoSetup();
        $admin = User::factory()->create(['name' => 'Reviewer Only']);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAsCognito($admin);
        foreach (['Alex Smith', 'Alex Jones'] as $i => $name) {
            $teacher = User::factory()->create(['name' => $name, 'email' => "music+$i@example.org"]);
            $profile = DB::table('imported_teacher_profiles')->insertGetId([
                'wordpress_user_id' => 100 + $i, 'guid' => (string) Str::uuid(), 'user_id' => $teacher->id,
                'slug' => $i ? 'jazz-drums' : 'piano-lessons', 'email' => "import$i@example.org",
            ]);
            foreach (['changes_requested', 'approved', 'pending'] as $status) {
                DB::table('teacher_profile_reviews')->insert([
                    'profile_id' => $profile, 'reviewer_id' => $admin->id, 'status' => $status,
                    'reviewed_at' => $status === 'pending' ? null : now(),
                    'snapshot' => json_encode(['account_name' => $status === 'approved' ? $name : 'Old name']),
                ]);
            }
        }

        $url = '/api/v1/moderation-history/profiles?q=';
        foreach (['SMITH', 'Alex Smith', '@piano-lessons', 'piano', 'music+0@example.org', 'import0@example.org'] as $term) {
            $this->getJson($url.rawurlencode($term))->assertOk()->assertJsonCount(2, 'reviews')
                ->assertJsonPath('reviews.0.status', 'approved')->assertJsonPath('reviews.1.snapshot.account_name', 'Old name')
                ->assertJsonPath('reviews.1.slug', 'piano-lessons')->assertDontSee('@example.org');
        }
        foreach (['Reviewer Only', '%', '_'] as $term) {
            $this->getJson($url.rawurlencode($term))->assertOk()->assertJsonCount(0, 'reviews');
        }
    }

    public function test_gallery_files_are_private_and_tags_and_space_survive_edits(): void
    {
        $this->withConfirmedCognitoSetup();
        $this->freezeTime();
        $this->mock(TeacherProfileMedia::class)
            ->shouldReceive('put')->twice()->andReturn('private-key', 'new-portrait')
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
        $latest = DB::table('teacher_profile_reviews')->where('status', 'pending')->sole();
        $this->actingAsCognito($reviewer)->postJson(route('teacher-profile.decide', $latest->id), [
            'decision' => 'approved',
            'corrections' => ['photos' => [['id' => $id, 'tags' => null]]],
        ])->assertOk();
        $this->actingAsCognito($teacher)->getJson(route('teacher-profile.edit'))
            ->assertJsonPath('review.feedback', 'We removed teaching photos that did not meet our photo guidelines.')
            ->assertJsonPath('draft.photos.cover', null)->assertJsonPath('draft.photos.gallery', []);
        $this->get(route('teacher-profile.photo', [$id]))->assertNotFound();
        $photos['gallery'] = [];
        $photos['cover'] = null;
        $this->postJson(route('teacher-profile.save'), $base + ['photos' => $photos])->assertOk();
        $this->get(route('teacher-profile.photo', [$id]))->assertNotFound();

        // The prior submission must still show the original image to its reviewer.
        $this->actingAsCognito($reviewer);
        $this->get(route('teacher-profile.review-photo', [$review, $id]))->assertOk();

        $pending = DB::table('teacher_profile_reviews')->where('status', 'pending')->sole();
        $this->travel(20)->minutes();
        $this->postJson(route('teacher-profile.decide', $pending->id), [
            'decision' => 'changes_requested', 'feedback' => 'Please replace your portrait.',
            'corrections' => ['photos' => [['id' => 'portrait', 'tags' => null]]],
        ])->assertOk();
        $this->getJson('/api/v1/moderation-history/profiles')->assertOk()->assertJsonCount(2, 'reviews')
            ->assertJsonPath('reviews.0.status', 'changes_requested')->assertJsonPath('reviews.0.reviewer', $reviewer->name)
            ->assertJsonPath('reviews.1.status', 'approved')->assertJsonPath('reviews.1.snapshot.photos.gallery', [])
            ->assertJsonPath('reviews.1.original.photos.gallery.0.id', $id)
            ->assertJsonMissingPath('reviews.1.snapshot.photo')->assertJsonMissingPath('reviews.1.snapshot.gallery_paths');
        $this->actingAsCognito($teacher)->getJson('/api/v1/moderation-history/profiles')->assertForbidden();
        $this->actingAsCognito($reviewer)->getJson('/api/v1/insights/forum?period=7')->assertJsonPath('turnaround.profiles.count', 2)
            ->assertJsonPath('turnaround.profiles.average', 600);
        $this->actingAsCognito($teacher)->getJson(route('teacher-profile.edit'))
            ->assertJsonPath('hasPhoto', false)->assertJsonPath('review.status', 'changes_requested')
            ->assertJsonPath('review.feedback', 'Please replace your portrait.');
        $url = route('teacher-profile.save');
        $this->postJson($url, ['review_id' => $review])->assertConflict();
        $this->postJson($url, ['review_id' => $pending->id])->assertUnprocessable();
        $this->post($url, [
            'review_id' => $pending->id, 'photo_file' => $photo, 'portrait_tags' => ['Guitar'],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'pending');
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('hasPhoto', true)
            ->assertJsonPath('draft.bio', 'Guitar lessons')->assertJsonPath('draft.photos.portrait', ['Guitar'])
            ->assertJsonPath('review.status', 'pending');
        $this->postJson($url, ['review_id' => $pending->id])->assertConflict();
    }

    #[TestWith(['teacher'])]
    #[TestWith(['school'])]
    public function test_saves_queue_the_latest_version_and_preserve_completed_essentials(string $accountType): void
    {
        $this->freezeTime();
        $this->withConfirmedCognitoSetup();
        $key = 'teacher-profiles/test/photo.png';
        $this->mock(TeacherProfileMedia::class)
            ->shouldReceive('put')->once()->andReturn($key)
            ->shouldReceive('response')->once()->with($key)->andReturn(response()->stream(static fn () => null));
        $teacher = User::factory()->create(['account_type' => $accountType]);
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
        $this->postJson(route('teacher-profile.save'), $draft + [
            'languages' => ['English', 'English'], 'access_requirements' => ['Unknown'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['languages.1', 'access_requirements.0']);
        foreach (['musical_inspiration', 'performance_opportunities'] as $field) {
            $this->postJson(route('teacher-profile.save'), $draft + [$field => '<img src=x>'])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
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
            'class_sizes' => ['Duo (Two students)'], 'exam_boards' => ['Trinity College London'], 'exam_board_suggestion' => 'Local Music Board',
            'lesson_frequency' => ['Weekly', 'Monthly'], 'payment_plans' => ['Block Bookings'],
            'payment_methods' => ['Cash', 'Stripe'], 'cancellation_policy' => '<b>24 hours</b>',
            'languages' => ['British Sign Language', 'English'],
            'access_requirements' => ['Wheelchair Access Requirements', 'Speech, Language or Communication Needs'],
            'performance_opportunities' => '<p>Recitals</p>', 'musical_inspiration' => '<em>Jazz</em>',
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
            ->assertJsonPath('reviews.0.snapshot.exam_board_suggestion', 'Local Music Board')
            ->assertJsonPath('reviews.0.snapshot.exam_boards', ['Trinity College London'])
            ->assertJsonPath('reviews.0.snapshot.cancellation_policy', '<b>24 hours</b>')
            ->assertJsonPath('reviews.0.snapshot.languages', ['British Sign Language', 'English'])
            ->assertJsonPath('reviews.0.snapshot.access_requirements', ['Wheelchair Access Requirements', 'Speech, Language or Communication Needs'])
            ->assertJsonPath('reviews.0.snapshot.performance_opportunities', '<p>Recitals</p>')
            ->assertJsonPath('reviews.0.snapshot.musical_inspiration', '<em>Jazz</em>')
            ->assertJsonPath('reviews.0.snapshot.bio', $bio)
            ->assertJsonPath('reviews.0.snapshot.instruments', 'Guitar, Drums')
            ->assertJsonPath('reviews.0.snapshot.primary_instrument', null)
            ->assertJsonPath('reviews.0.snapshot.terms_accepted', true);
        $this->getJson(route('teacher-profile.review-photo', $review->id))->assertOk();
        $this->postJson(route('teacher-profile.decide', $review->id), ['decision' => 'changes_requested'])
            ->assertUnprocessable()->assertJsonValidationErrors('feedback');
        $url = route('teacher-profile.decide', $review->id);
        foreach ([
            ['visibility' => 'show'], ['bio' => '<script>bad</script>'],
            ['photos' => [['id' => 'portrait', 'tags' => ['Piano']]]],
            ['photos' => [['id' => 'portrait', 'tags' => null]]],
        ] as $invalid) {
            $this->postJson($url, ['decision' => 'approved', 'corrections' => $invalid])->assertUnprocessable();
        }
        $this->travel(2)->hours();
        $this->postJson($url, ['decision' => 'approved', 'feedback' => 'Contact details removed.', 'corrections' => [
            'bio' => '<p>Updated</p>', 'cancellation_policy' => '48 hours',
            'performance_opportunities' => 'Annual recitals', 'musical_inspiration' => 'Jazz piano',
            'photos' => [['id' => 'portrait', 'tags' => ['Guitar']]],
        ]])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson(route('teacher-profile.decide', $review->id), ['decision' => 'approved', 'checked' => true])
            ->assertConflict();
        $this->assertDatabaseHas('teacher_profile_reviews', [
            'id' => $review->id, 'status' => 'approved', 'reviewer_id' => $reviewer->id,
        ]);
        $approved = json_decode(DB::table('teacher_profile_reviews')->where('id', $review->id)->value('moderated_snapshot'), true);
        $this->assertArrayNotHasKey('exam_board_suggestion', $approved);
        $this->assertSame(['Trinity College London'], $approved['exam_boards']);
        $this->getJson('/api/v1/insights/forum?period=all')->assertJsonPath('turnaround.profiles.average', 7200)
            ->assertJsonPath('turnaround.profiles.count', 1);
        $this->actingAsCognito($teacher)->getJson(route('teacher-profile.edit'))
            ->assertJsonPath('review.feedback', 'Contact details removed.')
            ->assertJsonPath('draft.performance_opportunities', 'Annual recitals')
            ->assertJsonPath('draft.musical_inspiration', 'Jazz piano')
            ->assertJsonPath('draft.bio', '<p>Updated</p>')->assertJsonPath('draft.cancellation_policy', '48 hours')
            ->assertJsonPath('draft.photos.portrait', ['Guitar'])->assertJsonPath('draft.visibility', 'hide');
        $this->assertSame($review->snapshot, DB::table('teacher_profile_reviews')->find($review->id)->snapshot);
        $this->post(route('teacher-profile.save'), $draft + [
            'languages' => '', 'access_requirements' => '', 'musical_inspiration' => '',
        ], ['Accept' => 'application/json'])->assertOk();
        $this->getJson(route('teacher-profile.edit'))->assertJsonPath('draft.languages', null)
            ->assertJsonPath('draft.access_requirements', null)->assertJsonPath('draft.musical_inspiration', null)
            ->assertJsonPath('draft.performance_opportunities', 'Annual recitals');
        $answers = [
            'access_requirements' => ['Multi-Sensory Needs'],
            'performance_opportunities' => 'Student concerts',
            'cancellation_policy' => '24 hours',
        ];
        $none = [];
        foreach ($answers as $field => $answer) {
            $none['no_'.$field] = '1';
            $this->postJson(route('teacher-profile.save'), $draft + [$field => $answer, 'no_'.$field => true])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->post(route('teacher-profile.save'), $draft + $none, ['Accept' => 'application/json'])->assertOk();
        $saved = $this->getJson(route('teacher-profile.edit'))->assertOk();
        foreach ($answers as $field => $answer) {
            $saved->assertJsonPath('draft.no_'.$field, true)->assertJsonPath('draft.'.$field, null);
        }
        $this->postJson(route('teacher-profile.save'), $draft + $answers)->assertOk();
        $saved = $this->getJson(route('teacher-profile.edit'))->assertOk();
        foreach ($answers as $field => $answer) {
            $saved->assertJsonPath('draft.no_'.$field, null)->assertJsonPath('draft.'.$field, $answer);
        }
    }
}
