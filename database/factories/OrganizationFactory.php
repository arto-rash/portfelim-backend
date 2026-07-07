<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->company();

        return [
            'owner_id' => User::factory()->staff(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 99999),
            'invite_code' => strtoupper(Str::random(10)),
            'plan' => Organization::PLAN_TRIAL,
            'plan_until' => now()->addDays(30),
        ];
    }

    /** Attach the owner as an admin member after creation (the usual shape). */
    public function configure(): static
    {
        return $this->afterCreating(function (Organization $org) {
            $org->members()->syncWithoutDetaching([
                $org->owner_id => ['org_role' => Organization::ROLE_ADMIN],
            ]);
        });
    }

    public function expired(): static
    {
        return $this->state(fn () => ['plan_until' => now()->subDay()]);
    }
}
