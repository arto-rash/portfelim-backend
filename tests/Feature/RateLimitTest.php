<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What can be guessed or flooded without an account is limited; a class at once is not. */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_guessing_on_one_account_stops_after_five_tries(): void
    {
        User::factory()->create(['email' => 'aynur@example.com', 'password' => 'right-secret']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'aynur@example.com', 'password' => 'wrong'.$i])->assertUnprocessable();
        }
        $this->withHeader('Accept-Language', 'ru')
            ->postJson('/api/login', ['email' => 'aynur@example.com', 'password' => 'right-secret'])
            ->assertStatus(429)
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Слишком много попыток.'));

        // Another account from the same address is still open.
        User::factory()->create(['email' => 'leyla@example.com', 'password' => 'leyla-secret']);
        $this->postJson('/api/login', ['email' => 'leyla@example.com', 'password' => 'leyla-secret'])->assertOk();
    }

    public function test_a_whole_class_can_open_a_quiz_from_one_school_address(): void
    {
        // 40 students behind the school's one IP: none of them is turned away.
        for ($i = 0; $i < 40; $i++) {
            $this->getJson('/api/public/quiz/999999')->assertNotFound();
        }
    }

    public function test_registration_from_one_address_is_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/register', [])->assertUnprocessable();
        }
        $this->postJson('/api/register', [])->assertStatus(429);
    }
}
