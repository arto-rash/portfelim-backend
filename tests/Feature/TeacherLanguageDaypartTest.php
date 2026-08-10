<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teaching language (medium of instruction) and availability by part of day.
 *
 * Both are pivots filtered on by the public directory, so the cases that matter
 * are the exact-match filter and the "said nothing" teacher — silence must not
 * be read as a yes.
 */
class TeacherLanguageDaypartTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $languages
     * @param  list<string>  $dayparts
     */
    private function makeProfile(
        string $headline,
        array $languages = [],
        array $dayparts = [],
    ): TeacherProfile {
        $user = User::factory()->create();

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'slug' => TeacherProfile::generateSlug($user),
            'headline' => $headline,
            'is_public' => true,
        ]);

        foreach ($languages as $language) {
            $profile->languageRows()->create(['language' => $language]);
        }
        foreach ($dayparts as $daypart) {
            $profile->daypartRows()->create(['daypart' => $daypart]);
        }

        return $profile->refresh();
    }

    public function test_taxonomy_exposes_languages_and_dayparts(): void
    {
        $response = $this->getJson('/api/public/taxonomy')->assertOk();

        $this->assertSame(
            ['azerbaycan', 'rus', 'ingilis', 'turk'],
            array_column($response->json('languages'), 'slug'),
        );
        $this->assertSame(
            ['seher', 'gunorta', 'axsam'],
            array_column($response->json('dayparts'), 'slug'),
        );
        // Labels are localised, not raw slugs echoed back.
        $this->assertNotSame('seher', $response->json('dayparts.0.label'));
    }

    public function test_directory_filters_by_language(): void
    {
        $this->makeProfile('Teaches in Russian', languages: ['rus']);
        $this->makeProfile('Teaches in English', languages: ['ingilis']);

        $response = $this->getJson('/api/public/teachers?language=rus')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Teaches in Russian', $response->json('data.0.headline'));
    }

    public function test_directory_filters_by_daypart(): void
    {
        $this->makeProfile('Evenings', dayparts: ['axsam']);
        $this->makeProfile('Mornings', dayparts: ['seher']);
        $this->makeProfile('Mornings and evenings', dayparts: ['seher', 'axsam']);

        $response = $this->getJson('/api/public/teachers?daypart=axsam')->assertOk();

        $this->assertSame(2, $response->json('total'));
        $this->assertEqualsCanonicalizing(
            ['Evenings', 'Mornings and evenings'],
            array_column($response->json('data'), 'headline'),
        );
    }

    public function test_teacher_who_stated_nothing_is_excluded_from_a_daypart_filter(): void
    {
        $this->makeProfile('Said nothing');

        $this->getJson('/api/public/teachers?daypart=seher')
            ->assertOk()
            ->assertJsonPath('total', 0);

        // ...but is still listed when no daypart is asked for.
        $this->getJson('/api/public/teachers')
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_unknown_slugs_are_rejected_rather_than_silently_ignored(): void
    {
        $this->getJson('/api/public/teachers?language=klingon')->assertStatus(422);
        $this->getJson('/api/public/teachers?daypart=gece')->assertStatus(422);
    }

    public function test_teacher_can_save_languages_and_dayparts(): void
    {
        $user = User::factory()->create(['role' => 'teacher']);

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                'headline' => 'Maths, in Russian or Azerbaijani',
                'languages' => ['rus', 'azerbaycan'],
                'dayparts' => ['axsam'],
            ])
            ->assertOk()
            ->assertJsonPath('dayparts', ['axsam']);

        $profile = TeacherProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertEqualsCanonicalizing(['rus', 'azerbaycan'], $profile->languageSlugs());
        $this->assertSame(['axsam'], $profile->daypartSlugs());
    }

    public function test_saving_replaces_the_previous_selection(): void
    {
        $user = User::factory()->create(['role' => 'teacher']);
        $send = fn (array $payload) => $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', $payload)->assertOk();

        $send(['languages' => ['rus', 'turk'], 'dayparts' => ['seher', 'gunorta']]);
        $send(['languages' => ['ingilis'], 'dayparts' => []]);

        $profile = TeacherProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(['ingilis'], $profile->languageSlugs());
        $this->assertSame([], $profile->daypartSlugs());
    }

    public function test_invalid_slugs_are_rejected_on_save(): void
    {
        $user = User::factory()->create(['role' => 'teacher']);

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', ['languages' => ['klingon']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('languages.0');
    }
}
