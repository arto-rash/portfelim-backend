<?php

namespace Tests\Feature;

use App\Models\SupportThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Support chat: guests (landing) and account holders (app) write; the admin
 * reads and replies. The guest token is the whole credential, so the cases
 * that matter are the two round-trips, token isolation, and the admin gate.
 */
class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private function token(): string
    {
        return Str::random(40);
    }

    public function test_guest_round_trip_with_admin_reply(): void
    {
        $token = $this->token();

        // Guest writes; a thread appears.
        $this->postJson('/api/support/thread', [
            'guest_token' => $token,
            'body' => 'Salam, qiymətlər barədə sualım var.',
            'email' => 'visitor@example.com',
        ])->assertCreated();

        $thread = SupportThread::firstOrFail();
        $this->assertSame('visitor@example.com', $thread->guest_email);
        $this->assertNull($thread->user_id);

        // Admin sees it, unread.
        $admin = User::factory()->create(['is_admin' => true]);
        $list = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/support/threads')->assertOk();
        $this->assertSame(1, $list->json('threads.0.unread_count'));
        $this->assertTrue($list->json('threads.0.is_guest'));

        // Opening it marks read and replying lands in the thread.
        $this->actingAs($admin, 'sanctum')->getJson("/api/admin/support/threads/{$thread->id}")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/support/threads/{$thread->id}/reply", ['body' => 'Salam! Hazırda hər şey pulsuzdur.'])
            ->assertCreated();

        // Guest polls and receives the reply. actingAs() sticks to the guard
        // for the rest of the test, so it is dropped first — the guest must
        // arrive unauthenticated, exactly like the real widget.
        $this->app['auth']->forgetGuards();
        $seen = $this->getJson('/api/support/thread?guest_token='.$token)->assertOk();
        $this->assertCount(2, $seen->json('messages'));
        $this->assertTrue($seen->json('messages.1.from_admin'));

        // Unread went both ways: nothing pending for the admin now, and the
        // list previews the LATEST message (the relation's ascending default
        // order must not leak into the preview query).
        $list = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/support/threads')->assertOk();
        $this->assertSame(0, $list->json('threads.0.unread_count'));
        $this->assertSame('Salam! Hazırda hər şey pulsuzdur.', $list->json('threads.0.last_body'));
    }

    public function test_logged_in_user_threads_by_account_not_token(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/support/thread', ['body' => 'Profilim görünmür.'])
            ->assertCreated();

        $thread = SupportThread::firstOrFail();
        $this->assertSame($teacher->id, $thread->user_id);
        $this->assertNull($thread->guest_token);

        $seen = $this->actingAs($teacher, 'sanctum')->getJson('/api/support/thread')->assertOk();
        $this->assertCount(1, $seen->json('messages'));
    }

    public function test_one_token_cannot_read_anothers_thread(): void
    {
        $mine = $this->token();
        $this->postJson('/api/support/thread', ['guest_token' => $mine, 'body' => 'gizli sual'])
            ->assertCreated();

        // A different token sees an empty thread, never someone else's.
        $other = $this->getJson('/api/support/thread?guest_token='.$this->token())->assertOk();
        $this->assertSame([], $other->json('messages'));

        // A malformed token is refused outright.
        $this->getJson('/api/support/thread?guest_token=short')->assertStatus(422);
        $this->postJson('/api/support/thread', ['guest_token' => 'short', 'body' => 'x'])->assertStatus(422);
    }

    public function test_admin_endpoints_refuse_non_admins(): void
    {
        $teacher = User::factory()->create(['is_admin' => false]);

        $this->actingAs($teacher, 'sanctum')->getJson('/api/admin/support/threads')->assertForbidden();
        $this->getJson('/api/admin/support/threads')->assertForbidden();
    }

    public function test_writes_are_throttled(): void
    {
        $token = $this->token();

        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/support/thread', ['guest_token' => $token, 'body' => "m{$i}"])
                ->assertCreated();
        }

        $this->postJson('/api/support/thread', ['guest_token' => $token, 'body' => 'one too many'])
            ->assertStatus(429);
    }

    /**
     * The reason the limiter is keyed by conversation: visitors share IPs.
     * Carrier-grade NAT and school connections put many people behind one
     * address, and an IP-keyed bucket let one chatty visitor break the widget
     * for everyone around them.
     */
    public function test_one_visitor_hitting_the_limit_does_not_block_another_on_the_same_ip(): void
    {
        $loud = $this->token();
        $quiet = $this->token();

        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/support/thread', ['guest_token' => $loud, 'body' => "m{$i}"])
                ->assertCreated();
        }
        $this->postJson('/api/support/thread', ['guest_token' => $loud, 'body' => 'blocked'])
            ->assertStatus(429);

        // Same test client, same IP, different conversation: unaffected.
        $this->postJson('/api/support/thread', ['guest_token' => $quiet, 'body' => 'salam'])
            ->assertCreated();
    }

    public function test_polling_the_thread_survives_a_widget_left_open(): void
    {
        $token = $this->token();
        $this->postJson('/api/support/thread', ['guest_token' => $token, 'body' => 'salam'])->assertCreated();

        // 5s polling for four minutes is ~48 reads; the old 60/min ceiling was
        // shared across every guest on the IP, which is what broke.
        for ($i = 0; $i < 48; $i++) {
            $this->getJson('/api/support/thread?guest_token='.$token)->assertOk();
        }
    }
}
