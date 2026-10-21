<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GoogleIdToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * "Məni xatırla": a teacher signed in on a shared computer without it is
 * signed out after a school day; with it (the default) the sign-in lasts.
 */
class RememberMeTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(): User
    {
        return User::factory()->create(['email' => 'aysel@example.com', 'password' => 'secret-pass', 'role' => 'teacher']);
    }

    private function expiresAt(string $plain): ?\DateTimeInterface
    {
        return PersonalAccessToken::findToken($plain)?->expires_at;
    }

    public function test_remembered_sign_ins_last_and_others_end_after_a_school_day(): void
    {
        $this->teacher();

        $kept = $this->postJson('/api/login', ['email' => 'aysel@example.com', 'password' => 'secret-pass'])->assertOk()->json('token');
        $this->assertNull($this->expiresAt($kept), 'remembered by default');

        $short = $this->postJson('/api/login', ['email' => 'aysel@example.com', 'password' => 'secret-pass', 'remember' => false])->assertOk()->json('token');
        $this->assertEqualsWithDelta(now()->addHours(12)->getTimestamp(), $this->expiresAt($short)->getTimestamp(), 5);

        $this->withToken($short)->getJson('/api/me')->assertOk();
        $this->travel(13)->hours();
        $this->app['auth']->forgetGuards();
        $this->withToken($short)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($kept)->getJson('/api/me')->assertOk();
    }

    public function test_google_sign_in_honours_the_same_choice(): void
    {
        $this->app->instance(GoogleIdToken::class, new class extends GoogleIdToken
        {
            public function __construct() {}

            public function verify(string $credential): ?array
            {
                return ['sub' => 'g-1', 'email' => 'aysel@example.com', 'name' => 'Aysel'];
            }
        });
        $this->teacher();

        $short = $this->postJson('/api/auth/google', ['credential' => 'x', 'remember' => false])->assertOk()->json('token');
        $this->assertNotNull($this->expiresAt($short));
        $kept = $this->postJson('/api/auth/google', ['credential' => 'x'])->assertOk()->json('token');
        $this->assertNull($this->expiresAt($kept));
    }
}
