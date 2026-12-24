<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ForumMentions
{
    private static function visible(): Builder
    {
        return DB::table('imported_teacher_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereNotIn('p.user_id', User::administratorIds())->whereNotNull('p.linked_at')->whereNotNull('p.wordpress_user_id')->where('p.draft->visibility', 'show');
    }

    public static function eligible(User $viewer, ?int $topic): Builder
    {
        $query = self::visible()->where('p.user_id', '!=', $viewer->id);
        if ($viewer->can('view-dashboard')) {
            return $query;
        }
        if (! $topic) {
            return $query->whereRaw('1=0');
        }

        return $query->whereIn('p.user_id', DB::table('forum_posts')->select('user_id')
            ->where('status', 'published')->where(fn ($q) => $q->where('id', $topic)->orWhere('topic_id', $topic)));
    }

    // Bind each spelling once. Editing surrounding prose must never retarget an old mention.
    public static function bind(string $body, User $viewer, ?int $topic, ?object $editing): ?string
    {
        preg_match_all('~(?<![\pL\pN_@./+-])@([a-z0-9_](?:[a-z0-9_.-]*[a-z0-9_])?)(?![\pL\pN_])~iu', $body, $matches);
        $handles = array_unique(array_map('strtolower', $matches[1]));
        if (! $handles) {
            return null;
        }
        if (count($handles) > 2) {
            throw ValidationException::withMessages(['body' => 'Mention up to two teachers per post or reply.']);
        }

        $revision = json_decode($editing->pending_edit ?? '{}', true);
        $old = json_decode($revision['mentions'] ?? '{}', true) + json_decode($editing->mentions ?? '{}', true);
        $bindings = array_intersect_key($old, array_flip($handles));
        $new = array_diff($handles, array_keys($bindings));
        if ($new) {
            $bindings += self::eligible($viewer, $topic)->whereIn('p.slug', $new)->pluck('p.guid', 'p.slug')->all();
        }
        if (count($bindings) !== count($handles)) {
            throw ValidationException::withMessages(['body' => $viewer->can('view-dashboard')
                ? 'Choose a visible teacher from the suggestions.'
                : 'You can only mention other visible teachers who have posted in this discussion.']);
        }

        return json_encode($bindings, JSON_THROW_ON_ERROR);
    }

    public static function directory(Collection $rows): Collection
    {
        $ids = $rows->flatMap(function ($row) {
            $revision = json_decode($row->pending_edit ?? '{}', true);

            return [...array_values(json_decode($row->mentions ?? '{}', true)),
                ...array_values(json_decode($revision['mentions'] ?? '{}', true))];
        })->unique();

        return $ids->isEmpty() ? collect() : self::visible()->whereIn('p.guid', $ids)
            ->get(['p.guid', 'p.slug', 'u.name'])->keyBy('guid');
    }

    public static function present(?string $bindings, Collection $directory): array
    {
        $result = [];
        foreach (json_decode($bindings ?? '{}', true) as $original => $guid) {
            if ($person = $directory->get($guid)) {
                $result[] = ['original' => (string) $original, 'handle' => $person->slug, 'name' => $person->name];
            }
        }

        return $result;
    }
}
