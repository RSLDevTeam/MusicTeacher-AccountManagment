<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModerationHistoryController
{
    public function index(Request $request, string $queue): JsonResponse
    {
        $params = $request->validate([
            'page' => 'sometimes|integer|min:1|max:99999',
            'q' => 'nullable|string|max:254',
        ]);
        $term = trim($params['q'] ?? '');
        $profiles = $queue === 'profiles';
        $query = $profiles
            ? DB::table('teacher_profile_reviews as r')
                ->join('imported_teacher_profiles as p', 'p.id', '=', 'r.profile_id')
                ->whereIn('r.status', ['approved', 'changes_requested'])
                ->select('r.id', 'p.slug', 'r.snapshot', 'r.moderated_snapshot', 'r.created_at as submitted')
            : DB::table('forum_reviews as r')
                ->join('forum_posts as p', 'p.id', '=', 'r.post_id')
                ->leftJoin('forum_posts as topic', 'topic.id', '=', 'p.topic_id')
                ->select('p.author', 'p.topic_id', 'topic.title as discussion', 'r.post_id as id', 'r.revision',
                    'r.edited', 'p.title', 'p.body', 'p.status as currentStatus', 'r.submitted_at as submitted');

        if ($profiles && $term !== '') {
            // Match the teacher once, including reviews submitted under an earlier name.
            $handle = str_starts_with($term, '@');
            $needle = $handle ? substr($term, 1) : $term;
            $pattern = '%'.strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($match) use ($handle, $pattern) {
                if ($handle) {
                    $match->whereRaw("p.slug LIKE ? ESCAPE '!'", [$pattern]);

                    return;
                }
                $match->whereRaw("p.slug LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("p.email LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereIn('p.user_id', DB::table('users')->select('id')
                        ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern]));
            });
        }

        $page = $query->leftJoin('users as u', 'u.id', '=', 'r.reviewer_id')
            ->addSelect('r.status', 'r.feedback', 'r.reviewed_at as reviewed', 'u.name as reviewer')
            ->whereNotNull('r.reviewed_at')->orderByDesc('r.reviewed_at')->orderByDesc($profiles ? 'r.id' : 'r.post_id')
            ->simplePaginate(15);

        $reviews = $page->getCollection()->map(function ($row) use ($profiles) {
            if ($profiles) {
                $original = json_decode($row->snapshot, true);
                $final = json_decode($row->moderated_snapshot ?? $row->snapshot, true);
                if (isset($original['exam_board_suggestion'])) {
                    $final['exam_board_suggestion'] = $original['exam_board_suggestion'];
                }
                $row->hasPhoto = isset($final['photo']);
                $row->snapshot = collect($final)->except(['photo', 'gallery_paths', 'legacy_details', 'pilot_acknowledgement']);
                $row->original = collect($original)->only(['bio', 'cancellation_policy', 'performance_opportunities', 'musical_inspiration', 'photos'])
                    ->filter(fn ($value, $key) => $value != ($final[$key] ?? null));
                unset($row->moderated_snapshot);
            }

            return $row;
        });

        return response()->json(['reviews' => $reviews, 'more' => $page->hasMorePages()])
            ->header('Cache-Control', 'private, no-store');
    }
}
