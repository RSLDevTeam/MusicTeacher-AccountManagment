<?php

namespace App\Http\Controllers;

use App\Services\Turnaround;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportController extends Controller
{
    private const CATEGORY = 'in:account,profile,profile_option,billing,lessons,courses,community,technical,other';

    private function tickets(Request $request): Builder
    {
        $tickets = DB::table('support_tickets as t');
        if (! $request->routeIs('support.admin.*')) {
            $tickets->where('t.user_id', $request->user()->id);
        }

        return $tickets;
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ticket' => 'sometimes|integer|min:1',
            'page' => 'sometimes|integer|min:1|max:100000',
            'status' => 'sometimes|in:open,answered,resolved',
            'category' => ['sometimes', 'string', self::CATEGORY],
        ]);
        $tickets = $this->tickets($request)->select('t.id', 't.subject', 't.category', 't.status', 't.updated_at');
        if ($request->routeIs('support.admin.*')) {
            $tickets->join('users as u', 'u.id', '=', 't.user_id')->addSelect('u.name as requester', 'u.email');
        }

        if (isset($data['ticket'])) {
            $ticket = $tickets->where('t.id', $data['ticket'])->first();
            abort_unless($ticket, 404);
            $messages = DB::table('support_messages')->where('ticket_id', $ticket->id)
                ->orderBy('id')->get(['id', 'staff', 'body', 'created_at']);

            return response()->json(compact('ticket', 'messages'))->header('Cache-Control', 'private, no-store');
        }

        if (isset($data['status'])) {
            $tickets->where('t.status', $data['status']);
        }
        if (isset($data['category'])) {
            $tickets->where('t.category', $data['category']);
        }
        $page = $tickets->orderByDesc('t.updated_at')->orderByDesc('t.id')->simplePaginate(20);

        return response()->json(['tickets' => $page->items(), 'more' => $page->hasMorePages()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $staff = $request->routeIs('support.admin.*');
        $data = $request->validate([
            'action' => $staff ? 'required|in:reply,resolve' : 'required|in:create,reply,resolve',
            'ticket' => 'required_unless:action,create|integer|min:1',
            'category' => ['sometimes', 'string', self::CATEGORY],
            'subject' => 'required_if:action,create|string|max:140',
            'body' => 'required_unless:action,resolve|string|max:5000',
        ]);
        $create = $data['action'] === 'create';
        $id = DB::transaction(function () use ($request, $staff, $data, $create) {
            $now = now();
            if ($create) {
                $id = DB::table('support_tickets')->insertGetId([
                    'user_id' => $request->user()->id, 'subject' => $data['subject'],
                    'category' => $data['category'] ?? 'other',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $ticket = $this->tickets($request)->where('t.id', $data['ticket'])->lockForUpdate()->first();
                abort_unless($ticket, 404);
                $id = $ticket->id;
                $resolve = $data['action'] === 'resolve';
                if ($resolve && $ticket->status === 'resolved') {
                    return $id;
                }
                $first = $resolve && ! $ticket->first_resolved_at;
                if ($first) {
                    Turnaround::record('support', $ticket->created_at, $now->toDateTimeString());
                }
                DB::table('support_tickets')->where('id', $id)->update([
                    ...($first ? ['first_resolved_at' => $now] : []),
                    'status' => $resolve ? 'resolved' : ($staff ? 'answered' : 'open'),
                    'updated_at' => $now,
                ]);
                if ($resolve) {
                    return $id;
                }
            }

            DB::table('support_messages')->insert([
                'ticket_id' => $id, 'sender_id' => $request->user()->id, 'staff' => $staff,
                'body' => $data['body'], 'created_at' => $now,
            ]);

            return $id;
        });

        return response()->json(['id' => $id], $create ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }
}
