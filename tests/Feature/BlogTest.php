<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_admin_can_write_edit_and_delete_a_post(): void
    {
        $admin = $this->admin();

        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/posts', [
                'title' => 'Müəllimlər üçün ilk addımlar',
                'excerpt' => 'Qısa bələdçi.',
                'body' => '<p>Salam dünya</p>',
                'published' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('post.slug', 'muellimler-ucun-ilk-addimlar')
            ->json('post.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/posts/{$id}", [
                'title' => 'Yenilənmiş başlıq',
                'body' => '<p>Yeniləndi</p>',
                'published' => true,
            ])
            ->assertOk()
            // The slug is the public URL — a retitle must not break shared links.
            ->assertJsonPath('post.slug', 'muellimler-ucun-ilk-addimlar')
            ->assertJsonPath('post.title', 'Yenilənmiş başlıq');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin/posts/{$id}")
            ->assertOk();
        $this->assertSame(0, Post::count());
    }

    public function test_publishing_stamps_once_and_unpublishing_hides(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/posts', [
                'title' => 'Draft', 'body' => '<p>x</p>', 'published' => true,
            ])->json('post.id');

        $first = Post::find($id)->published_at;

        // Re-saving keeps the original publish date — edits must not bump a
        // post back to the top of the list.
        $this->travel(1)->hours();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/posts/{$id}", [
                'title' => 'Draft', 'body' => '<p>y</p>', 'published' => true,
            ])->assertOk();
        $this->assertTrue(Post::find($id)->published_at->equalTo($first));

        // Unpublish -> invisible publicly.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/posts/{$id}", [
                'title' => 'Draft', 'body' => '<p>y</p>', 'published' => false,
            ])->assertOk();
        $this->getJson('/api/public/posts')->assertOk()->assertJsonCount(0, 'posts');
    }

    public function test_public_endpoints_serve_published_posts_and_hide_drafts(): void
    {
        $admin = $this->admin();
        Post::create([
            'slug' => 'gizli', 'title' => 'Draft', 'body' => '<p>d</p>',
            'published_at' => null, 'user_id' => $admin->id,
        ]);
        Post::create([
            'slug' => 'acik', 'title' => 'Yayımda', 'excerpt' => 'e', 'body' => '<p>p</p>',
            'published_at' => now(), 'user_id' => $admin->id,
        ]);

        $this->getJson('/api/public/posts')
            ->assertOk()
            ->assertJsonCount(1, 'posts')
            ->assertJsonPath('posts.0.slug', 'acik');

        $this->getJson('/api/public/posts/acik')->assertOk()->assertJsonPath('post.title', 'Yayımda');
        $this->getJson('/api/public/posts/gizli')->assertNotFound();
    }

    public function test_writing_requires_admin(): void
    {
        $teacher = User::factory()->create(['is_admin' => false]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/admin/posts', ['title' => 'x', 'body' => 'y'])
            ->assertForbidden();
        // Guests get 403 as well — ensureAdmin treats "no user" and "not
        // admin" identically, matching every other /admin endpoint.
        $this->postJson('/api/admin/posts', ['title' => 'x', 'body' => 'y'])
            ->assertForbidden();
    }
}
