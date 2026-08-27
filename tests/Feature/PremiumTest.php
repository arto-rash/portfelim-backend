<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PremiumTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests exercise the premium machinery itself, which stays built
        // while the storefront is off — so the flag is on for them.
        config(['features.premium' => true]);
    }

    private function makeProfile(User $user, array $attrs = []): TeacherProfile
    {
        return TeacherProfile::create(array_merge([
            'user_id' => $user->id,
            'slug' => TeacherProfile::generateSlug($user),
            'headline' => 'Teacher',
            'is_public' => true,
        ], $attrs));
    }

    public function test_activation_sets_premium_for_one_calendar_month(): void
    {
        $teacher = User::factory()->create();

        $response = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/premium/activate')
            ->assertOk()
            ->assertJsonPath('premium.active', true)
            ->assertJsonPath('premium.price_azn', 5);

        // The service adds a calendar month (addMonthsNoOverflow), NOT 30 days
        // — asserting addDays(30) breaks in 31-day months.
        $until = new \DateTimeImmutable($response->json('premium.until'));
        $this->assertEqualsWithDelta(
            now()->addMonthsNoOverflow(1)->timestamp,
            $until->getTimestamp(),
            60,
        );

        // Profile was lazily created by the activation.
        $this->assertTrue($teacher->teacherProfile()->first()->isPremium());
    }

    public function test_reactivation_extends_from_current_expiry(): void
    {
        $teacher = User::factory()->create();
        $this->makeProfile($teacher, ['premium_until' => now()->addDays(10)]);

        $response = $this->actingAs($teacher, 'sanctum')->postJson('/api/premium/activate');

        $until = new \DateTimeImmutable($response->json('premium.until'));
        $this->assertEqualsWithDelta(
            now()->addDays(10)->addMonthsNoOverflow(1)->timestamp,
            $until->getTimestamp(),
            60,
        );
    }

    public function test_expired_premium_reactivates_from_now(): void
    {
        $teacher = User::factory()->create();
        $this->makeProfile($teacher, ['premium_until' => now()->subDays(5)]);

        $response = $this->actingAs($teacher, 'sanctum')->postJson('/api/premium/activate');

        $until = new \DateTimeImmutable($response->json('premium.until'));
        $this->assertEqualsWithDelta(
            now()->addMonthsNoOverflow(1)->timestamp,
            $until->getTimestamp(),
            60,
        );
    }

    public function test_directory_sorts_premium_first(): void
    {
        $old = User::factory()->create(['name' => 'Old Premium']);
        $newer = User::factory()->create(['name' => 'Newer Regular']);
        $expired = User::factory()->create(['name' => 'Expired Premium']);

        // Created in this order, so "Newer Regular" is most recently updated.
        $this->makeProfile($old, ['premium_until' => now()->addDays(30)]);
        $this->makeProfile($expired, ['premium_until' => now()->subDay()]);
        $this->makeProfile($newer);

        $names = collect($this->getJson('/api/public/teachers')->json('data'))->pluck('name');

        $this->assertSame('Old Premium', $names->first());
        $this->assertNotSame('Expired Premium', $names->first());
    }

    public function test_premium_flag_in_directory_and_profile_payloads(): void
    {
        $teacher = User::factory()->create();
        $profile = $this->makeProfile($teacher, ['premium_until' => now()->addDays(30)]);

        $this->getJson('/api/public/teachers')
            ->assertJsonPath('data.0.is_premium', true);

        $this->getJson("/api/public/teachers/{$profile->slug}")
            ->assertJsonPath('is_premium', true);
    }

    public function test_premium_filter(): void
    {
        $premium = User::factory()->create();
        $regular = User::factory()->create();
        $this->makeProfile($premium, ['premium_until' => now()->addDays(30)]);
        $this->makeProfile($regular);

        $this->assertSame(1, $this->getJson('/api/public/teachers?premium=1')->json('total'));
        $this->assertSame(2, $this->getJson('/api/public/teachers')->json('total'));
    }

    public function test_only_teachers_can_activate(): void
    {
        $staff = User::factory()->staff()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($staff, 'sanctum')->postJson('/api/premium/activate')->assertForbidden();
        $this->actingAs($student, 'sanctum')->postJson('/api/premium/activate')->assertForbidden();
    }

    public function test_activation_is_refused_while_the_storefront_is_off(): void
    {
        // The endpoint grants premium with no payment step, so while the
        // purchase UI is hidden the endpoint must refuse too.
        config(['features.premium' => false]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/premium/activate')
            ->assertForbidden();
    }
}
