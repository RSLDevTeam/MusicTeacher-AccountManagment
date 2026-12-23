<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ForumDiscovery
{
    public static function featured(Builder $topics, Builder $replies, int $viewer): array
    {
        $today = now('UTC')->startOfDay();
        $activity = (clone $replies)->whereNotIn('status', ['pending', 'rejected'])
            ->selectRaw('topic_id, count(*) as replies, max(created_at) as latest')
            ->selectRaw('sum(case when created_at >= ? then 12 when created_at >= ? then 6 else 0 end) as recent',
                [$today->copy()->subDays(7), $today->copy()->subDays(30)])
            ->groupBy('topic_id');
        $likes = DB::table('forum_actions')->where('kind', 'like')->groupBy('post_id')->selectRaw('post_id, count(*) as likes');
        $pool = (clone $topics)->whereNotIn('status', ['pending', 'rejected'])->where('closed', false)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $viewer))
            ->leftJoinSub($activity, 'activity', 'activity.topic_id', '=', 'forum_posts.id')
            ->leftJoinSub($likes, 'reactions', 'reactions.post_id', '=', 'forum_posts.id')
            // Bound historical popularity so a recent conversation can overtake an archive favourite.
            ->orderByRaw('coalesce(recent,0) + case when replies > 10 then 10 else coalesce(replies,0) end
                + case when likes > 5 then 5 else coalesce(likes,0) end desc')
            ->orderByRaw('coalesce(latest,created_at) desc')->orderByDesc('id')
            ->limit(30)->get(['id', 'title', 'category', 'images', 'replies']);

        // One pick from each rank band. Keep rotating across month boundaries.
        $day = intdiv($today->timestamp, 86400);
        $picks = $pool->split(3)->map(function ($band, $index) use ($day) {
            // Shift the pairings after each pass without skipping a topic within it.
            $pass = intdiv($day, $band->count());
            return $band->values()[($day + $index * $pass) % $band->count()];
        });
        $actions = DB::table('forum_actions')->where('user_id', $viewer)->whereIn('post_id', $picks->pluck('id'))
            ->whereIn('kind', ['save', 'follow'])->get()->groupBy('post_id');

        return $picks->map(fn ($post) => [
            'id' => $post->id, 'title' => $post->title, 'category' => $post->category,
            'replies' => (int) $post->replies, 'hasImage' => ! empty(json_decode($post->images ?? '[]', true)),
            'actions' => $actions->get($post->id)?->pluck('kind') ?? [],
        ])->all();
    }

    public static function link(object $topic): array
    {
        return ['title' => $topic->title, 'slug' => $topic->id.'-'.(Str::slug(Str::limit($topic->title ?? '', 90, '')) ?: 'discussion')];
    }

    public static function recommendations(Builder $topics, Builder $replies, ?int $viewer, array $following, int $thread, bool $compose): array
    {
        $result = [];
        if ($thread) {
            $tags = DB::table('forum_tags')->where('post_id', $thread)->pluck('tag');
            $shared = DB::table('forum_tags')->whereIn('tag', $tags)->groupBy('post_id')->selectRaw('post_id, count(*) as overlap');
            $result['related'] = (clone $topics)->joinSub($shared, 'shared', 'shared.post_id', '=', 'forum_posts.id')
                ->where('id', '!=', $thread)->orderByDesc('overlap')->orderByDesc('id')->limit(4)->get(['id', 'title'])->map(self::link(...));
        }
        if (! $viewer) {
            return $result;
        }
        if ($compose) {
            $result['suggestions'] = (clone $topics)->latest('id')->limit(500)->get(['id', 'title'])->map(self::link(...));
        }
        $draft = json_decode(DB::table('imported_teacher_profiles')->where('user_id', $viewer)->value('draft') ?? '{}', true);
        $instruments = $draft['instruments'] ?? [];
        $interests = array_merge($following, is_array($instruments) ? $instruments : array_map('trim', explode(',', $instruments)));
        if ($interests) {
            $result['matched'] = (clone $topics)->where('closed', false)->where('id', '!=', $thread)
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $viewer))
                ->whereNotIn('id', (clone $replies)->select('topic_id'))
                ->where(fn ($q) => $q->whereIn('category', $interests)->orWhereIn('id', DB::table('forum_tags')->whereIn('tag', $interests)->select('post_id')))
                ->orderByRaw('case when wp_id is null then 0 else 1 end')->latest('id')->limit(3)->get(['id', 'title'])->map(self::link(...));
        }
        $result['alerts'] = self::alerts($topics, $replies, $viewer);

        return $result;
    }

    public static function alerts(Builder $topics, Builder $replies, int $viewer)
    {
        $actions = DB::table('forum_actions')->where('user_id', $viewer);
        $watching = (clone $topics)->where('user_id', $viewer);
        $alerts = (clone $replies)->where('user_id', '!=', $viewer)
            ->whereNotIn('id', (clone $actions)->where('kind', 'read')->select('post_id'))
            ->where(fn ($q) => $q->whereIn('topic_id', $watching->select('id'))
                ->orWhereExists((clone $actions)->where('kind', 'follow')->whereColumn('post_id', 'forum_posts.topic_id')
                    ->whereRaw('forum_posts.id > coalesce(follow_from, 0)'))
                ->orWhereIn('parent_id', (clone $replies)->where('user_id', $viewer)->select('id')))
            ->latest('id')->limit(5)->get(['id', 'topic_id', 'author']);
        $parents = (clone $topics)->whereIn('id', $alerts->pluck('topic_id'))->get(['id', 'title'])->keyBy('id');
        return $alerts->filter(fn ($post) => isset($parents[$post->topic_id]))->values()->map(fn ($post) => self::link($parents[$post->topic_id]) + ['id' => $post->id, 'author' => $post->author, 'topic' => $post->topic_id]);
    }

    // Unlinked authors get display-only scores. Never transfer these to a login or its publishing permissions.
    public static function archiveScores(Builder $topics, Builder $replies, array $authors): array
    {
        if (! $authors) {
            return [];
        }
        $impact = array_fill_keys($authors, ['comment' => 0, 'reaction' => 0, 'first' => 0, 'useful' => 0, 'tried' => 0]);
        $owned = (clone $topics)->whereNull('user_id')->whereIn('wp_author', $authors);
        $comments = (clone $replies)->whereIn('topic_id', (clone $owned)->select('id'))
            ->select('topic_id', 'wp_author', 'user_id')->distinct()->get();
        $owners = (clone $owned)->pluck('wp_author', 'id');
        foreach ($comments as $comment) {
            $owner = $owners[$comment->topic_id] ?? null;
            if ($owner && ($comment->user_id || ($comment->wp_author && $comment->wp_author !== $owner))) {
                $impact[$owner]['comment']++;
            }
        }
        $posts = $owned->select('id', 'wp_author')->unionAll((clone $replies)->whereNull('user_id')->whereIn('wp_author', $authors)->select('id', 'wp_author'));
        $actions = DB::query()->fromSub($posts, 'posts')->join('forum_actions as actions', 'actions.post_id', '=', 'posts.id')
            ->whereIn('actions.kind', ['like', 'first', 'useful', 'tried'])->groupBy('wp_author', 'actions.kind')
            ->selectRaw('wp_author, actions.kind, count(*) as total')->get();
        foreach ($actions as $action) {
            $impact[$action->wp_author][$action->kind === 'like' ? 'reaction' : $action->kind] = (int) $action->total;
        }

        return array_map([ForumImpact::class, 'xp'], $impact);
    }

    public static function profiles(Builder $topics, Builder $replies, array $users, bool $legacy = false): array
    {
        if (! $users) {
            return [];
        }
        $column = $legacy ? 'wp_author' : 'user_id';
        $contributions = static fn (Builder $query) => (clone $query)
            ->when($legacy, fn ($q) => $q->whereNull('user_id'))
            ->select("$column as contributor", 'category')->whereIn($column, $users);
        $public = $contributions($topics)->unionAll($contributions($replies));
        $counts = DB::query()->fromSub($public, 'contributions')->groupBy('contributor', 'category')
            ->selectRaw('contributor, category, count(*) as total')->orderByDesc('total')->orderBy('category')->get();

        return $counts->groupBy('contributor')->map(fn ($rows) => ['posts' => $rows->sum('total'), 'topics' => $rows->take(3)->pluck('category')])->all();
    }
}
