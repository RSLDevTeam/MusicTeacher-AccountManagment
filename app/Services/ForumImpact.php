<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class ForumImpact
{
    public const DIRECT_PUBLISH_XP = 160;

    public static function forUser(int $user): array
    {
        return self::forUsers([$user])[$user];
    }

    public static function xp(array $impact): int
    {
        return $impact['reaction'] * 2 + $impact['comment'] * 5 + $impact['first'] * 5
            + $impact['useful'] * 10 + $impact['tried'] * 15;
    }

    public static function forUsers(array $users): array
    {
        if (! $users) {
            return [];
        }
        $results = array_fill_keys($users, ['reaction' => 0, 'comment' => 0, 'first' => 0, 'useful' => 0, 'tried' => 0]);
        $authors = DB::table('forum_posts as posts')->whereIn('posts.user_id', $users)->whereIn('posts.status', ['published', 'deleted']);

        $received = (clone $authors)->join('forum_actions as actions', 'actions.post_id', '=', 'posts.id')
            ->whereIn('actions.kind', ['like', 'first', 'useful', 'tried'])
            ->groupBy('posts.user_id', 'actions.kind')
            ->selectRaw('posts.user_id, actions.kind, count(*) as total')->get();
        foreach ($received as $row) {
            $results[$row->user_id][$row->kind === 'like' ? 'reaction' : $row->kind] = (int) $row->total;
        }

        // Count each participant just once per discussion, even after several replies.
        $participants = $authors->join('forum_posts as replies', 'replies.topic_id', '=', 'posts.id')
            ->whereIn('replies.status', ['published', 'deleted'])->whereColumn('replies.user_id', '!=', 'posts.user_id')
            ->select('posts.user_id as owner', 'posts.id as topic', 'replies.user_id as participant')->distinct();
        $counts = DB::query()->fromSub($participants, 'participants')->groupBy('owner')->selectRaw('owner,count(*) as total')->get();
        foreach ($counts as $row) {
            $results[$row->owner]['comment'] = (int) $row->total;
        }

        return $results;
    }
}
