<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Material;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrgLibraryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $teacherA;

    private User $teacherB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->teacherA = User::factory()->create();
        $this->teacherB = User::factory()->create();
        $this->org->members()->attach($this->teacherA->id, ['org_role' => Organization::ROLE_TEACHER]);
        $this->org->members()->attach($this->teacherB->id, ['org_role' => Organization::ROLE_TEACHER]);
    }

    private function makeDoc(User $owner): Document
    {
        return Document::create([
            'user_id' => $owner->id,
            'title' => 'Algebra PDF',
            'kind' => 'file',
            'path' => 'documents/x.pdf',
            'original_name' => 'algebra.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
        ]);
    }

    public function test_share_and_unshare_resource_to_org(): void
    {
        $doc = $this->makeDoc($this->teacherA);

        $this->actingAs($this->teacherA, 'sanctum')
            ->patchJson("/api/resources/{$doc->id}/share", ['organization_id' => $this->org->id])
            ->assertOk()
            ->assertJsonPath('organization_id', $this->org->id);

        // Colleague sees it in their resource picker, labelled by sharer.
        $list = $this->actingAs($this->teacherB, 'sanctum')->getJson('/api/resources')->assertOk();
        $shared = collect($list->json())->firstWhere('id', $doc->id);
        $this->assertNotNull($shared);
        $this->assertSame($this->teacherA->name, $shared['shared_by']);

        // And in the org library.
        $library = $this->actingAs($this->teacherB, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/library")
            ->assertOk();
        $this->assertCount(1, $library->json('documents'));

        // Unshare.
        $this->actingAs($this->teacherA, 'sanctum')
            ->patchJson("/api/resources/{$doc->id}/share", ['organization_id' => null])
            ->assertOk();
        $list = $this->actingAs($this->teacherB, 'sanctum')->getJson('/api/resources')->assertOk();
        $this->assertNull(collect($list->json())->firstWhere('id', $doc->id));
    }

    public function test_cannot_share_to_org_you_are_not_member_of(): void
    {
        $doc = $this->makeDoc($this->teacherA);
        $foreign = Organization::factory()->create();

        $this->actingAs($this->teacherA, 'sanctum')
            ->patchJson("/api/resources/{$doc->id}/share", ['organization_id' => $foreign->id])
            ->assertNotFound();

        // Nor share someone else's document at all.
        $this->actingAs($this->teacherB, 'sanctum')
            ->patchJson("/api/resources/{$doc->id}/share", ['organization_id' => $this->org->id])
            ->assertNotFound();
    }

    public function test_org_shared_document_usable_in_generation_pick(): void
    {
        $doc = $this->makeDoc($this->teacherA);
        $doc->update(['organization_id' => $this->org->id, 'extracted_text' => 'Algebra basics text']);

        // teacherB creates an exam picking teacherA's shared doc — the pick is
        // accepted (no 402 = enough credits, and validation passed).
        $this->teacherB->grantCredits(50, 'test');
        $response = $this->actingAs($this->teacherB, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'From shared doc',
                'language' => 'English',
                'num_mcq' => 2,
                'num_open' => 0,
                'document_ids' => [$doc->id],
            ])
            ->assertCreated();

        $setId = $response->json('variants.0.id');
        $this->assertNotNull($setId);
        $this->assertDatabaseHas('question_set_document', [
            'question_set_id' => $setId,
            'document_id' => $doc->id,
        ]);
    }

    public function test_shared_materials_visible_and_readable_by_members_only(): void
    {
        $material = $this->teacherA->materials()->create([
            'title' => 'Shared lesson plan',
            'kind' => 'lesson_plan',
            'language' => 'English',
            'status' => Material::STATUS_COMPLETED,
            'content' => '## Plan',
            'organization_id' => $this->org->id,
        ]);

        $library = $this->actingAs($this->teacherB, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/library")
            ->assertOk();
        $this->assertCount(1, $library->json('materials'));

        $this->actingAs($this->teacherB, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/library/materials/{$material->id}")
            ->assertOk()
            ->assertJsonPath('shared_by', $this->teacherA->name);

        // Non-members (including students — structurally no membership) see nothing.
        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/library")
            ->assertNotFound();

        $student = User::factory()->student()->create();
        $this->actingAs($student, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/library")
            ->assertNotFound();
    }

    public function test_material_share_requires_membership(): void
    {
        $material = $this->teacherA->materials()->create([
            'title' => 'Plan',
            'kind' => 'lesson_plan',
            'language' => 'English',
            'status' => Material::STATUS_COMPLETED,
            'content' => '## Plan',
        ]);
        $foreign = Organization::factory()->create();

        $this->actingAs($this->teacherA, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/share", ['organization_id' => $foreign->id])
            ->assertNotFound();

        $this->actingAs($this->teacherA, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/share", ['organization_id' => $this->org->id])
            ->assertOk()
            ->assertJsonPath('organization_id', $this->org->id);
    }
}
