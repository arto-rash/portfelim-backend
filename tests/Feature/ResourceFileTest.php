<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResourceFileTest extends TestCase
{
    use RefreshDatabase;

    private function photo(User $owner): Document
    {
        Storage::fake('local');
        $img = imagecreatetruecolor(800, 600);
        ob_start();
        imagejpeg($img);
        Storage::disk('local')->put("documents/{$owner->id}/a.jpg", (string) ob_get_clean());

        return Document::create([
            'user_id' => $owner->id, 'title' => 'inbound1.jpg', 'kind' => 'file', 'path' => "documents/{$owner->id}/a.jpg",
            'original_name' => 'inbound1.jpg', 'mime_type' => 'image/jpeg', 'size' => 1000, 'extracted_text' => '',
        ]);
    }

    public function test_the_owner_opens_the_file_and_a_small_preview(): void
    {
        $owner = User::factory()->create();
        $doc = $this->photo($owner);

        $this->actingAs($owner, 'sanctum')->get("/api/resources/{$doc->id}/file")
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $thumb = $this->actingAs($owner, 'sanctum')->get("/api/resources/{$doc->id}/file?thumb=1")->assertOk();
        [$w, $h] = getimagesizefromstring($thumb->getContent());
        $this->assertSame([240, 180], [$w, $h]);
    }

    public function test_someone_else_cannot_open_it(): void
    {
        $doc = $this->photo(User::factory()->create());

        $this->actingAs(User::factory()->create(), 'sanctum')->get("/api/resources/{$doc->id}/file")->assertNotFound();
    }
}
