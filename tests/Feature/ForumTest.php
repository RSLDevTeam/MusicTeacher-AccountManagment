<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ForumImpact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ForumTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $member = User::factory()->create(['name' => 'Alex Jones', 'account_type' => 'community']);
        DB::table('admin_profiles')->insert(['user_id' => $member->id, 'handle' => 'alex-jones', 'photo' => 'photo.jpg']);

        return $member;
    }

    public function test_community_identity_is_required_for_new_contributions(): void
    {
        $this->withConfirmedCognitoSetup();
        $user = User::factory()->create(['account_type' => 'community']);
        $this->actingAsCognito($user);
        $topic = $this->topic();
        $this->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $topic, 'body' => 'A reply'])->assertUnprocessable();
        $this->postJson('/api/v1/forum', ['action' => 'start', 'tags' => ['Piano'], 'title' => 'A question', 'body' => 'How?'])->assertUnprocessable();
        $this->postJson('/api/v1/forum', ['action' => 'save', 'post' => $topic, 'enabled' => true])->assertOk();
    }

    private function topic(string $status = 'published', ?int $user = null): int
    {
        return DB::table('forum_posts')->insertGetId([
            'board_id' => DB::table('forum_boards')->value('id'), 'status' => $status, 'author' => 'Teacher',
            'title' => 'Practising scales', 'body' => 'Any good exercises?', 'category' => 'Piano', 'created_at' => now(), 'user_id' => $user,
        ]);
    }

    public function test_sitemap_returns_only_approved_public_discussion_slugs(): void
    {
        $root = $this->topic();
        foreach (['pending', 'preview', 'deleted', 'rejected', 'staged'] as $status) {
            $this->topic($status);
        }
        foreach ([['topic_id' => $root], ['private' => true], ['members_only' => true]] as $changes) {
            DB::table('forum_posts')->where('id', $this->topic())->update($changes);
        }
        DB::table('forum_posts')->where('id', $root)->update(['pending_edit' => '{"title":"Unapproved title"}']);
        $this->getJson('/api/v1/public-forum/sitemap')->assertOk()->assertExactJson([$root.'-practising-scales']);
    }

    public function test_discussion_preview_distinguishes_punctuation_from_truncation(): void
    {
        $topic = DB::table('forum_posts')->where('id', $this->topic());
        $topic->update(['body' => 'I wonder...']);
        $this->getJson('/api/v1/public-forum')->assertOk()->assertJsonPath('posts.0.truncated', false);
        $topic->update(['body' => str_repeat('A long question ', 20)]);
        $this->getJson('/api/v1/public-forum')->assertOk()->assertJsonPath('posts.0.truncated', true);
    }

    public function test_daily_features_rotate_across_pages_without_own_closed_or_unpublished_topics(): void
    {
        $this->withConfirmedCognitoSetup();
        $teacher = User::factory()->create();
        $teacher->assignRole(Role::findOrCreate('teacher', 'web'));
        $this->actingAsCognito($teacher);
        $url = '/api/v1/forum?dashboard=1&view=feed';
        $this->topic('published', $teacher->id);
        $this->topic('pending', $teacher->id);
        DB::table('forum_posts')->where('id', $this->topic())->update(['closed' => true]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'featured');
        // Start of a ten-day pass spanning New Year.
        $this->travelTo(now('UTC')->setDate(2026, 12, 23)->startOfDay());
        $ids = array_map(fn () => $this->topic(), range(1, 31));
        $seen = [];
        for ($i = 0; $i < 10; $i++) {
            $picks = array_column($this->getJson($url)->assertOk()->assertJsonCount(3, 'featured')->json('featured'), 'id');
            if ($i === 0) {
                $this->assertSame($picks, array_column($this->getJson($url)->json('featured'), 'id'));
            }
            array_push($seen, ...$picks);
            $this->travel(1)->day();
        }
        $this->assertEqualsCanonicalizing(array_slice($ids, 1), $seen);
        $next = array_column($this->getJson($url)->json('featured'), 'id');
        $this->assertSame($seen[0], $next[0]);
        $this->assertNotSame($seen[1], $next[1]);
        $this->assertNotSame($seen[2], $next[2]);
        $this->getJson($url.'&page=2')->assertJsonMissingPath('featured');
    }

    public function test_featured_prioritises_recent_replies_and_ignores_pending_activity(): void
    {
        $this->withConfirmedCognitoSetup();
        $teacher = User::factory()->create();
        $teacher->assignRole(Role::findOrCreate('teacher', 'web'));
        $fresh = $this->topic();
        $archive = $this->topic();
        $other = $this->topic();
        foreach ([$fresh, $archive, $archive, $other] as $id) {
            DB::table('forum_posts')->where('id', $this->topic($id === $other ? 'pending' : 'published', $teacher->id))
                ->update(['topic_id' => $id, 'created_at' => $id === $archive ? now()->subYear() : now()]);
        }
        $this->actingAsCognito($teacher)->getJson('/api/v1/forum?dashboard=1&view=feed')
            ->assertOk()->assertJsonPath('featured.0.id', $fresh)->assertJsonPath('featured.1.id', $archive)
            ->assertJsonPath('featured.2.replies', 0);
    }

    public function test_mentions_respect_participation_moderation_and_renames(): void
    {
        $this->withConfirmedCognitoSetup();
        $author = $this->member();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $teachers = User::factory()->count(3)->create();
        $profiles = DB::table('imported_teacher_profiles');
        foreach ($teachers as $i => $teacher) {
            $profiles->insert([
                'wordpress_user_id' => 50 + $i, 'user_id' => $teacher->id, 'linked_at' => now(),
                'guid' => fake()->uuid(), 'email' => $teacher->email, 'slug' => 'teacher-'.$i,
                'draft' => json_encode(['visibility' => 'show']),
            ]);
        }
        $root = $this->topic('published', $teachers[0]->id);
        $url = '/api/v1/forum';
        $reply = ['action' => 'reply', 'post' => $root];
        $this->actingAsCognito($author)->getJson($url.'/mentions?topic='.$root)->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.handle', 'teacher-0')->assertDontSee($teachers[0]->email);
        $this->postJson($url, $reply + ['body' => 'Hi @teacher-1'])->assertUnprocessable();
        $id = $this->postJson($url, $reply + ['body' => 'Thanks @Teacher-0!'])->assertCreated()->json('id');
        $public = '/api/v1/public-forum?topic='.$root;
        $this->getJson($public)->assertJsonCount(1, 'posts');
        $this->actingAsCognito($admin)->postJson($url, ['action' => 'approve', 'post' => $id])->assertOk();
        $this->getJson($url.'/mentions?q=teacher')->assertJsonCount(3);
        $this->postJson($url, $reply + ['body' => '@teacher-0 @teacher-1 @teacher-2'])->assertUnprocessable();
        $this->postJson($url, $reply + ['body' => '@teacher-1 and @teacher-2'])->assertCreated();
        (clone $profiles)->where('slug', 'teacher-0')->update(['slug' => 'renamed']);
        (clone $profiles)->where('slug', 'teacher-1')->update(['slug' => 'teacher-0']);
        $this->getJson($public)->assertJsonPath('posts.1.mentions.0.handle', 'renamed');
        $this->actingAsCognito($author)->postJson($url, [
            'action' => 'edit', 'post' => $id, 'body' => 'Thank you @teacher-0.',
        ])->assertOk();
        $this->getJson($url.'?topic='.$root)->assertJsonPath('posts.1.mentions.0.handle', 'renamed');
        (clone $profiles)->where('slug', 'renamed')->update(['draft' => json_encode(['visibility' => 'hide'])]);
        $this->getJson($public)->assertJsonCount(0, 'posts.1.mentions');
    }

    public function test_only_visible_linked_teachers_have_directory_cards(): void
    {
        $user = User::factory()->create();
        $this->topic('published', $user->id);
        $profiles = DB::table('imported_teacher_profiles');
        $profiles->insert([
            'wordpress_user_id' => 55, 'user_id' => $user->id, 'linked_at' => now(),
            'guid' => fake()->uuid(), 'email' => $user->email, 'slug' => 'piano-teacher',
            'draft' => json_encode(['visibility' => 'show', 'bio' => 'Private draft']),
        ]);
        $this->getJson('/api/v1/public-forum')->assertJsonPath('posts.0.directorySlug', 'piano-teacher')
            ->assertDontSee('Private draft');
        $profiles->where('user_id', $user->id)->update(['draft' => json_encode(['visibility' => 'hide'])]);
        $this->getJson('/api/v1/public-forum')->assertJsonPath('posts.0.directorySlug', null);
    }

    public function test_guests_can_only_read_public_content(): void
    {
        $this->topic();
        foreach (['pending', 'staged', 'rejected', 'preview'] as $status) {
            $id = $this->topic($status);
            $this->getJson('/api/v1/public-forum?topic='.$id)->assertNotFound();
        }
        $this->getJson('/api/v1/public-forum')->assertOk()->assertJsonPath('found', 1)->assertJsonMissingPath('posts.0.user_id');
        $this->getJson('/api/v1/public-forum?q=%25')->assertJsonPath('found', 0);
        $this->getJson('/api/v1/public-forum?view=saved')->assertUnauthorized();
        $this->postJson('/api/v1/forum', [])->assertUnauthorized();
    }

    public function test_pending_posts_replies_and_images_are_visible_to_their_author_only(): void
    {
        $this->withConfirmedCognitoSetup();
        Storage::fake('local');
        $author = $this->member();
        $author->assignRole(Role::findOrCreate('teacher', 'web'));
        $file = UploadedFile::fake()->createWithContent('lesson.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a++sAAAAASUVORK5CYII='));
        $id = $this->actingAsCognito($author)->postJson('/api/v1/forum', [
            'action' => 'start', 'title' => 'Vocal exercises', 'body' => 'Where to start?',
            'tags' => ['Singing'], 'images' => [$file],
        ])->assertCreated()->assertJsonPath('pending', true)->json('id');
        $this->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $id, 'body' => 'For a beginner'])->assertCreated();
        $this->getJson('/api/v1/forum?dashboard=1&view=feed')->assertJsonPath('posts.0.id', $id);
        $this->getJson('/api/v1/forum?topic='.$id)->assertJsonCount(2, 'posts');
        $this->getJson('/api/v1/forum/image/'.$id.'/0')->assertOk();
        $this->getJson('/api/v1/public-forum?topic='.$id)->assertNotFound();
        $this->getJson('/api/v1/public-forum/image/'.$id.'/0')->assertNotFound();
        $this->actingAsCognito(User::factory()->create())->getJson('/api/v1/forum?topic='.$id)->assertNotFound();
        $this->getJson('/api/v1/forum/image/'.$id.'/0')->assertNotFound();
        $this->getJson('/api/v1/forum?q=beginner')->assertJsonPath('found', 0);
    }

    public function test_review_reply_search_and_rewards(): void
    {
        $this->withConfirmedCognitoSetup();
        $teacher = $this->member();
        $asker = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $root = $this->topic('published', $asker->id);
        $reply = $this->actingAsCognito($teacher)->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $root, 'body' => 'Try a metronome'])->assertCreated()->assertJsonPath('pending', true)->json('id');
        $this->getJson('/api/v1/public-forum?q=metronome')->assertJsonPath('found', 0);
        $this->getJson('/api/v1/forum?view=review')->assertForbidden();
        $this->getJson('/api/v1/moderation-history/comments')->assertForbidden();
        $version = $this->actingAsCognito($admin)->getJson('/api/v1/forum?view=review')
            ->assertJsonPath('posts.0.original.id', $root)->assertJsonPath('posts.0.id', $reply)->json('posts.0.reviewVersion');
        $approval = ['action' => 'approve', 'post' => $reply, 'body' => 'Try a slower metronome'];
        $this->postJson('/api/v1/forum', $approval + ['reviewVersion' => str_repeat('a', 64)])->assertConflict();
        $this->postJson('/api/v1/forum', $approval + ['reviewVersion' => $version])->assertOk();
        $this->getJson('/api/v1/moderation-history/comments')->assertOk()->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.reviewer', $admin->name)
            ->assertJsonMissingPath('reviews.0.submission')
            ->assertJsonPath('reviews.0.body', 'Try a slower metronome');
        $this->assertDatabaseHas('forum_posts', ['id' => $reply, 'body' => 'Try a slower metronome', 'user_id' => $teacher->id]);
        $this->getJson('/api/v1/public-forum?q=metronome')->assertJsonPath('posts.0.match', $reply);
        $this->getJson('/api/v1/public-forum?topic='.$root)->assertJsonCount(2, 'posts');
        $this->getJson('/api/v1/public-forum?view=unanswered')->assertJsonPath('found', 0);
        $this->actingAsCognito($teacher)->postJson('/api/v1/forum', ['action' => 'like', 'post' => $reply, 'enabled' => true])->assertUnprocessable();
        $this->actingAsCognito($admin)->postJson('/api/v1/forum', ['action' => 'useful', 'post' => $reply, 'enabled' => true])->assertForbidden();
        foreach (['like', 'like', 'useful', 'tried'] as $action) {
            $this->actingAsCognito($asker)->postJson('/api/v1/forum', compact('action') + ['post' => $reply, 'enabled' => true])->assertOk();
        }
        $this->assertSame(['reaction' => 1, 'comment' => 0, 'first' => 1, 'useful' => 1, 'tried' => 1], ForumImpact::forUser($teacher->id));
        $this->getJson('/api/v1/public-forum?topic='.$root)->assertJsonPath('posts.1.xp', 32)->assertJsonPath('posts.0.xp', 5);
        $this->assertSame(1, ForumImpact::forUser($asker->id)['comment']);
    }

    public function test_following_adds_to_collection_without_pinning_and_notifies_only_on_new_replies(): void
    {
        $this->withConfirmedCognitoSetup();
        $first = $this->topic();
        $writer = User::factory()->create();
        $old = $this->topic('published', $writer->id);
        DB::table('forum_posts')->where('id', $old)->update(['topic_id' => $first]);
        $second = $this->topic();
        $this->actingAsCognito(User::factory()->create());
        foreach (['save', 'follow'] as $action) {
            $this->postJson('/api/v1/forum', ['action' => $action, 'post' => $first, 'enabled' => true])->assertOk();
        }
        $this->getJson('/api/v1/forum?view=feed')->assertOk()->assertJsonPath('posts.0.id', $second)->assertJsonCount(0, 'alerts');
        $this->getJson('/api/v1/forum?view=following')->assertJsonPath('found', 1);
        $new = $this->topic('published', $writer->id);
        DB::table('forum_posts')->where('id', $new)->update(['topic_id' => $first]);
        $this->getJson('/api/v1/forum?dashboard=1&view=feed')->assertJsonCount(1, 'alerts')->assertJsonPath('alerts.0.id', $new);
        $this->postJson('/api/v1/forum', ['action' => 'read', 'post' => $new])->assertOk();
        $this->getJson('/api/v1/forum')->assertJsonCount(0, 'alerts');
        $this->getJson('/api/v1/forum?view=saved')->assertJsonPath('found', 1);
        $this->postJson('/api/v1/forum', ['action' => 'interest', 'category' => 'Piano', 'enabled' => true])->assertOk();
        $this->getJson('/api/v1/forum?view=following')->assertJsonPath('found', 2);
        $this->getJson('/api/v1/public-forum')->assertJsonPath('following', []);
        $this->actingAsCognito(User::factory()->create())->getJson('/api/v1/forum?view=following')->assertJsonPath('found', 0);
    }

    public function test_custom_tags_follow_post_visibility_and_filtering(): void
    {
        $this->withConfirmedCognitoSetup();
        $this->actingAsCognito($this->member());
        $payload = ['action' => 'start', 'title' => 'Best scales to start with', 'body' => 'What works?', 'tags' => ['Piano', 'ear   training', 'EAR TRAINING']];
        $id = $this->postJson('/api/v1/forum', $payload)->assertCreated()->json('id');
        $this->getJson('/api/v1/public-forum')->assertJsonMissingPath('categories.Ear training');
        DB::table('forum_posts')->where('id', $id)->update(['status' => 'published']);
        $this->getJson('/api/v1/public-forum?category=Ear%20training')->assertJsonPath('found', 1)->assertJsonPath('posts.0.tags', ['Piano', 'Ear training']);
        $this->postJson('/api/v1/forum', ['action' => 'interest', 'category' => 'Ear training', 'enabled' => true])->assertOk();
        $this->getJson('/api/v1/forum?view=following')->assertJsonPath('found', 1);
        foreach ([[], ['<script>'], ['One', 'Two', 'Three', 'Four']] as $tags) {
            $this->postJson('/api/v1/forum', ['tags' => $tags] + $payload)->assertUnprocessable();
        }
    }

    public function test_only_teacher_dashboard_can_read_private_threads_replies_and_images(): void
    {
        $this->withConfirmedCognitoSetup();
        Storage::fake('local');
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $teacher = User::factory()->create();
        $teacher->assignRole(Role::findOrCreate('teacher', 'web'));
        $other = User::factory()->create();
        $file = UploadedFile::fake()->createWithContent('lesson.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a++sAAAAASUVORK5CYII='));
        $payload = ['action' => 'start', 'title' => 'Staff discussion', 'dashboard' => true, 'tags' => ['Staff notes'], 'audience' => 'private', 'body' => 'Question here', 'formatted' => '<b>Question</b> here 🎵<img onerror=x>'];
        $this->actingAsCognito($other)->postJson('/api/v1/forum', $payload)->assertForbidden();
        $id = $this->actingAsCognito($admin)->postJson('/api/v1/forum', $payload + ['images' => [$file], 'alt' => ['A diagram']])->assertCreated()->json('id');
        $reply = $this->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $id, 'audience' => 'public', 'body' => 'Response'])->assertCreated()->json('id');
        $this->assertDatabaseHas('forum_posts', ['id' => $reply, 'private' => true]);
        $this->getJson('/api/v1/public-forum?dashboard=1&q=Staff')->assertJsonPath('total', 0)->assertJsonMissingPath('categories.Staff notes');
        $this->getJson('/api/v1/public-forum/image/'.$id.'/0')->assertNotFound();
        $this->actingAsCognito($other)->getJson('/api/v1/forum?dashboard=1&topic='.$id)->assertNotFound();
        $this->getJson('/api/v1/forum/image/'.$id.'/0')->assertNotFound();
        $this->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $reply, 'body' => 'Response'])->assertNotFound();
        $this->actingAsCognito($teacher)->getJson('/api/v1/forum?topic='.$id)->assertNotFound();
        $this->getJson('/api/v1/forum?dashboard=1&topic='.$id)->assertOk()->assertJsonCount(2, 'posts')->assertJsonPath('posts.0.images.0', 'A diagram')
            ->assertJsonPath('posts.0.formatted', '<b>Question</b> here 🎵&lt;img onerror=x&gt;');
        $this->getJson('/api/v1/forum/image/'.$id.'/0')->assertOk()->assertHeader('Content-Type', 'image/png');
        foreach (['Love', 'Support'] as $reaction) {
            $this->postJson('/api/v1/forum', ['action' => 'like', 'enabled' => true, 'post' => $id, 'reaction' => $reaction])->assertOk();
        }
        $this->getJson('/api/v1/forum?dashboard=1&view=feed')->assertJsonPath('posts.0.likes', 1)->assertJsonPath('posts.0.reaction', 'Support');
        $this->assertSame(1, ForumImpact::forUser($admin->id)['reaction']);
    }

    public function test_admin_insights_and_public_discovery_exclude_private_and_unpublished_content(): void
    {
        $this->withConfirmedCognitoSetup();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $user = User::factory()->create();
        $url = '/api/v1/insights/forum';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAsCognito($user)->getJson($url)->assertForbidden();
        $this->travelTo(now()->startOfDay()->addHour());
        $root = $this->topic('published', $user->id);
        $second = $this->topic('published', $admin->id);
        $hidden = $this->topic('published', $admin->id);
        DB::table('forum_posts')->where('id', $hidden)->update(['private' => true]);
        $this->topic('pending', $user->id);
        $archive = $this->topic();
        DB::table('forum_posts')->where('id', $archive)->update(['wp_id' => 500, 'wp_author' => 30]);
        foreach ([$root, $second, $hidden] as $id) {
            \App\Services\ForumTags::attach($id, ['Piano']);
        }
        $this->travel(1)->hour();
        $self = $this->topic('published', $user->id);
        DB::table('forum_posts')->where('id', $self)->update(['topic_id' => $root, 'title' => null]);
        $this->travel(1)->day();
        $response = $this->actingAsCognito($admin)->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $root, 'body' => 'Use a slow tempo'])->assertCreated()->json('id');
        $this->getJson($url)->assertOk()->assertJson(['questions' => 2, 'answered' => 1, 'replyCount' => 2, 'returning' => 1, 'contributors' => 2, 'medianSeconds' => 90000, 'waiting' => 1]);
        $this->getJson('/api/v1/forum?dashboard=1&topic='.$hidden)->assertJsonPath('posts.0.profile.posts', 2);
        $this->getJson('/api/v1/public-forum?topic='.$archive)->assertJsonPath('posts.0.profile.posts', 1)
            ->assertJsonPath('posts.0.xp', 0)->assertJsonMissingPath('posts.0.wp_author');
        $this->getJson($url.'?period=all')->assertJsonPath('pending', true);
        $this->artisan('insights:refresh')->assertSuccessful();
        $this->getJson($url.'?period=all')->assertJsonPath('questions', 3);
        $this->getJson($url.'?period=bad')->assertUnprocessable();
        $this->actingAsCognito($user)->postJson('/api/v1/forum', ['action' => 'interest', 'category' => 'Piano', 'enabled' => true])->assertOk();
        $this->getJson('/api/v1/forum?topic='.$root)->assertJsonCount(1, 'related')->assertJsonPath('alerts.0.id', $response)
            ->assertJsonPath('posts.2.profile.posts', 2)->assertJsonPath('matched.0.slug', $second.'-practising-scales');
        $this->postJson('/api/v1/forum', ['action' => 'read', 'post' => $response])->assertOk();
        $this->getJson('/api/v1/forum?compose=1')->assertJsonCount(0, 'alerts')->assertJsonCount(3, 'suggestions');
        $this->getJson('/api/v1/public-forum')->assertJsonMissingPath('alerts');
    }

    public function test_archive_levels_count_distinct_public_commenters_without_awarding_login_xp(): void
    {
        $this->withConfirmedCognitoSetup();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $root = $this->topic();
        DB::table('forum_posts')->where('id', $root)->update(['wp_author' => 46, 'wp_id' => 200]);
        foreach ([46, 7, 7, 10, 0, 11] as $i => $author) {
            $id = $this->topic();
            DB::table('forum_posts')->where('id', $id)->update(['topic_id' => $root, 'title' => null, 'wp_id' => 201 + $i, 'wp_author' => $author, 'private' => $author === 11]);
        }
        $this->getJson('/api/v1/public-forum?topic='.$root)->assertOk()->assertJsonPath('posts.0.xp', 10);
        $this->actingAsCognito($admin)->postJson('/api/v1/forum', ['action' => 'like', 'post' => $root, 'enabled' => true])->assertOk();
        $this->getJson('/api/v1/forum?dashboard=1&topic='.$root)->assertJsonPath('posts.0.xp', 12);
        $this->assertSame(0, ForumImpact::xp(ForumImpact::forUser($admin->id)));
    }

    public function test_members_only_posts_stay_off_forum_and_replies_inherit_access(): void
    {
        $this->withConfirmedCognitoSetup();
        $member = $this->member();
        $payload = ['action' => 'start', 'tags' => ['Piano'], 'title' => 'Member question', 'body' => 'Try this', 'audience' => 'dashboard'];
        $this->actingAsCognito($member)->postJson('/api/v1/forum', $payload)->assertUnprocessable();
        $id = $this->postJson('/api/v1/forum', $payload + ['dashboard' => 1])->assertCreated()->json('id');
        DB::table('forum_posts')->where('id', $id)->update(['status' => 'published']);
        $this->getJson('/api/v1/public-forum?dashboard=1&topic='.$id)->assertNotFound();
        $this->actingAsCognito($member)->getJson('/api/v1/forum?topic='.$id)->assertNotFound();
        $this->getJson('/api/v1/forum?dashboard=1&topic='.$id)->assertOk()->assertJsonPath('posts.0.membersOnly', true);
        $reply = $this->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $id, 'body' => 'Also this'])->assertCreated()->json('id');
        $this->assertDatabaseHas('forum_posts', ['id' => $reply, 'private' => true, 'members_only' => true]);
    }

    public function test_comment_edits_keep_the_approved_reply_public_until_review(): void
    {
        $this->withConfirmedCognitoSetup();
        $author = $this->member();
        $reader = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $root = $this->topic();
        $thread = '/api/v1/forum?topic='.$root;
        $public = '/api/v1/public-forum?topic='.$root;
        $reply = $this->actingAsCognito($author)->postJson('/api/v1/forum', [
            'action' => 'reply', 'post' => $root, 'body' => 'Original reply',
        ])->assertCreated()->assertJsonPath('pending', true)->json('id');
        $this->travel(10)->minutes();
        $reject = ['action' => 'reject', 'post' => $reply, 'reasons' => ['Profanity or offensive language']];
        $this->actingAsCognito($admin)->postJson('/api/v1/forum', $reject)->assertOk();
        $this->actingAsCognito($reader)->getJson($thread)->assertJsonCount(1, 'posts');
        $this->actingAsCognito($author)->getJson($thread)->assertJsonPath('posts.1.flagReasons', $reject['reasons']);
        $this->getJson('/api/v1/forum?view=feed&dashboard=1')->assertJsonMissingPath('flags');
        $this->postJson('/api/v1/forum', ['action' => 'edit', 'post' => $reply, 'body' => 'Original reply'])
            ->assertJsonPath('pending', true);
        $this->getJson($thread)->assertJsonMissingPath('posts.1.flagReasons');
        $this->getJson($public)->assertJsonCount(1, 'posts');
        $approve = ['action' => 'approve', 'post' => $reply];
        $this->actingAsCognito($admin)->postJson('/api/v1/forum', $approve)->assertOk();
        $edit = ['action' => 'edit', 'post' => $reply];
        $this->actingAsCognito($author)->postJson('/api/v1/forum', $edit + ['body' => 'First edit'])->assertJsonPath('pending', true);
        $this->getJson($thread)->assertJsonPath('posts.1.body', 'First edit');
        $this->actingAsCognito($reader)->getJson($thread)->assertJsonPath('posts.1.body', 'Original reply');
        $this->getJson($public)->assertJsonPath('posts.1.body', 'Original reply');
        $this->actingAsCognito($admin)->getJson('/api/v1/forum?view=review')->assertJsonPath('posts.0.body', 'First edit');
        $reject = ['action' => 'reject', 'post' => $reply];
        $this->postJson('/api/v1/forum', $reject)->assertUnprocessable();
        $this->postJson('/api/v1/forum', $reject + ['reasons' => ['Spam or self-promotion']])->assertOk();
        $this->getJson('/api/v1/moderation-history/comments')->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.status', 'rejected')->assertJsonPath('reviews.0.feedback', 'Spam or self-promotion')
            ->assertJsonPath('reviews.0.body', 'Original reply')->assertDontSee('First edit');
        $this->getJson($public)->assertJsonPath('posts.1.body', 'Original reply')->assertJsonMissingPath('posts.1.flagReasons');
        $this->actingAsCognito($author)->getJson($thread)->assertJsonPath('posts.1.body', 'First edit')
            ->assertJsonPath('posts.1.flagReasons.0', 'Spam or self-promotion');
        $this->postJson('/api/v1/forum', $edit + ['body' => 'Second edit'])->assertJsonPath('pending', true);
        $this->actingAsCognito($admin)->postJson('/api/v1/forum', $approve)->assertOk();
        $this->getJson($public)->assertJsonPath('posts.1.body', 'Second edit');
        $this->getJson('/api/v1/moderation-history/comments')->assertOk()->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.body', 'Second edit')->assertJsonPath('reviews.0.status', 'approved')
            ->assertJsonPath('reviews.0.feedback', null)->assertDontSee('First edit');
        $this->getJson('/api/v1/insights/forum?period=30')->assertJsonPath('turnaround.comments.count', 4)
            ->assertJsonPath('turnaround.comments.average', 150);
        $another = $this->actingAsCognito($author)->postJson('/api/v1/forum', [
            'action' => 'reply', 'post' => $root, 'body' => 'Another reply',
        ])->assertCreated()->json('id');
        $this->actingAsCognito($admin)->postJson('/api/v1/forum', [
            'action' => 'reject', 'post' => $another, 'reasons' => ['Spam or self-promotion'],
        ])->assertOk();
        $this->actingAsCognito($author)->postJson('/api/v1/forum', ['action' => 'delete', 'post' => $another])->assertOk();
        $this->actingAsCognito($admin)->getJson('/api/v1/moderation-history/comments')->assertDontSee('Another reply');
        $this->assertDatabaseHas('forum_posts', ['id' => $another, 'status' => 'removed', 'flag_reasons' => null, 'body' => '']);
    }

    public function test_owner_edits_are_reviewed_and_deletion_preserves_xp(): void
    {
        $this->withConfirmedCognitoSetup();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('administrator', 'web'));
        $root = $this->topic('published', $owner->id);
        $reply = $this->actingAsCognito($admin)->postJson('/api/v1/forum', ['action' => 'reply', 'post' => $root, 'body' => 'Original'])->assertCreated()->json('id');
        $edit = ['action' => 'edit', 'post' => $root, 'title' => 'Changed title', 'body' => 'Revised'];
        $delete = ['action' => 'delete', 'post' => $root];
        $this->postJson('/api/v1/forum', $edit)->assertForbidden();
        $this->postJson('/api/v1/forum', $delete)->assertForbidden();
        $this->postJson('/api/v1/forum', ['action' => 'edit', 'post' => $reply, 'body' => 'Updated'])->assertOk();
        $this->actingAsCognito($owner)->postJson('/api/v1/forum', $edit)->assertOk();
        $this->getJson('/api/v1/forum?topic='.$root)->assertJsonPath('posts.0.title', 'Changed title')->assertJsonPath('posts.1.body', 'Updated');
        $this->getJson('/api/v1/public-forum?topic='.$root)->assertJsonPath('posts.0.title', 'Practising scales');
        $this->actingAsCognito($admin)->getJson('/api/v1/forum?view=review')->assertJsonPath('posts.0.revision', true);
        $this->postJson('/api/v1/forum', ['action' => 'approve', 'post' => $root])->assertOk();
        $this->getJson('/api/v1/public-forum?topic='.$root)->assertJsonPath('posts.0.title', 'Changed title');
        $this->actingAsCognito($owner)->postJson('/api/v1/forum', ['action' => 'like', 'post' => $reply, 'enabled' => true])->assertOk();
        $scores = ForumImpact::forUsers([$admin->id, $owner->id]);
        $this->assertGreaterThan(0, ForumImpact::xp($scores[$admin->id]));
        $this->postJson('/api/v1/forum', $delete)->assertOk();
        $this->getJson('/api/v1/forum?topic='.$root)->assertNotFound();
        $this->assertDatabaseHas('forum_posts', ['id' => $reply, 'body' => '', 'status' => 'deleted']);
        $this->assertSame($scores, ForumImpact::forUsers([$admin->id, $owner->id]));
    }

    public function test_deleting_one_comment_keeps_its_follow_ups(): void
    {
        $this->withConfirmedCognitoSetup();
        $author = $this->member();
        $root = $this->topic();
        $comment = $this->topic('published', $author->id);
        $child = $this->topic();
        DB::table('forum_posts')->where('id', $comment)->update(['topic_id' => $root]);
        DB::table('forum_posts')->where('id', $child)->update(['topic_id' => $root, 'parent_id' => $comment]);
        $this->actingAsCognito($author)->postJson('/api/v1/forum', ['action' => 'delete', 'post' => $comment])->assertOk();
        $this->getJson('/api/v1/public-forum?topic='.$root)->assertJsonCount(2, 'posts')->assertJsonPath('posts.1.id', $child)->assertJsonPath('posts.1.parent', null);
    }
}
