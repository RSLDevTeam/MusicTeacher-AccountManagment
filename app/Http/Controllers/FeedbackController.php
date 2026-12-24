<?php

namespace App\Http\Controllers;

use App\Services\ForumImpact;
use App\Services\TeacherProfileMedia;
use App\Services\Turnaround;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FeedbackController extends Controller
{
    private const STATUS = 'in:open,accepted,development,released,closed';

    private function result(array $data, int $code = 200): JsonResponse
    {
        return response()->json($data, $code)->header('Cache-Control', 'private, no-store');
    }

    private function authors(array $rows): void
    {
        $ids = collect($rows)->pluck('user_id')->filter()->unique()->values()->all();
        $users = DB::table('users as u')->leftJoin('admin_profiles as a', 'a.user_id', '=', 'u.id')
            ->whereIn('u.id', $ids)->get(['u.id', 'u.name', 'u.account_type', 'a.handle', 'a.photo'])->keyBy('id');
        $directory = DB::table('imported_teacher_profiles')->whereIn('user_id', $ids)
            ->whereNotNull('linked_at')->whereNotNull('wordpress_user_id')->whereNull('search_hold')
            ->where('draft->visibility', 'show')->pluck('slug', 'user_id');
        $portraits = app()->environment('local') ? $this->approvedPortraits($ids) : collect();
        $impact = ForumImpact::forUsers($ids);
        foreach ($rows as $row) {
            $id = $row->user_id;
            unset($row->user_id);
            $user = $users->get($id);
            if (! $user || $row->staff) {
                continue;
            }
            $row->author = $user->name;
            $row->xp = ForumImpact::xp($impact[$id]);
            if ($user->account_type === 'community') {
                $row->handle = $user->handle;
                $row->hasAvatar = (bool) $user->photo;
            } else {
                $row->hasAvatar = (bool) $portraits->get($id);
                $row->directorySlug = $directory->get($id);
            }
        }
    }

    private function approvedPortraits(array $ids)
    {
        $latest = DB::table('teacher_profile_reviews as r')
            ->join('imported_teacher_profiles as p', 'p.id', '=', 'r.profile_id')
            ->whereIn('p.user_id', $ids)->whereNull('p.search_hold')->where('p.draft->visibility', 'show')
            ->where('r.status', 'approved')->groupBy('p.user_id')->selectRaw('p.user_id, max(r.id) as review_id');

        return DB::table('teacher_profile_reviews as review')->joinSub($latest, 'latest', 'review.id', '=', 'latest.review_id')
            ->get(['latest.user_id', 'review.snapshot', 'review.moderated_snapshot'])->mapWithKeys(fn ($review) => [
                $review->user_id => json_decode($review->moderated_snapshot ?? $review->snapshot, true)['photo'] ?? null,
            ]);
    }

    public function avatar(Request $request, int $id, TeacherProfileMedia $media)
    {
        $author = DB::table('feedback_comments as c')->leftJoin('admin_profiles as a', 'a.user_id', '=', 'c.user_id')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.id', $id)->where('c.staff', false)
            ->when(! $request->user()->can('view-dashboard'), fn ($q) => $q->where(fn ($q) =>
                $q->where('c.moderation', 'approved')->orWhere('c.user_id', $request->user()->id)))
            ->first(['u.id', 'u.account_type', 'a.photo']);
        abort_unless($author, 404);
        if ($author->account_type !== 'community') {
            $portrait = $this->approvedPortraits([$author->id])->get($author->id);
            abort_unless($portrait, 404);

            return $media->response($portrait);
        }
        $path = $author->photo;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'review' => 'sometimes|boolean',
            'comments' => 'sometimes|boolean',
            'item' => 'sometimes|integer|min:1',
            'page' => 'sometimes|integer|min:1|max:100000',
            'sort' => 'sometimes|in:popular,newest',
            'q' => 'nullable|string|max:100',
            'kind' => 'sometimes|in:feature,bug',
            'status' => ['sometimes', self::STATUS],
        ]);
        $user = $request->user()->id;
        $admin = $request->user()->can('view-dashboard');
        if ($request->boolean('review')) {
            abort_unless($admin, 403);
            $comments = DB::table('feedback_comments as c')->join('feedback_items as i', 'i.id', '=', 'c.item_id')
                ->where('c.moderation', 'pending')->select('c.id', 'c.item_id', 'i.title', 'c.body', 'c.created_at', 'c.revision', 'c.user_id', 'c.staff')
                ->selectRaw("'comment' as target");
            $queue = $request->boolean('comments') ? $comments : DB::table('feedback_items')->where('moderation', 'pending')
                ->select('id', 'id as item_id', 'title', 'body', 'created_at', 'revision', 'user_id', 'staff')->selectRaw("'item' as target")
                ->unionAll($comments);
            $pending = DB::query()->fromSub($queue, 'waiting')->orderBy('created_at')->orderBy('id')->orderBy('target')->limit(20)->get();

            $this->authors($pending->all());

            return $this->result(['pending' => $pending]);
        }
        $visible = fn ($q) => $q->where('moderation', 'approved')->orWhere('user_id', $user);
        $votes = DB::table('feedback_votes')->whereColumn('item_id', 'i.id')->selectRaw('count(*)');
        $items = DB::table('feedback_items as i')
            ->when(! $admin, fn ($q) => $q->where($visible))
            ->select('i.id', 'moderation', 'feedback', 'revision', 'title', 'body', 'kind', 'status', 'version', 'planned_year', 'staff', 'created_at')
            ->selectRaw('case when user_id = ? then 1 else 0 end as mine', [$user])
            ->selectSub(clone $votes, 'votes')
            ->selectSub($votes->where('user_id', $user), 'voted')
            ->selectSub(DB::table('feedback_comments')->when(! $admin, fn ($q) => $q->where($visible))->whereColumn('item_id', 'i.id')->selectRaw('count(*)'), 'comments');

        if (isset($data['item'])) {
            $item = $items->where('i.id', $data['item'])->first();
            abort_unless($item, 404);
            $comments = DB::table('feedback_comments')->where('item_id', $item->id)
                ->when(! $admin, fn ($q) => $q->where($visible))
                ->select('id', 'user_id', 'body', 'staff', 'created_at', 'moderation', 'feedback', 'revision')
                ->selectRaw('case when user_id = ? then 1 else 0 end as mine', [$user])
                ->orderByDesc('id');
            $pinned = (clone $comments)->where('staff', true)->where('status_event', false)->first();
            $comments = $comments->when($pinned, fn ($q) => $q->where('id', '!=', $pinned->id))->simplePaginate(30);

            $this->authors($comments->items());
            if ($pinned) {
                unset($pinned->user_id);
            }

            return $this->result(['item' => $item, 'pinned' => $pinned, 'comments' => $comments->items(), 'more' => $comments->hasMorePages()]);
        }

        foreach (['kind', 'status'] as $field) {
            if (isset($data[$field])) {
                $items->where($field, $data[$field]);
            }
        }
        if (isset($data['q'])) {
            $pattern = '%'.$data['q'].'%';
            $items->where(fn ($query) => $query->where('title', 'like', $pattern)->orWhere('body', 'like', $pattern));
        }
        if (($data['sort'] ?? 'popular') === 'popular') {
            $items->orderByDesc('votes');
        }
        $page = $items->orderByDesc('i.id')->simplePaginate(15);

        return $this->result(['items' => $page->items(), 'more' => $page->hasMorePages()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:create,comment,vote',
            'item' => 'required_unless:action,create|integer|min:1',
            'kind' => 'required_if:action,create|in:feature,bug',
            'title' => 'required_if:action,create|string|max:120',
            'body' => 'required_unless:action,vote|string|max:4000',
            'voted' => 'required_if:action,vote|boolean',
        ]);
        $author = ['moderation' => $request->user()->can('view-dashboard') ? 'approved' : 'pending', 'user_id' => $request->user()->id, 'staff' => $request->user()->can('view-dashboard'), 'created_at' => now()];
        if ($data['action'] === 'create') {
            $id = DB::table('feedback_items')->insertGetId($author + [
                'kind' => $data['kind'], 'title' => $data['title'], 'body' => $data['body'], 'updated_at' => now(),
            ]);

            return $this->result(['id' => $id], 201);
        }

        $id = $data['item'];
        abort_unless(DB::table('feedback_items')->where('id', $id)->where('moderation', 'approved')->exists(), 404);
        if ($data['action'] === 'comment') {
            DB::table('feedback_comments')->insert($author + ['item_id' => $id, 'body' => $data['body']]);
        } else {
            $vote = ['item_id' => $id, 'user_id' => $author['user_id']];
            if ($data['voted']) {
                DB::table('feedback_votes')->insertOrIgnore($vote);
            } else {
                DB::table('feedback_votes')->where($vote)->delete();
            }
        }

        return $this->result(['id' => (int) $id]);
    }

    public function review(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:approve,reject,resubmit,delete',
            'target' => 'required|in:item,comment',
            'id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:1',
            'feedback' => 'required_if:action,reject|string|max:1000',
            'title' => 'sometimes|required|string|max:120',
            'body' => 'required_if:action,resubmit|string|max:4000',
        ]);
        $action = $data['action'];
        $owner = in_array($action, ['resubmit', 'delete'], true);
        abort_unless($owner || $request->user()->can('view-dashboard'), 403);
        $item = $data['target'] === 'item';
        $row = DB::table($item ? 'feedback_items' : 'feedback_comments')->where('id', $data['id'])
            ->where('moderation', $owner ? 'rejected' : 'pending')->where('revision', $data['revision'])
            ->when($owner, fn ($q) => $q->where('user_id', $request->user()->id));
        if ($action === 'delete') {
            abort_unless($row->delete(), 409);
        } else {
            $changes = [
                'moderation' => match ($action) {
                    'approve' => 'approved', 'reject' => 'rejected', 'resubmit' => 'pending',
                },
                'feedback' => $action === 'reject' ? $data['feedback'] : null,
                'reviewer_id' => $owner ? null : $request->user()->id,
                'reviewed_at' => $owner ? null : now(),
                'revision' => $data['revision'] + 1,
            ];
            if ($action !== 'reject') {
                $changes += array_intersect_key($data, $item ? ['title' => true, 'body' => true] : ['body' => true]);
            }
            DB::transaction(function () use ($item, $owner, $row, $changes) {
                $start = ! $item && ! $owner ? (clone $row)->lockForUpdate()->value('created_at') : null;
                abort_unless($row->update($changes), 409);
                if ($start) {
                    Turnaround::record('comments', $start);
                }
            });
        }

        return $this->result(['ok' => true]);
    }

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item' => 'required|integer|min:1',
            'status' => ['required', self::STATUS],
            'version' => ['exclude_unless:status,released', 'required', 'string', 'max:30', 'regex:/^\d+(\.\d+){1,3}$/D'],
        ]);
        $id = $data['item'];
        DB::transaction(function () use ($id, $data, $request) {
            $row = DB::table('feedback_items')->where('id', $id)->where('moderation', 'approved');
            $item = $row->lockForUpdate()->first();
            abort_unless($item, 404);
            $version = $data['version'] ?? null;
            if ($item->status === $data['status'] && $item->version === $version) {
                return;
            }
            $row->update(['status' => $data['status'], 'version' => $version, 'updated_at' => now()]);
            $label = match ($data['status']) {
                'development' => 'In development',
                'released' => 'Released in version '.$version,
                'accepted' => 'Accepted for development',
                default => ucfirst($data['status']),
            };
            DB::table('feedback_comments')->insert([
                'item_id' => $id, 'user_id' => $request->user()->id, 'staff' => true,
                'status_event' => true, 'body' => 'Status changed to '.$label.'.', 'created_at' => now(),
            ]);
        });

        return $this->result(['id' => (int) $id]);
    }
}
