<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AdminWork
{
    public static function waiting(): array
    {
        $posts = DB::table('forum_posts')->where('board_id', DB::table('forum_boards')->where('slug', 'music-teacher')->value('id'));

        $featureComments = DB::table('feedback_comments')->where('moderation', 'pending')->exists();

        return [
            'profiles' => DB::table('teacher_profile_reviews as review')
                ->join('imported_teacher_profiles as profile', 'profile.id', '=', 'review.profile_id')
                ->whereNotIn('profile.user_id', User::administratorIds())->where('review.status', 'pending')->exists(),
            'comments' => $featureComments || (clone $posts)->where('status', 'pending')->exists() || $posts->where('has_pending_edit', true)->exists(),
            'features' => DB::table('feedback_items')->where('moderation', 'pending')->exists()
                || $featureComments,
            'support' => DB::table('support_tickets')->where('status', 'open')->exists(),
        ];
    }
}
