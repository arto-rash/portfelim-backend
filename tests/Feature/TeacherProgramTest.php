<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Preparation programs — the goal a student is working toward (MİQ, buraxılış,
 * IELTS…). One curated facet that composes with the subject filter; optional
 * on a profile, so the cases that matter are the exact-match filter, the
 * teacher who said nothing, and publish never depending on it.
 */
class TeacherProgramTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<string> $programs */
    private function makeProfile(string $headline, array $programs = []): TeacherProfile
    {
        $user = User::factory()->create();

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'slug' => TeacherProfile::generateSlug($user),
            'headline' => $headline,
            'is_public' => true,
        ]);

        foreach ($programs as $program) {
            $profile->programRows()->create(['program' => $program]);
        }

        return $profile->refresh();
    }

    public function test_taxonomy_exposes_programs_with_their_groups(): void
    {
        $response = $this->getJson('/api/public/taxonomy')->assertOk();

        $programs = $response->json('programs');
        $bySlug = array_column($programs, null, 'slug');

        $this->assertSame('muellimlik', $bySlug['miq']['group']);
        $this->assertSame('beynelxalq', $bySlug['ielts']['group']);
        // Labels are localised, not slugs echoed back.
        $this->assertNotSame('miq', $bySlug['miq']['label']);

        // Groups arrive ordered, for section headers.
        $this->assertSame(
            ['mekteb', 'qebul', 'muellimlik', 'karyera', 'beynelxalq', 'olimpiada'],
            array_column($response->json('program_groups'), 'slug'),
        );
    }

    public function test_teacher_saves_programs_and_gets_them_back(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['programs' => ['miq', 'ielts']])
            ->assertOk();

        $saved = $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/teacher-profile')
            ->assertOk()
            ->json('programs');
        // A set, not a sequence — storage order is not part of the contract.
        $this->assertEqualsCanonicalizing(['miq', 'ielts'], $saved);

        // Re-sync replaces rather than accumulates.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['programs' => ['sat']])
            ->assertOk();
        $this->assertSame(['sat'], $teacher->fresh()->teacherProfile->programSlugs());
    }

    public function test_an_unknown_program_is_refused(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['programs' => ['blokceyn-akademiyasi']])
            ->assertStatus(422);
    }

    public function test_directory_filters_by_program_and_composes_with_subject(): void
    {
        $miqMaths = $this->makeProfile('MİQ maths');
        $miqMaths->subjectRows()->create(['subject' => 'riyaziyyat']);
        $miqMaths->programRows()->create(['program' => 'miq']);

        $miqLang = $this->makeProfile('MİQ language');
        $miqLang->subjectRows()->create(['subject' => 'azerbaycan-dili']);
        $miqLang->programRows()->create(['program' => 'miq']);

        $this->makeProfile('Plain tutor, no programs');

        $this->getJson('/api/public/teachers?program=miq')
            ->assertOk()
            ->assertJsonPath('total', 2);

        // The composition the whole design leans on: program + subject.
        $response = $this->getJson('/api/public/teachers?program=miq&subject=riyaziyyat')->assertOk();
        $this->assertSame(1, $response->json('total'));
        $this->assertSame('MİQ maths', $response->json('data.0.headline'));
        $this->assertSame(['miq'], $response->json('data.0.programs'));

        // Garbage program: rejected, not silently ignored.
        $this->getJson('/api/public/teachers?program=nope')->assertStatus(422);
    }

    public function test_a_teacher_with_no_programs_is_untouched_and_publishable(): void
    {
        $profile = $this->makeProfile('Ordinary tutor');

        // Present in the unfiltered directory…
        $this->getJson('/api/public/teachers')
            ->assertOk()
            ->assertJsonPath('data.0.programs', []);

        // …absent from any program-filtered view: silence is not a yes.
        $this->getJson('/api/public/teachers?program=miq')
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->assertTrue($profile->is_public);
    }
}
