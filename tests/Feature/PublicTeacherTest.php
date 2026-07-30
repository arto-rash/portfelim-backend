<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicTeacherTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string,mixed>  $attrs
     * @param  list<string>  $subjects
     * @param  list<string>  $grades
     * @param  array<string,float|int>  $rates  mode => hourly price
     */
    private function makeProfile(
        array $attrs = [],
        ?User $user = null,
        array $subjects = [],
        array $grades = [],
        array $rates = [],
    ): TeacherProfile {
        $user ??= User::factory()->create();

        $profile = TeacherProfile::create(array_merge([
            'user_id' => $user->id,
            'slug' => TeacherProfile::generateSlug($user),
            'headline' => 'Math teacher',
            'is_public' => true,
        ], $attrs));

        foreach ($subjects as $subject) {
            $profile->subjectRows()->create(['subject' => $subject]);
        }
        foreach ($grades as $grade) {
            $profile->gradeRows()->create(['grade' => $grade]);
        }
        foreach ($rates as $mode => $price) {
            $profile->rates()->create(['mode' => $mode, 'price_azn' => $price]);
        }

        return $profile->refresh();
    }

    public function test_directory_lists_only_public_profiles(): void
    {
        $this->makeProfile(['headline' => 'Visible teacher']);
        $this->makeProfile(['is_public' => false, 'headline' => 'Hidden teacher']);

        $response = $this->getJson('/api/public/teachers')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Visible teacher', $response->json('data.0.headline'));
    }

    public function test_directory_search_matches_name_headline_and_bio(): void
    {
        // Subjects are a fixed taxonomy now, so free-text search covers the
        // written fields and `?subject=` handles the taxonomy exactly.
        $user = User::factory()->create(['name' => 'Rashid Aliyev']);
        $this->makeProfile(['bio' => 'Specialises in organic chemistry.'], $user);
        $this->makeProfile(['headline' => 'Biology teacher']);

        $this->assertSame(1, $this->getJson('/api/public/teachers?q=rashid')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/teachers?q=organic')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/teachers?q=biology')->json('total'));
        $this->assertSame(0, $this->getJson('/api/public/teachers?q=nomatch')->json('total'));
    }

    public function test_taxonomy_filters_narrow_and_compose(): void
    {
        $this->makeProfile(['city' => 'baki', 'district' => 'nesimi'], null,
            ['riyaziyyat'], ['9'], ['online' => 20]);
        $this->makeProfile(['city' => 'gence'], null,
            ['riyaziyyat'], ['1'], ['student_place' => 50]);
        $this->makeProfile(['city' => 'baki', 'district' => 'yasamal'], null,
            ['ingilis-dili'], ['9'], ['online' => 40]);

        $total = fn (string $qs) => $this->getJson("/api/public/teachers?{$qs}")->assertOk()->json('total');

        $this->assertSame(2, $total('subject=riyaziyyat'));
        $this->assertSame(2, $total('grade=9'));
        $this->assertSame(2, $total('city=baki'));
        $this->assertSame(1, $total('city=baki&district=nesimi'));
        $this->assertSame(1, $total('mode=student_place'));
        $this->assertSame(2, $total('price_max=40'));
        $this->assertSame(1, $total('price_min=50'));

        // Composed: only the Baku maths teacher satisfies all three.
        $this->assertSame(1, $total('subject=riyaziyyat&grade=9&city=baki'));

        // A district without its city is ignored rather than silently
        // returning nothing.
        $this->assertSame(3, $total('district=nesimi'));

        // Off-taxonomy values are rejected, not treated as "no filter".
        $this->getJson('/api/public/teachers?subject=quidditch')->assertStatus(422);
    }

    public function test_directory_sorts_by_price(): void
    {
        $cheap = $this->makeProfile(['headline' => 'Cheap'], null, [], [], ['online' => 10]);
        $mid = $this->makeProfile(['headline' => 'Mid'], null, [], [], ['online' => 30]);
        $dear = $this->makeProfile(['headline' => 'Dear'], null, [], [], ['online' => 90]);

        $this->assertSame(
            ['Cheap', 'Mid', 'Dear'],
            $this->getJson('/api/public/teachers?sort=price_asc')->json('data.*.headline'),
        );
        $this->assertSame(
            ['Dear', 'Mid', 'Cheap'],
            $this->getJson('/api/public/teachers?sort=price_desc')->json('data.*.headline'),
        );

        unset($cheap, $mid, $dear);
    }

    public function test_card_and_profile_expose_taxonomy_and_price(): void
    {
        $profile = $this->makeProfile(
            ['city' => 'baki', 'district' => 'xetai'],
            null,
            ['kimya', 'biologiya'],
            ['10', '11'],
            ['online' => 20, 'teacher_place' => 35],
        );

        $card = $this->getJson('/api/public/teachers')->assertOk()->json('data.0');
        $this->assertSame('baki', $card['city']);
        $this->assertSame('xetai', $card['district']);
        $this->assertEqualsCanonicalizing(['kimya', 'biologiya'], $card['subjects']);
        $this->assertEqualsCanonicalizing(['10', '11'], $card['grades']);
        $this->assertEqualsCanonicalizing(['online', 'teacher_place'], $card['modes']);
        // Cheapest rate drives the "from X AZN/hr" line.
        $this->assertSame('20.00', $card['min_price_azn']);

        $show = $this->getJson("/api/public/teachers/{$profile->slug}")->assertOk();
        $show->assertJsonPath('city', 'baki')
            ->assertJsonPath('min_price_azn', '20.00')
            ->assertJsonCount(2, 'rates');
    }

    /**
     * Consumers treat a profile as a superset of a directory card, and the
     * shared TypeScript type says so. When `modes` was missing from the profile
     * payload the type still claimed it existed, so nothing failed to compile —
     * the landing page just threw during server rendering and silently fell
     * back to client-only output, quietly costing the page its SEO.
     */
    public function test_profile_payload_is_a_superset_of_the_card(): void
    {
        $profile = $this->makeProfile(
            ['city' => 'baki'],
            null,
            ['riyaziyyat'],
            ['9'],
            ['online' => 20, 'student_place' => 40],
        );

        $card = $this->getJson('/api/public/teachers')->assertOk()->json('data.0');
        $show = $this->getJson("/api/public/teachers/{$profile->slug}")->assertOk()->json();

        foreach (array_keys($card) as $key) {
            $this->assertArrayHasKey($key, $show, "Profile payload is missing the card's `{$key}`.");
        }

        $this->assertEqualsCanonicalizing(['online', 'student_place'], $show['modes']);
    }

    public function test_contact_details_never_appear_in_public_payloads(): void
    {
        $profile = $this->makeProfile([
            'phone' => '+994 50 111 22 33',
            'telegram' => '@someteacher',
        ]);

        // The directory card and the profile carry booleans only — the phone
        // number must not reach server-rendered HTML that crawlers read.
        $index = $this->getJson('/api/public/teachers')->assertOk();
        $index->assertDontSee('+994 50 111 22 33')->assertDontSee('@someteacher');

        $show = $this->getJson("/api/public/teachers/{$profile->slug}")->assertOk();
        $show->assertDontSee('+994 50 111 22 33')
            ->assertDontSee('@someteacher')
            ->assertJsonPath('has_phone', true)
            ->assertJsonPath('has_telegram', true)
            ->assertJsonPath('has_whatsapp', false)
            ->assertJsonMissingPath('phone')
            ->assertJsonMissingPath('telegram');
    }

    public function test_contact_reveal_returns_only_filled_channels(): void
    {
        $profile = $this->makeProfile(['phone' => '+994 50 111 22 33']);

        $this->getJson("/api/public/teachers/{$profile->slug}/contact")
            ->assertOk()
            ->assertJsonPath('contacts.phone', '+994 50 111 22 33')
            ->assertJsonMissingPath('contacts.whatsapp')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_contact_reveal_respects_visibility(): void
    {
        $owner = User::factory()->create();
        $profile = $this->makeProfile(['is_public' => false, 'phone' => '+994 50 999 88 77'], $owner);

        $this->getJson("/api/public/teachers/{$profile->slug}/contact")->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/public/teachers/{$profile->slug}/contact")
            ->assertOk()
            ->assertJsonPath('contacts.phone', '+994 50 999 88 77');
    }

    public function test_sitemap_lists_published_slugs_only(): void
    {
        $shown = $this->makeProfile();
        $hidden = $this->makeProfile(['is_public' => false]);

        $response = $this->getJson('/api/public/teachers/sitemap')->assertOk();

        $slugs = $response->json('teachers.*.slug');
        $this->assertContains($shown->slug, $slugs);
        $this->assertNotContains($hidden->slug, $slugs);
    }

    public function test_taxonomy_endpoint_localises_labels(): void
    {
        // Locale comes from Accept-Language, falling back to config('app.locale')
        // — which is 'en', not 'az'. Callers that want Azerbaijani have to ask
        // for it, so the landing site's server fetches send the header.
        $az = $this->getJson('/api/public/taxonomy', ['Accept-Language' => 'az'])->assertOk();
        $this->assertSame('riyaziyyat', $az->json('subjects.0.slug'));
        $this->assertSame('Riyaziyyat', $az->json('subjects.0.label'));
        // The mode label must not call it the teacher's *home*.
        $this->assertSame('Müəllimin yanında', $az->json('modes.1.label'));

        $ru = $this->getJson('/api/public/taxonomy', ['Accept-Language' => 'ru'])->assertOk();
        $this->assertSame('Математика', $ru->json('subjects.0.label'));

        $en = $this->getJson('/api/public/taxonomy')->assertOk();
        $this->assertSame('Mathematics', $en->json('subjects.0.label'));
        $this->assertSame("At the teacher's place", $en->json('modes.1.label'));

        // Slugs are stable across locales — they are the stored values and URLs.
        $this->assertSame($az->json('subjects.*.slug'), $ru->json('subjects.*.slug'));

        $this->assertCount(12, $az->json('districts.baki'));
    }

    public function test_hidden_profile_404s_for_strangers_but_renders_for_owner(): void
    {
        $owner = User::factory()->create();
        $profile = $this->makeProfile(['is_public' => false], $owner);

        $this->getJson("/api/public/teachers/{$profile->slug}")->assertNotFound();

        $stranger = User::factory()->create();
        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/public/teachers/{$profile->slug}")
            ->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/public/teachers/{$profile->slug}")
            ->assertOk()
            ->assertJsonPath('is_public', false);
    }

    public function test_cv_streaming_respects_visibility(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $path = UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')->store('profiles/'.$owner->id, 'local');
        $profile = $this->makeProfile(['is_public' => false, 'cv_path' => $path, 'cv_original_name' => 'cv.pdf'], $owner);

        $this->get("/api/public/teachers/{$profile->slug}/cv")->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->get("/api/public/teachers/{$profile->slug}/cv")
            ->assertOk();

        $profile->update(['is_public' => true]);
        $this->get("/api/public/teachers/{$profile->slug}/cv")->assertOk();
    }

    public function test_avatar_is_served_regardless_of_visibility(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $path = UploadedFile::fake()->image('me.png')->store('profiles/'.$owner->id, 'local');
        $profile = $this->makeProfile(['is_public' => false, 'avatar_path' => $path], $owner);

        $this->get("/api/public/teachers/{$profile->slug}/avatar")->assertOk();
    }

    public function test_pagination_shape(): void
    {
        foreach (range(1, 15) as $i) {
            $this->makeProfile();
        }

        $response = $this->getJson('/api/public/teachers')->assertOk();

        $this->assertCount(12, $response->json('data'));
        $this->assertSame(15, $response->json('total'));
        $this->assertSame(2, $response->json('last_page'));
    }
}
