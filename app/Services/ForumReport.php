<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ForumReport
{
    public static function build(string $period): array
    {
        $until = now('UTC');
        $since = is_numeric($period) ? $until->copy()->startOfDay()->subDays((int) $period - 1) : null;
        $public = DB::table('forum_posts')->where('board_id', DB::table('forum_boards')->where('slug', 'music-teacher')->value('id'))
            ->where('private', false)->where('created_at', '<=', $until)
            ->whereIn('status', app()->environment('local') ? ['preview', 'published'] : ['published']);
        $roots = (clone $public)->whereNull('topic_id');
        $posts = $public->where(fn ($q) => $q->whereNull('topic_id')->orWhereIn('topic_id', $roots->select('id')))
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->when($since, fn ($q) => $q->whereNull('wp_id'))
            ->orderBy('created_at')->orderBy('id')->select(['id', 'topic_id', 'wp_author', 'user_id', 'created_at', 'category', 'closed'])->cursor();

        $topics = $contributors = $days = $waits = $categories = [];
        $replies = 0;
        foreach ($posts as $post) {
            $day = substr($post->created_at, 0, 10);
            $author = $post->user_id ?: ($post->wp_author ? 'wp-'.$post->wp_author : null);
            if ($author) {
                $contributors[$author] ??= $day;
                if ($contributors[$author] !== $day) {
                    $contributors[$author] = true;
                }
            }
            $days[$day] ??= ['questions' => 0, 'replies' => 0];
            if (! $post->topic_id) {
                $topics[$post->id] = ['author' => $author, 'date' => $post->created_at, 'category' => $post->category, 'closed' => $post->closed];
                $categories[$post->category] ??= ['questions' => 0, 'answered' => 0];
                $categories[$post->category]['questions']++;
                $days[$day]['questions']++;

                continue;
            }
            $days[$day]['replies']++;
            $topic = $topics[$post->topic_id] ?? null;
            if (! $topic) {
                continue;
            }
            $replies++;
            if (! isset($waits[$post->topic_id]) && $author && $author !== $topic['author']) {
                $waits[$post->topic_id] = strtotime($post->created_at.' UTC') - strtotime($topic['date'].' UTC');
                $categories[$topic['category']]['answered']++;
            }
        }
        $questions = count($topics);
        $waiting = collect(array_diff_key($topics, $waits))->reject(fn ($topic) => $topic['closed'])->count();
        uasort($categories, fn ($a, $b) => $b['questions'] <=> $a['questions']);

        $from = $since?->toDateString() ?? array_key_first($days);
        return [
            'questions' => $questions, 'answered' => count($waits), 'waiting' => $waiting,
            'medianSeconds' => collect($waits)->median(), 'replyCount' => $replies,
            'contributors' => count($contributors), 'returning' => count(array_filter($contributors, fn ($first) => $first === true)),
            'categories' => $categories, 'days' => $since ? $days : [],
            'totalReplies' => array_sum(array_column($days, 'replies')),
            'from' => $from, 'through' => $until->toDateString(),
        ];
    }
}
