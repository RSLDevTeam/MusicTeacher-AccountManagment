<?php

namespace App\Http\Controllers;

use App\Services\Turnaround;
use App\Models\User;
use App\Services\ForumDiscovery;
use App\Services\ForumImpact;
use App\Services\ForumMentions;
use App\Services\ForumTags;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ForumController extends Controller
{
    private function teacher(?User $user): bool
    {
        return $user && ($user->can('view-dashboard') || ($user->account_type !== 'community' && ($user->hasRole('teacher') ||
            DB::table('imported_teacher_profiles')->where('user_id', $user->id)
                ->where(fn ($q) => $q->whereNotNull('wordpress_user_id')->orWhereIn('id',
                    DB::table('teacher_profile_reviews')->select('profile_id')->where('status', 'approved')))->exists())));
    }

    public function avatar(Request $request, int $id)
    {
        return $this->image($request, $id, null);
    }

    public function image(Request $request, int $id, ?int $index)
    {
        $viewer = $request->routeIs('forum.image', 'forum.avatar') ? $request->user() : null;
        $post = DB::table('forum_posts')->find($id);
        abort_unless($post, 404);
        if (! ($post->status === 'pending' && $viewer?->can('view-dashboard'))) {
            $visible = $this->posts($this->teacher($viewer), $viewer?->id, $viewer !== null);
            abort_unless((clone $visible)->where('id', $id)->exists() &&
                (! $post->topic_id || $visible->where('id', $post->topic_id)->exists()), 404);
        }
        if ($index === null) {
            $path = DB::table('admin_profiles as a')->join('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.user_id', $post->user_id)->where('u.account_type', 'community')
                ->whereNotIn('a.user_id', User::administratorIds())->value('a.photo');
            abort_unless($path && Storage::disk('local')->exists($path), 404);

            return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        $image = json_decode($post->images ?? '[]', true)[$index] ?? null;
        abort_unless($image, 404);

        return Storage::disk('local')->response($image['path'], null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function posts(bool $dashboard = false, ?int $author = null, bool $members = false): Builder
    {
        return DB::table('forum_posts')->when(! $dashboard, fn ($query) => $query->where(fn ($scope) => $scope
            ->where('private', false)->when($members, fn ($q) => $q->orWhere('members_only', true))))->where(function ($query) use ($author) {
            $query->whereIn('status', app()->environment('local') ? ['published', 'preview'] : ['published']);
            if ($author !== null) {
                $query->orWhere(fn ($own) => $own->whereIn('status', ['pending', 'rejected'])->where('user_id', $author));
            }
        });
    }

    public function sitemap(): JsonResponse
    {
        $slugs = $this->posts()->where('board_id', DB::table('forum_boards')->where('slug', 'music-teacher')->value('id'))
            ->where('status', 'published')->where('members_only', false)->whereNull('topic_id')
            ->select('id', 'title')->lazyById(1000)
            ->map(fn ($topic) => ForumDiscovery::link($topic)['slug']);

        return response()->json($slugs->values()->all());
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => 'nullable|string|max:100', 'category' => 'nullable|string|max:60',
            'page' => 'nullable|integer|min:1|max:100000', 'topic' => 'nullable|integer|min:1',
            'view' => 'nullable|in:latest,active,unanswered,popular,mine,saved,following,feed,review',
        ]);
        $viewer = $request->routeIs('forum.member') ? $request->user() : null;
        $uid = $viewer?->id;
        $teacher = $this->teacher($viewer);
        $dashboard = $viewer && $request->boolean('dashboard');
        $view = $request->input('view', 'active');
        $board = DB::table('forum_boards')->where('slug', 'music-teacher')->firstOrFail();
        $topics = $this->posts($dashboard && $teacher, $uid, $dashboard)->where('board_id', $board->id)->whereNull('forum_posts.topic_id');
        $replies = $this->posts($dashboard && $teacher, $uid, $dashboard)->whereIn('topic_id', (clone $topics)->select('id'));
        $categories = (clone $topics)->groupBy('category')->selectRaw('category, count(*) as total')->orderByDesc('total')->pluck('total', 'category');
        $tags = DB::table('forum_tags')->whereIn('post_id', (clone $topics)->select('id'))->groupBy('tag')->selectRaw('tag,count(*) as total')->pluck('total', 'tag');
        $counts = (clone $replies)->selectRaw('topic_id, count(*) as replies, max(created_at) as latest')->groupBy('topic_id');
        $unanswered = (clone $topics)->where('closed', false)->whereNotIn('id', (clone $replies)->select('topic_id'))->count();
        $following = $uid ? DB::table('forum_interests')->where('user_id', $uid)->where('board_id', $board->id)->pluck('category')->all() : [];
        $base = [
            'canPostPrivately' => $dashboard,
            'following' => array_values(array_intersect($following, [...ForumTags::defaults(), ...$tags->keys()->all()])),
            'categories' => collect(ForumTags::defaults())->mapWithKeys(fn ($tag) => [$tag => 0])->merge($categories)->merge($tags)->sortDesc(),
            'total' => $categories->sum(), 'responses' => (clone $replies)->count(),
            'unanswered' => $unanswered,
        ];
        $actions = DB::table('forum_actions')->where('user_id', $uid);
        $likes = DB::table('forum_actions')->where('kind', 'like')->whereColumn('post_id', 'forum_posts.id')->selectRaw('count(*)');
        $list = (clone $topics)->leftJoinSub($counts, 'stats', 'stats.topic_id', '=', 'forum_posts.id')
            ->select('forum_posts.*')->selectRaw('coalesce(stats.replies,0) as replies, coalesce(stats.latest,forum_posts.created_at) as active')
            ->selectSub($likes, 'likes');
        $match = null;
        $thread = $request->integer('topic');
        if ($view === 'review') {
            abort_unless($viewer?->can('view-dashboard'), 403);
        }
        if ($thread) {
            $list->where('forum_posts.id', $thread);
        } elseif ($view === 'review') {
            $list = DB::table('forum_posts')->where('board_id', $board->id)->where(fn ($q) => $q->where('status', 'pending')->orWhereNotNull('pending_edit'))->oldest('id');
        } else {
            if ($category = $request->input('category')) {
                $list->where(fn ($query) => $query->where('category', $category)->orWhereIn('id', DB::table('forum_tags')->where('tag', $category)->select('post_id')));
            }
            $q = trim((string) $request->input('q'));
            if ($q !== '') {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
                $match = (clone $replies)->whereRaw("body like ? escape '!'", [$pattern]);
                $list->where(fn ($query) => $query->whereRaw("title like ? escape '!'", [$pattern])
                    ->orWhereIn('id', DB::table('forum_tags')->whereRaw("tag like ? escape '!'", [$pattern])->select('post_id'))
                    ->orWhereRaw("body like ? escape '!'", [$pattern])->orWhereIn('id', (clone $match)->select('topic_id')));
            }
            if ($view === 'unanswered') {
                $list->whereNull('stats.topic_id')->where('closed', false);
            }
            if (in_array($view, ['mine', 'saved', 'following', 'feed'])) {
                abort_unless($viewer, 401);
                if ($view === 'mine') {
                    $list->where(fn ($query) => $query->where('user_id', $uid)->orWhereIn('id', (clone $replies)->where('user_id', $uid)->select('topic_id')));
                } elseif ($view === 'feed') {
                    if ($dashboard && ! $category && $q === '' && $request->integer('page', 1) === 1) {
                        $base['featured'] = ForumDiscovery::featured($topics, $replies, $uid);
                    }
                    $draft = json_decode(DB::table('imported_teacher_profiles')->where('user_id', $uid)->value('draft') ?? '{}', true);
                    $instruments = $draft['instruments'] ?? [];
                    $interests = array_intersect($base['categories']->keys()->all(), is_array($instruments) ? $instruments : array_map('trim', explode(',', $instruments)));
                    $interests = array_unique([...$following, ...$interests]);
                    $list->orderByRaw("case when id in (select post_id from forum_tags where tag in (".implode(',', array_fill(0, count($interests) + 1, '?')).')) then 1 else 2 end', ['', ...array_values($interests)]);
                } else {
                    $list->where(function ($query) use ($actions, $view, $following) {
                        $query->whereIn('id', (clone $actions)->where('kind', $view === 'saved' ? 'save' : 'follow')->select('post_id'));
                        if ($view === 'following') {
                            $query->orWhereIn('category', $following)->orWhereIn('id', DB::table('forum_tags')->whereIn('tag', $following)->select('post_id'));
                        }
                    });
                }
            }
            if ($view === 'popular') {
                $list->orderByDesc('replies')->orderByDesc('likes');
            }
            $list->orderByDesc($view === 'latest' ? 'forum_posts.created_at' : 'active')->orderByDesc('forum_posts.id');
        }
        $results = $list->paginate(12, ['*'], 'page', $thread ? 1 : max(1, $request->integer('page', 1)));
        $rows = $results->getCollection();
        if ($thread) {
            abort_if($rows->isEmpty(), 404);
            $rows = $rows->concat((clone $replies)->where('topic_id', $thread)->select('forum_posts.*')->selectSub($likes, 'likes')->orderBy('created_at')->orderBy('id')->get());
        }
        $directory = $profiles = $legacyProfiles = $archiveScores = [];
        if ($dashboard && ! $thread && in_array($view, ['feed', 'following'])) {
            $base['alerts'] = ForumDiscovery::alerts((clone $topics)->whereNotIn('status', ['pending', 'rejected']), (clone $replies)->whereNotIn('status', ['pending', 'rejected']), $uid);
        }
        if (! $dashboard && $view !== 'review') {
            $base += ForumDiscovery::recommendations((clone $topics)->whereNotIn('status', ['pending', 'rejected']), (clone $replies)->whereNotIn('status', ['pending', 'rejected']), $uid, $following, $thread, $request->boolean('compose'));
        }
        if ($view !== 'review') {
            // Dashboard cards also show public activity only.
            $publicTopics = $this->posts()->where('board_id', $board->id)->whereNull('topic_id');
            $publicReplies = $this->posts()->whereIn('topic_id', (clone $publicTopics)->select('id'));
            // Only link claimed, visible teachers. The website reads photos and details from its public directory.
            $directory = DB::table('imported_teacher_profiles')
                ->whereIn('user_id', $rows->pluck('user_id')->filter()->unique())
                ->whereNotIn('user_id', User::administratorIds())->whereNotNull('linked_at')->whereNotNull('wordpress_user_id')->where('draft->visibility', 'show')
                ->pluck('slug', 'user_id')->all();
            $profiles = ForumDiscovery::profiles($publicTopics, $publicReplies, $rows->pluck('user_id')->filter()->unique()->all());
            $legacyProfiles = ForumDiscovery::profiles($publicTopics, $publicReplies, $rows->whereNull('user_id')->pluck('wp_author')->filter()->unique()->all(), true);
            $archiveScores = ForumDiscovery::archiveScores($publicTopics, $publicReplies, array_keys($legacyProfiles));
        }
        $matches = $match?->whereIn('topic_id', $rows->pluck('id'))->orderBy('id')->get(['topic_id', 'id', 'body'])->groupBy('topic_id');
        $mine = $uid ? $actions->whereIn('post_id', $rows->pluck('id'))->get()->groupBy('post_id') : collect();
        $useful = DB::table('forum_actions')->where('kind', 'useful')->whereIn('post_id', $rows->pluck('id'))->pluck('post_id');
        $reactors = $viewer ? DB::table('forum_actions as a')->join('users as u', 'u.id', '=', 'a.user_id')->whereIn('a.post_id', $rows->pluck('id'))->where('a.kind', 'like')->get(['a.post_id', 'a.user_id', 'a.reaction', 'u.name', 'u.account_type']) : collect();
        $participants = $rows->pluck('user_id')->merge($reactors->pluck('user_id'))->filter()->unique();
        $admins = User::administratorIds()->whereIn('users.id', $participants)->pluck('users.id')->flip();
        $scores = array_map([ForumImpact::class, 'xp'], ForumImpact::forUsers($participants->diff($admins->keys())->all()));
        $labels = DB::table('forum_tags')->whereIn('post_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('post_id');
        $groups = $reactors->groupBy('post_id');
        $mentioned = ForumMentions::directory($rows);
        $originals = $view === 'review' ? DB::table('forum_posts')
            ->whereIn('id', $rows->pluck('topic_id')->filter()->unique())
            ->get(['id', 'title', 'body', 'author'])->keyBy('id') : collect();
        $members = DB::table('admin_profiles as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.user_id', $participants->diff($admins->keys()))->where('u.account_type', 'community')
            ->whereNotNull('a.photo')->pluck('a.handle', 'a.user_id');
        $community = DB::table('users')->whereIn('id', $participants)->where('account_type', 'community')->pluck('id')->flip();
        $data = $rows->map(function ($post) use ($community, $members, $originals, $admins, $mentioned, $directory, $profiles, $legacyProfiles, $archiveScores, $groups, $dashboard, $labels, $scores, $useful, $matches, $mine, $uid, $thread, $view, $request) {
            $slug = ForumDiscovery::link($post)['slug'];
            $reviewData = $view === 'review' ? [
                'original' => $originals->get($post->topic_id),
                'reviewVersion' => $this->reviewVersion($post),
            ] : [];
            $revision = $post->pending_edit && ($view === 'review' || ($uid && $post->user_id === $uid));
            if ($revision) {
                $post = (object) array_replace((array) $post, json_decode($post->pending_edit, true));
            }
            if ($uid && $post->user_id === $uid && ($post->flag_reasons || $post->status === 'rejected')) {
                $reviewData['flagReasons'] = json_decode($post->flag_reasons ?? '[]', true);
                if ($post->flagged_edit) {
                    $reviewData['flaggedEdit'] = true;
                    $post = (object) array_replace((array) $post, json_decode($post->flagged_edit, true));
                }
            }
            $hit = $matches?->get($post->id)?->first();
            $text = $hit->body ?? $post->body;
            $originalText = $text;
            if (! $dashboard && ! $thread && $view !== 'review') {
                $index = mb_stripos($text, (string) $request->input('q'));
                $start = max(0, (int) $index - 50);
                $text = ($start ? '…' : '').Str::limit(mb_substr($text, $start), 190);
            }

            $people = [];
            $reaction = null;
            foreach ($groups->get($post->id, []) as $person) {
                $kind = $person->reaction ?? 'Like';
                if ($person->user_id === $uid) {
                    $reaction = $kind;
                } else {
                    $people[$kind][] = [
                        ...($person->account_type === 'community' ? ['community' => true] : []),
                        'name' => $person->name, 'xp' => $scores[$person->user_id] ?? 0,
                        ...($admins->has($person->user_id) ? ['teamTitle' => User::teamTitle($person->user_id)] : []),
                    ];
                }
            }

            return [
                ...$reviewData,
                'memberHandle' => $members->get($post->user_id),
                'community' => $community->has($post->user_id),
                'pending' => $post->status === 'pending' || $revision, 'revision' => $revision, 'membersOnly' => (bool) $post->members_only,
                'mentions' => $hit ? [] : ForumMentions::present($post->mentions ?? null, $mentioned),
                'directorySlug' => $directory[$post->user_id] ?? null,
                'profile' => $post->user_id ? ($profiles[$post->user_id] ?? null) : ($legacyProfiles[$post->wp_author] ?? null), 'reaction' => $reaction, 'people' => (object) $people, 'private' => (bool) $post->private,
                'formatted' => ($dashboard || $thread || $view === 'review') ? $post->formatted : null,
                'images' => array_column(json_decode($post->images ?? '[]', true), 'alt'),
                'id' => $post->id, 'title' => $post->title, 'slug' => $slug,
                'teamTitle' => $admins->has($post->user_id) ? User::teamTitle($post->user_id) : null,
                'tags' => $labels->get($post->id)?->pluck('tag') ?? [$post->category], 'xp' => $post->user_id ? ($scores[$post->user_id] ?? 0) : ($archiveScores[$post->wp_author] ?? null), 'category' => $post->category, 'author' => $post->author, 'body' => $text, 'date' => $post->created_at,
                'active' => $post->active ?? $post->created_at, 'closed' => (bool) $post->closed,
                'replies' => (int) ($post->replies ?? 0), 'likes' => (int) ($post->likes ?? 0),
                'useful' => $useful->contains($post->id), 'mine' => $uid && $uid === $post->user_id, 'actions' => $mine->get($post->id)?->pluck('kind') ?? [],
                'truncated' => $text !== $originalText,
                'match' => $hit?->id, 'parent' => $post->parent_id, 'topic' => $post->topic_id,
            ];
        });

        return response()->json($base + ['posts' => $data, 'found' => $results->total(), 'pages' => $results->lastPage(), 'page' => $results->currentPage()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function mentions(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $data = $request->validate(['topic' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:60|regex:/^[a-z0-9_.-]+$/i']);
        $topic = $data['topic'] ?? null;
        if ($topic) {
            abort_unless($this->posts($this->teacher($viewer), $viewer->id, true)->whereNull('topic_id')->find($topic), 404);
        }
        $prefix = str_replace('_', '!_', $data['q'] ?? '');

        return response()->json(ForumMentions::eligible($viewer, $topic)
            ->whereRaw("p.slug like ? escape '!'", [$prefix.'%'])->orderBy('p.slug')->limit(6)
            ->get(['p.slug as handle', 'u.name']));
    }

    private function reviewVersion(object $post): string
    {
        return hash('sha256', json_encode([$post->title, $post->body, $post->pending_edit, $post->status]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:interest,start,reply,like,save,follow,useful,tried,approve,reject,read,edit,delete',
            'reasons' => 'required_if:action,reject|array|list|min:1|max:5',
            'reasons.*' => 'required|string|distinct|in:Spam or self-promotion,Profanity or offensive language,Harassment or personal attacks,Personal or sensitive information,Off-topic or duplicate content',
            'reviewVersion' => 'sometimes|string|size:64',
            'post' => 'required_unless:action,start,interest|integer|min:1',
            'title' => 'required_if:action,start|string|min:6|max:150',
            'category' => 'required_if:action,interest|string|max:60',
            'tags' => 'sometimes|array|list|min:1|max:3',
            'tags.*' => 'required|string|max:32',
            'body' => 'required_if:action,start,reply,edit|string|min:3|max:6000',
            'audience' => 'sometimes|in:public,private,dashboard',
            'dashboard' => 'sometimes|boolean',
            'reaction' => 'sometimes|in:Like,Love,Celebrate,Insightful,Spot on,Support,Funny',
            'formatted' => 'sometimes|string|max:24000',
            'images' => 'sometimes|array|list|max:3',
            'images.*' => 'required|file|image|mimes:jpeg,png,webp|max:2048|dimensions:max_width=8000,max_height=8000',
            'alt' => 'sometimes|array|max:3',
            'alt.*' => 'nullable|string|max:250',
            'enabled' => 'required_if:action,interest,like,save,follow,useful,tried|boolean',
        ]);
        $viewer = $request->user();
        $action = $data['action'];
        $dashboard = $this->teacher($viewer);
        abort_if(($data['audience'] ?? 'public') === 'private' && ! $dashboard, 403);
        abort_if(($data['audience'] ?? 'public') !== 'public' && ! $request->boolean('dashboard'), 422);
        if (in_array($action, ['approve', 'reject'])) {
            abort_unless($viewer->can('view-dashboard'), 403);
            DB::transaction(function () use ($data, $action, $viewer) {
                $query = DB::table('forum_posts')->where('id', $data['post']);
                $post = (clone $query)->lockForUpdate()->first();
                $revision = $post?->status === 'published' && $post->pending_edit;
                abort_unless($revision || $post?->status === 'pending', 409);
                if (isset($data['reviewVersion'])) {
                    abort_unless($this->reviewVersion($post) === $data['reviewVersion'], 409);
                }
                $approve = $action === 'approve';
                $edit = $revision ? json_decode($post->pending_edit, true) : [];
                $changes = $approve ? $edit : [];
                if (! $revision) {
                    if ($approve) {
                        foreach (array_filter([$post->topic_id, $post->parent_id]) as $parent) {
                            abort_unless($this->posts(true)->where('id', $parent)->exists(), 409, 'Approve the parent post first.');
                        }
                    }
                    $changes['status'] = $approve ? 'published' : 'rejected';
                }
                if ($approve && isset($data['body'])) {
                    // Moderator replacements are plain text. Never publish the old HTML or mentions.
                    $changes['body'] = $data['body'];
                    $changes['formatted'] = null;
                    $changes['mentions'] = null;
                }
                if ($approve && ! $post->topic_id && isset($data['title'])) {
                    $changes['title'] = $data['title'];
                }
                $submittedAt = $post->queued_at ?? ($revision ? null : $post->created_at);
                // One decision per post. Never copy comment text into the review history.
                DB::table('forum_reviews')->upsert([[
                    'post_id' => $post->id,
                    'reviewer_id' => $viewer->id,
                    'status' => $approve ? 'approved' : 'rejected',
                    'revision' => $revision,
                    'edited' => $approve && (
                        ($changes['body'] ?? $post->body) !== ($edit['body'] ?? $post->body)
                        || ($changes['title'] ?? $post->title) !== ($edit['title'] ?? $post->title)
                    ),
                    'feedback' => $approve ? null : implode("\n", $data['reasons']),
                    'submitted_at' => $submittedAt,
                    'reviewed_at' => now(),
                ]], ['post_id']);
                Turnaround::record('comments', $submittedAt);
                $query->update($changes + [
                    'queued_at' => null,
                    'pending_edit' => null,
                    'flagged_edit' => ! $approve && $revision ? $post->pending_edit : null,
                    'flag_reasons' => $approve ? null : json_encode($data['reasons'], JSON_THROW_ON_ERROR),
                ]);
            });
            // Future subscription notifications belong after a committed approval only.

            return response()->json(['ok' => true]);
        }
        $board = DB::table('forum_boards')->where('slug', 'music-teacher')->firstOrFail();
        if (in_array($action, ['start', 'interest'])) {
            $visible = DB::table('forum_tags')->whereIn('post_id', $this->posts($dashboard, null, true)->where('board_id', $board->id)->select('id'))->distinct()->pluck('tag')->all();
            $available = [...ForumTags::defaults(), ...$visible];
            if ($action === 'start') {
                $tags = ForumTags::normalise($data['tags'] ?? [$data['category'] ?? ''], $available);
                $data['category'] = $tags[0];
            } else {
                abort_unless(in_array($data['category'], $available, true), 422);
            }
        }
        if ($action === 'interest') {
            $key = ['user_id' => $viewer->id, 'board_id' => $board->id, 'category' => $data['category']];
            if ($data['enabled']) {
                DB::table('forum_interests')->insertOrIgnore($key);
            } else {
                DB::table('forum_interests')->where($key)->delete();
            }

            return response()->json(['ok' => true]);
        }
        $post = $action === 'start' ? null : $this->posts($dashboard, $viewer->id, true)->where('board_id', $board->id)->find($data['post']);
        abort_if(! $post && $action !== 'start', 404);
        $root = $post?->topic_id ? $this->posts($dashboard, $viewer->id, true)->find($post->topic_id) : $post;
        abort_if($post && ! $root, 404);
        if (in_array($action, ['start', 'reply'], true) && ! $viewer->can('view-dashboard')
            && $viewer->platformType(DB::table('imported_teacher_profiles')->where('user_id', $viewer->id)->exists()) === 'community') {
            $identity = AdminProfileController::summary($viewer->id);
            abort_unless($viewer->hasCommunityName() && $identity['handle'] && $identity['hasPhoto'], 422,
                'Add your full name, profile photo and handle before posting.');
        }
        $flagged = $post && ($post->status === 'rejected' || ($post->user_id === $viewer->id && $post->flag_reasons));
        abort_if(($flagged || $root?->status === 'rejected') && ! in_array($action, ['edit', 'delete']), 422);
        if (in_array($action, ['edit', 'delete'])) {
            abort_unless($post->user_id === $viewer->id, 403);
            if ($action === 'delete') {
                return $this->remove($root, $post);
            }
            abort_if(! $post->topic_id && empty($data['title']), 422, 'Enter a discussion title.');
        }
        if ($action === 'read') {
            abort_unless($post->topic_id, 422);
            DB::table('forum_actions')->insertOrIgnore(['user_id' => $viewer->id, 'post_id' => $post->id, 'kind' => 'read']);

            return response()->json(['ok' => true]);
        }
        if (in_array($action, ['like', 'save', 'follow', 'useful', 'tried'])) {
            abort_if(in_array($action, ['save', 'follow']) ? $post->topic_id !== null : $post->user_id === $viewer->id, 422);
            abort_if($action === 'useful' && (! $post->topic_id || $root->user_id !== $viewer->id), 403);
            DB::transaction(function () use ($root, $post, $viewer, $action, $data) {
                // Serialise the asker's choice of useful answer and first liked direct reply.
                $this->lockThread($root, $post);
                $key = ['user_id' => $viewer->id, 'post_id' => $post->id, 'kind' => $action];
                $actions = DB::table('forum_actions');
                $answers = DB::table('forum_posts')->where('topic_id', $root->id)->select('id');
                if ($data['enabled']) {
                    if ($action === 'useful') {
                        (clone $actions)->where('kind', 'useful')->whereIn('post_id', $answers)->delete();
                    }
                    if ($action === 'like') {
                        (clone $actions)->updateOrInsert($key, ['reaction' => $data['reaction'] ?? 'Like']);
                    } else {
                        if ($action === 'follow') {
                            $key['follow_from'] = (clone $answers)->where('status', 'published')->max('id') ?? 0;
                        }
                        $actions->insertOrIgnore($key);
                    }
                    if ($action === 'like' && $post->topic_id && ! $post->parent_id && $root->user_id === $viewer->id
                        && ! (clone $actions)->where('kind', 'first')->whereIn('post_id', $answers)->exists()) {
                        $actions->insertOrIgnore(array_replace($key, ['kind' => 'first']));
                    }
                } else {
                    $actions->where($key)->delete();
                }
            });

            return response()->json(['ok' => true]);
        }
        abort_if($root?->closed, 403);
        $xp = ForumImpact::xp(ForumImpact::forUser($viewer->id));
        $status = $viewer->can('view-dashboard') || $xp >= ForumImpact::DIRECT_PUBLISH_XP ? 'published' : 'pending';
        if ($flagged || ($action === 'edit' && $post->pending_edit) || $post?->status === 'pending' || $root?->status === 'pending') {
            $status = 'pending';
        }
        if (isset($data['formatted'])) {
            // Accept only exact formatting tokens, escaping all other markup.
            $html = htmlspecialchars($data['formatted'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
            $data['formatted'] = preg_replace('~&lt;(/?(?:b|strong|i|em|u|ul|ol|li|p|div|blockquote|br))&gt;~', '<$1>', $html);
            $text = trim(html_entity_decode(strip_tags(preg_replace('~<br>|</(?:div|p|li|blockquote)>~', "\n", $data['formatted'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (mb_strlen($text) < 3 || mb_strlen($text) > 6000 || strlen($data['formatted']) > 60000) {
                throw ValidationException::withMessages(['body' => 'Write between 3 and 6,000 characters.']);
            }
            $data['body'] = $text;
        }
        $data['mentions'] = ForumMentions::bind($data['body'], $viewer, $root?->id, $action === 'edit' ? $post : null);
        if ($action === 'edit') {
            $changes = ['mentions' => $data['mentions'], 'body' => $data['body'], 'formatted' => $data['formatted'] ?? null];
            if (! $post->topic_id) {
                $changes['title'] = $data['title'];
            }
            // Keep the last approved version visible while an edit awaits review.
            $review = $status === 'pending' && $post->status === 'published';
            DB::transaction(function () use ($root, $post, $changes, $review) {
                $this->lockThread($root, $post);
                $update = $review ? ['pending_edit' => json_encode($changes, JSON_THROW_ON_ERROR)]
                    : $changes + ['pending_edit' => null];
                if ($review || in_array($post->status, ['pending', 'rejected'])) {
                    $update['queued_at'] = now();
                }
                if ($post->status === 'rejected') {
                    $update['status'] = 'pending';
                }
                DB::table('forum_posts')->where('id', $post->id)->update($update + ['flagged_edit' => null, 'flag_reasons' => null]);
            });

            return response()->json(['id' => $post->id, 'pending' => $status === 'pending']);
        }
        $tags ??= [];
        $images = [];
        try {
            foreach ($data['images'] ?? [] as $index => $file) {
                $path = $file->store('forum-images', 'local');
                abort_unless($path, 503);
                $images[] = ['path' => $path, 'alt' => $data['alt'][$index] ?? ''];
            }
            $id = DB::transaction(function () use ($board, $root, $post, $data, $viewer, $status, $tags, $images) {
                if ($root) {
                    $this->lockThread($root, $post);
                }
                $id = DB::table('forum_posts')->insertGetId([
                    'private' => $root ? $root->private : ($data['audience'] ?? 'public') !== 'public',
                    'members_only' => $root ? $root->members_only : ($data['audience'] ?? '') === 'dashboard',
                    'formatted' => $data['formatted'] ?? null, 'images' => json_encode($images, JSON_THROW_ON_ERROR),
                    'board_id' => $board->id, 'topic_id' => $root?->id, 'parent_id' => $post?->topic_id ? $post->id : null,
                    'mentions' => $data['mentions'],
                    'title' => $root ? null : $data['title'], 'body' => $data['body'], 'category' => $root?->category ?? $data['category'],
                    'queued_at' => $status === 'pending' ? now() : null,
                    'author' => $viewer->name, 'user_id' => $viewer->id, 'status' => $status, 'created_at' => now(),
                ]);

                if (! $root) {
                    ForumTags::attach($id, $tags);
                }

                return $id;
            });

        } catch (\Throwable $error) {
            Storage::disk('local')->delete(array_column($images, 'path'));
            throw $error;
        }

        return response()->json(['id' => $id, 'pending' => $status === 'pending'], 201);
    }

    private function lockThread(object $root, object $post): void
    {
        foreach ([$root->id => $root, $post->id => $post] as $row) {
            $current = DB::table('forum_posts')->where('id', $row->id)->lockForUpdate()->first();
            abort_unless($current && $current->status === $row->status, 409);
            if ($row->id === $post->id) {
                abort_unless($current->pending_edit === $post->pending_edit && $current->flag_reasons === $post->flag_reasons, 409);
            }
        }
    }

    private function remove(object $root, object $post): JsonResponse
    {
        $paths = DB::transaction(function () use ($root, $post) {
            $this->lockThread($root, $post);
            $targets = DB::table('forum_posts')->where('id', $post->id);
            if ($post->topic_id) {
                DB::table('forum_posts')->where('parent_id', $post->id)->update(['parent_id' => $post->parent_id]);
            } else {
                $targets->orWhere('topic_id', $post->id);
            }
            $paths = (clone $targets)->pluck('images')->flatMap(fn ($json) => array_column(json_decode($json ?? '[]', true), 'path'));
            DB::table('forum_tags')->whereIn('post_id', (clone $targets)->select('id'))->delete();
            // Only published rows retain XP. Scrub the content and keep the scoring relationships.
            $targets->update([
                'status' => DB::raw("case when status in ('published', 'deleted') then 'deleted' else 'removed' end"),
                'author' => '', 'title' => null, 'category' => '', 'body' => '', 'formatted' => null,
                'images' => null, 'pending_edit' => null, 'flagged_edit' => null, 'flag_reasons' => null, 'mentions' => null,
            ]);

            return $paths->all();
        });
        Storage::disk('local')->delete($paths);

        return response()->json(['ok' => true]);
    }
}
