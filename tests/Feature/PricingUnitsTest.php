<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prices in the teacher's own unit — saat, dərs, ay — normalized to an
 * hourly equivalent for every comparison. The equivalent is the contract:
 * filters, sort and "from" figures must treat a 100 AZN/ay abonement and a
 * 25 AZN/saat rate as the same kind of number.
 */
class PricingUnitsTest extends TestCase
{
    use RefreshDatabase;

    private function teacherWithRates(array $rates, string $slug): User
    {
        $user = User::factory()->create();
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'slug' => $slug,
            'headline' => 'Test',
            'is_public' => true,
        ]);
        foreach ($rates as $rate) {
            $profile->rates()->create($rate);
        }

        return $user;
    }

    public function test_hourly_equivalent_is_derived_for_every_unit(): void
    {
        $this->teacherWithRates([
            ['mode' => 'online', 'unit' => 'hour', 'price_azn' => 25],
        ], 'saatliq');
        $this->teacherWithRates([
            ['mode' => 'online', 'unit' => 'lesson', 'price_azn' => 40, 'duration_minutes' => 90],
        ], 'derslik');
        $this->teacherWithRates([
            ['mode' => 'online', 'unit' => 'month', 'price_azn' => 100, 'duration_minutes' => 60, 'lessons_per_month' => 12],
        ], 'abonement');

        $this->assertDatabaseHas('teacher_rates', ['unit' => 'hour', 'hourly_azn' => 25.00]);
        $this->assertDatabaseHas('teacher_rates', ['unit' => 'lesson', 'hourly_azn' => 26.67]);
        $this->assertDatabaseHas('teacher_rates', ['unit' => 'month', 'hourly_azn' => 8.33]);
    }

    public function test_lesson_and_month_rates_round_trip_through_the_profile_api(): void
    {
        $user = User::factory()->create();
        TeacherProfile::create(['user_id' => $user->id, 'slug' => 'editor', 'headline' => 'x']);

        $this->actingAs($user, 'sanctum')->patchJson('/api/teacher-profile', [
            'rates' => [
                ['mode' => 'online', 'unit' => 'lesson', 'price_azn' => 40, 'duration_minutes' => 90],
                ['mode' => 'student_place', 'unit' => 'month', 'price_azn' => 100, 'duration_minutes' => 60, 'lessons_per_month' => 12],
            ],
        ])->assertOk();

        $seen = $this->actingAs($user, 'sanctum')->getJson('/api/teacher-profile')->assertOk();
        $rates = collect($seen->json('rates'))->keyBy('mode');

        $this->assertSame('lesson', $rates['online']['unit']);
        $this->assertSame(90, $rates['online']['duration_minutes']);
        $this->assertSame('26.67', $rates['online']['hourly_azn']);
        $this->assertSame('month', $rates['student_place']['unit']);
        $this->assertSame(12, $rates['student_place']['lessons_per_month']);
        $this->assertSame('8.33', $rates['student_place']['hourly_azn']);
    }

    public function test_a_lesson_rate_without_a_duration_is_refused(): void
    {
        $user = User::factory()->create();
        TeacherProfile::create(['user_id' => $user->id, 'slug' => 'invalid', 'headline' => 'x']);

        $this->actingAs($user, 'sanctum')->patchJson('/api/teacher-profile', [
            'rates' => [['mode' => 'online', 'unit' => 'lesson', 'price_azn' => 40]],
        ])->assertStatus(422)->assertJsonValidationErrors('rates.0.duration_minutes');

        $this->actingAs($user, 'sanctum')->patchJson('/api/teacher-profile', [
            'rates' => [['mode' => 'online', 'unit' => 'month', 'price_azn' => 100, 'duration_minutes' => 60]],
        ])->assertStatus(422)->assertJsonValidationErrors('rates.0.lessons_per_month');
    }

    public function test_price_filter_and_sort_compare_hourly_equivalents(): void
    {
        // 100/ay for 12×60dəq ⇒ ≈8.33/saat: cheap despite the big number.
        $this->teacherWithRates([
            ['mode' => 'online', 'unit' => 'month', 'price_azn' => 100, 'duration_minutes' => 60, 'lessons_per_month' => 12],
        ], 'abonement');
        // 25/saat: expensive despite the small number.
        $this->teacherWithRates([
            ['mode' => 'online', 'unit' => 'hour', 'price_azn' => 25],
        ], 'saatliq');

        $cheap = $this->getJson('/api/public/teachers?price_max=10')->assertOk();
        $this->assertSame(['abonement'], collect($cheap->json('data'))->pluck('slug')->all());

        $sorted = $this->getJson('/api/public/teachers?sort=price_asc')->assertOk();
        $this->assertSame(['abonement', 'saatliq'], collect($sorted->json('data'))->pluck('slug')->all());

        // The "from" figure is the equivalent too.
        $this->assertSame('8.33', collect($sorted->json('data'))->firstWhere('slug', 'abonement')['min_price_azn']);
    }

    public function test_plain_hourly_rates_are_unchanged_by_default(): void
    {
        $user = User::factory()->create();
        TeacherProfile::create(['user_id' => $user->id, 'slug' => 'legacy', 'headline' => 'x']);

        // The pre-units payload shape — no unit key at all.
        $this->actingAs($user, 'sanctum')->patchJson('/api/teacher-profile', [
            'rates' => [['mode' => 'online', 'price_azn' => 30]],
        ])->assertOk();

        $this->assertDatabaseHas('teacher_rates', ['unit' => 'hour', 'price_azn' => 30, 'hourly_azn' => 30]);
    }
}
