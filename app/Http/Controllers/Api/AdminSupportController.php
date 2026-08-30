<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportThread;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin's side of the support chat. Same inline gate as every other
 * /admin endpoint (see AdminController::ensureAdmin).
 */
class AdminSupportController extends Controller
{
    /** Every thread, newest conversation first, with what needs attention. */
    public function index(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $threads = SupportThread::query()
            ->with('user:id,name,email')
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->where('from_admin', false)->whereNull('read_by_admin_at')])
            ->orderByDesc('last_message_at')
            ->get()
            ->map(function (SupportThread $thread) {
                // reorder() drops the relation's default ascending order —
                // latest() alone would only append a second, losing clause.
                $last = $thread->messages()->reorder('id', 'desc')->first();

                return [
                    'id' => $thread->id,
                    'name' => $thread->user?->name,
                    'email' => $thread->user?->email ?? $thread->guest_email,
                    'is_guest' => $thread->user_id === null,
                    'unread_count' => $thread->unread_count,
                    'last_body' => $last ? mb_substr($last->body, 0, 120) : null,
                    'last_from_admin' => (bool) ($last?->from_admin),
                    'last_message_at' => $thread->last_message_at?->toIso8601String(),
                ];
            });

        return response()->json(['threads' => $threads]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $thread = SupportThread::with('user:id,name,email')->findOrFail($id);

        // Opening the conversation IS reading it.
        $thread->messages()->where('from_admin', false)->whereNull('read_by_admin_at')
            ->update(['read_by_admin_at' => now()]);

        return response()->json([
            'thread' => [
                'id' => $thread->id,
                'name' => $thread->user?->name,
                'email' => $thread->user?->email ?? $thread->guest_email,
                'is_guest' => $thread->user_id === null,
            ],
            'messages' => $thread->messages->map(fn ($m) => [
                'id' => $m->id,
                'from_admin' => $m->from_admin,
                'body' => $m->body,
                'created_at' => $m->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate(['body' => ['required', 'string', 'min:1', 'max:2000']]);

        $thread = SupportThread::findOrFail($id);
        $message = $thread->messages()->create([
            'from_admin' => true,
            'body' => $data['body'],
            'created_at' => now(),
        ]);
        $thread->last_message_at = now();
        $thread->save();

        return response()->json([
            'message' => [
                'id' => $message->id,
                'from_admin' => true,
                'body' => $message->body,
                'created_at' => $message->created_at->toIso8601String(),
            ],
        ], 201);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_admin, 403, 'Admins only.');
    }
}
