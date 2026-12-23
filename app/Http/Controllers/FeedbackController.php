<?php

namespace App\Http\Controllers;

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

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item' => 'sometimes|integer|min:1',
            'page' => 'sometimes|integer|min:1|max:100000',
            'sort' => 'sometimes|in:popular,newest',
            'q' => 'nullable|string|max:100',
            'kind' => 'sometimes|in:feature,bug',
            'status' => ['sometimes', self::STATUS],
        ]);
        $user = $request->user()->id;
        $votes = DB::table('feedback_votes')->whereColumn('item_id', 'i.id')->selectRaw('count(*)');
        $items = DB::table('feedback_items as i')
            ->select('i.id', 'title', 'body', 'kind', 'status', 'version', 'planned_year', 'staff', 'created_at')
            ->selectRaw('case when user_id = ? then 1 else 0 end as mine', [$user])
            ->selectSub(clone $votes, 'votes')
            ->selectSub($votes->where('user_id', $user), 'voted')
            ->selectSub(DB::table('feedback_comments')->whereColumn('item_id', 'i.id')->selectRaw('count(*)'), 'comments');

        if (isset($data['item'])) {
            $item = $items->where('i.id', $data['item'])->first();
            abort_unless($item, 404);
            $comments = DB::table('feedback_comments')->where('item_id', $item->id)
                ->select('id', 'body', 'staff', 'created_at')
                ->selectRaw('case when user_id = ? then 1 else 0 end as mine', [$user])
                ->orderByDesc('id');
            $pinned = (clone $comments)->where('staff', true)->where('status_event', false)->first();
            $comments = $comments->when($pinned, fn ($q) => $q->where('id', '!=', $pinned->id))->simplePaginate(30);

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
        $author = ['user_id' => $request->user()->id, 'staff' => $request->user()->can('view-dashboard'), 'created_at' => now()];
        if ($data['action'] === 'create') {
            $id = DB::table('feedback_items')->insertGetId($author + [
                'kind' => $data['kind'], 'title' => $data['title'], 'body' => $data['body'], 'updated_at' => now(),
            ]);

            return $this->result(['id' => $id], 201);
        }

        $id = $data['item'];
        abort_unless(DB::table('feedback_items')->where('id', $id)->exists(), 404);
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

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item' => 'required|integer|min:1',
            'status' => ['required', self::STATUS],
            'version' => ['exclude_unless:status,released', 'required', 'string', 'max:30', 'regex:/^\d+(\.\d+){1,3}$/D'],
        ]);
        $id = $data['item'];
        DB::transaction(function () use ($id, $data, $request) {
            $row = DB::table('feedback_items')->where('id', $id);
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
