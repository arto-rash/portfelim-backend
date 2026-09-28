<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportThread;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The visitor's side of the support chat.
 *
 * Public routes on purpose: the landing site has no accounts, and a support
 * widget that demands sign-in before "hello" is not support. Identity is the
 * bearer token when one is presented, else a client-generated guest token —
 * long and random, held in the visitor's localStorage, doubling as the only
 * credential for reading the thread back. Both endpoints are throttled at the
 * route.
 */
class SupportController extends Controller
{
    /** The caller's thread with every message, creating nothing. */
    public function show(Request $request): JsonResponse
    {
        $thread = $this->resolveThread($request, create: false);

        if (! $thread) {
            return response()->json(['messages' => []]);
        }

        // Reading the thread IS reading the replies.
        $thread->messages()->where('from_admin', true)->whereNull('read_by_user_at')
            ->update(['read_by_user_at' => now()]);

        return response()->json([
            'messages' => $thread->messages->map(fn ($m) => [
                'id' => $m->id,
                'from_admin' => $m->from_admin,
                'body' => $m->body,
                'created_at' => $m->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2000'],
            'email' => ['nullable', 'email:rfc,filter', 'max:255'],
        ]);

        $thread = $this->resolveThread($request, create: true);

        // A guest offering an address gets it remembered; never overwritten
        // with null by a later message that omits it.
        if (! $thread->user_id && filled($data['email'] ?? null)) {
            $thread->guest_email = $data['email'];
        }

        $message = $thread->messages()->create([
            'from_admin' => false,
            'body' => $data['body'],
            'created_at' => now(),
        ]);

        $thread->last_message_at = now();
        $thread->save();

        return response()->json([
            'message' => [
                'id' => $message->id,
                'from_admin' => false,
                'body' => $message->body,
                'created_at' => $message->created_at->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * The caller's thread — by account when authenticated, by guest token
     * otherwise. The token is treated as a credential: no token, no thread,
     * and a wrong token is just an empty (or new) thread of its own, so one
     * visitor can never page through another's conversation.
     */
    private function resolveThread(Request $request, bool $create): ?SupportThread
    {
        $user = $request->user('sanctum');

        if ($user) {
            return $create
                ? SupportThread::firstOrCreate(['user_id' => $user->id])
                : SupportThread::where('user_id', $user->id)->first();
        }

        $token = (string) $request->input('guest_token', $request->query('guest_token', ''));

        if (strlen($token) < 32 || strlen($token) > 64 || ! preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            throw ValidationException::withMessages(['guest_token' => ['A valid guest token is required.']]);
        }

        return $create
            ? SupportThread::firstOrCreate(['guest_token' => $token])
            : SupportThread::where('guest_token', $token)->first();
    }
}
