<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreditPurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.premium' => true]);
    }

    public function test_packs_are_listed_with_totals(): void
    {
        $teacher = User::factory()->create();

        $response = $this->actingAs($teacher, 'sanctum')->getJson('/api/credits/packs')->assertOk();

        $packs = $response->json('packs');
        $this->assertNotEmpty($packs);
        // Teacher pack: 100 + 10 bonus = 110.
        $teacherPack = collect($packs)->firstWhere('id', 'teacher');
        $this->assertSame(110, $teacherPack['total']);
        $this->assertSame(10, $teacherPack['price_azn']);
    }

    public function test_purchasing_a_pack_grants_credits_and_records_revenue(): void
    {
        $teacher = User::factory()->create(['credits' => 5]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/credits/purchase', ['pack' => 'teacher'])
            ->assertOk()
            ->assertJsonPath('credits', 115); // 5 + 110

        $this->assertDatabaseHas('purchases', [
            'user_id' => $teacher->id,
            'kind' => 'credits',
            'reference' => 'teacher',
            'credits' => 110,
            'amount_azn' => '10.00',
        ]);
    }

    public function test_unknown_pack_is_rejected(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/credits/purchase', ['pack' => 'nope'])
            ->assertStatus(422);

        $this->assertSame(0, Purchase::count());
    }

    public function test_premium_activation_records_revenue(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')->postJson('/api/premium/activate')->assertOk();

        $this->assertDatabaseHas('purchases', [
            'user_id' => $teacher->id,
            'kind' => 'premium',
            'amount_azn' => '5.00',
        ]);
    }
}
