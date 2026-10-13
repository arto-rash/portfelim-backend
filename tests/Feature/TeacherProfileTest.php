<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeacherProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_is_created_on_first_access_with_unique_slug(): void
    {
        $a = User::factory()->create(['name' => 'Aysel Məmmədova']);
        $b = User::factory()->create(['name' => 'Aysel Məmmədova']);

        $slugA = $this->actingAs($a, 'sanctum')->getJson('/api/teacher-profile')->assertOk()->json('slug');
        $slugB = $this->actingAs($b, 'sanctum')->getJson('/api/teacher-profile')->assertOk()->json('slug');

        $this->assertNotSame($slugA, $slugB);
        $this->assertStringStartsWith($slugA, $slugB);

        // Re-access returns the same profile, not a new one.
        $this->actingAs($a, 'sanctum')->getJson('/api/teacher-profile')->assertJsonPath('slug', $slugA);
        $this->assertSame(1, TeacherProfile::where('user_id', $a->id)->count());
    }

    /** Everything a profile needs before it may go public. */
    private function publishable(): array
    {
        return [
            'headline' => 'Math teacher',
            'phone' => '+994 50 111 22 33',
            'subjects' => ['riyaziyyat'],
            'grades' => ['9'],
            'rates' => [['mode' => 'online', 'price_azn' => 20]],
        ];
    }

    public function test_a_half_typed_phone_number_is_refused(): void
    {
        $user = User::factory()->create(['role' => 'teacher']);

        // Stopped in the UI too, but a plausible-looking string is exactly what
        // the API would otherwise store without complaint.
        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', ['phone' => '+994 10 3'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', ['whatsapp' => '+994 10'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('whatsapp');

        // A whole number goes through, spaces and all.
        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', ['phone' => '+994 10 312 06 65'])
            ->assertOk();

        // And clearing it stays allowed — blank is not incomplete.
        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/teacher-profile', ['phone' => null])
            ->assertOk();
    }

    public function test_cannot_publish_empty_profile(): void
    {
        $teacher = User::factory()->create();

        // Bare publish attempt: every requirement reports at once, so the
        // teacher isn't sent round the form one field at a time.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['is_public' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_public', 'phone', 'subjects', 'grades', 'rates']);

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [...$this->publishable(), 'is_public' => true])
            ->assertOk()
            ->assertJsonPath('is_public', true);
    }

    public function test_a_refused_publish_keeps_the_edits_but_leaves_the_profile_hidden(): void
    {
        $teacher = User::factory()->create();

        // The guard used to run after the save had committed: the teacher saw
        // the errors, yet the empty profile was already public.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                'city' => 'baki',
                'languages' => ['ingilis'],
                'is_public' => true,
            ])
            ->assertUnprocessable();

        $profile = TeacherProfile::where('user_id', $teacher->id)->sole();
        $this->assertFalse($profile->is_public);
        $this->assertSame('baki', $profile->city);
        $this->assertSame(['ingilis'], $profile->languageSlugs());
        // As a visitor: the owner may still preview their own hidden profile.
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/teachers/{$profile->slug}")->assertNotFound();
        $this->assertNull($teacher->fresh()->founding_member_no);
    }

    public function test_incomplete_public_profiles_can_be_hidden_in_bulk(): void
    {
        $empty = User::factory()->create();
        TeacherProfile::create(['user_id' => $empty->id, 'slug' => 'empty', 'is_public' => true, 'city' => 'baki']);
        $complete = User::factory()->create();
        $this->actingAs($complete, 'sanctum')
            ->patchJson('/api/teacher-profile', [...$this->publishable(), 'is_public' => true])
            ->assertOk();

        $this->artisan('profiles:hide-incomplete', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue(TeacherProfile::where('slug', 'empty')->value('is_public'));

        $this->artisan('profiles:hide-incomplete')->assertSuccessful();
        $this->assertFalse(TeacherProfile::where('slug', 'empty')->value('is_public'));
        $this->assertTrue(TeacherProfile::where('user_id', $complete->id)->value('is_public'));
    }

    public function test_publishing_in_person_teaching_requires_a_city(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                ...$this->publishable(),
                'rates' => [['mode' => 'student_place', 'price_azn' => 30]],
                'is_public' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');

        // Online-only needs no city.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [...$this->publishable(), 'is_public' => true])
            ->assertOk();
    }

    public function test_whatsapp_alone_is_enough_and_a_missing_headline_is_made_from_the_subjects(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                ...$this->publishable(),
                'headline' => null,
                'phone' => null,
                'whatsapp' => '+994 50 111 22 33',
                'subjects' => ['riyaziyyat', 'fizika'],
                'is_public' => true,
            ])
            ->assertOk()
            ->assertJsonPath('is_public', true)
            ->assertJsonPath('headline', 'Riyaziyyat və Fizika müəllimi');
    }

    public function test_the_dashboard_says_what_keeps_the_profile_hidden(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [...$this->publishable(), 'headline' => null, 'phone' => null])
            ->assertOk();

        // No headline is not counted: one is made from the subjects on publish.
        $this->actingAs($teacher, 'sanctum')->getJson('/api/teacher/overview')
            ->assertOk()
            ->assertJsonPath('profile.missing', ['phone']);
    }

    public function test_a_free_listing_never_runs_out(): void
    {
        $teacher = User::factory()->create();

        $response = $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [...$this->publishable(), 'is_public' => true])
            ->assertOk();

        // Free at launch: listed with no end date to show or reach.
        $this->assertTrue($response->json('listing.is_free'));
        $this->assertNull($response->json('listing.until'));
        $this->assertTrue(TeacherProfile::where('user_id', $teacher->id)->first()->isListed());

        // ...and a free listing writes no revenue row.
        $this->assertDatabaseMissing('purchases', ['kind' => 'listing']);
    }

    public function test_profile_fields_update(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', [
                'headline' => 'Physics teacher',
                'bio' => '10 years of experience.',
                'subjects' => ['fizika', 'riyaziyyat'],
                'grades' => ['10', '11'],
                'city' => 'baki',
                'district' => 'nesimi',
                'rates' => [
                    ['mode' => 'online', 'price_azn' => 20],
                    ['mode' => 'teacher_place', 'price_azn' => 35.5],
                ],
                'phone' => '+994 50 111 22 33',
            ])
            ->assertOk()
            ->assertJsonPath('city', 'baki')
            ->assertJsonPath('district', 'nesimi')
            ->assertJsonPath('contacts.phone', '+994 50 111 22 33');

        $profile = TeacherProfile::where('user_id', $teacher->id)->first();
        $this->assertEqualsCanonicalizing(['fizika', 'riyaziyyat'], $profile->subjectSlugs());
        $this->assertEqualsCanonicalizing(['10', '11'], $profile->gradeSlugs());
        $this->assertSame('20.00', $profile->minPrice());
    }

    public function test_taxonomy_values_are_validated_and_sets_are_replaced(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['subjects' => ['underwater-basket-weaving']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('subjects.0');

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['subjects' => ['riyaziyyat', 'fizika']])
            ->assertOk();

        // Sending the array again replaces the whole set rather than adding to it.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['subjects' => ['kimya']])
            ->assertOk();

        $this->assertSame(
            ['kimya'],
            TeacherProfile::where('user_id', $teacher->id)->first()->subjectSlugs(),
        );
    }

    public function test_district_is_cleared_when_it_does_not_belong_to_the_city(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['city' => 'baki', 'district' => 'yasamal'])
            ->assertOk()
            ->assertJsonPath('district', 'yasamal');

        // Ganja has no districts, so the stale Baku one must not survive.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/teacher-profile', ['city' => 'gence'])
            ->assertOk()
            ->assertJsonPath('district', null);
    }

    /**
     * An "Ultra HDR" camera JPEG: a primary image carrying hdrgm XMP, with a
     * second (gain map) JPEG appended after it — the shape a Galaxy S24 saves.
     */
    private function ultraHdrJpeg(int $width, int $height): string
    {
        $jpeg = function (int $w, int $h): string {
            $img = imagecreatetruecolor($w, $h);
            imagefill($img, 0, 0, imagecolorallocate($img, 200, 120, 60));
            ob_start();
            imagejpeg($img);

            return (string) ob_get_clean();
        };

        $xmp = "http://ns.adobe.com/xap/1.0/\0".'<x:xmpmeta><rdf:Description hdrgm:Version="1.0" hdrgm:GainMapMax="2.3"/></x:xmpmeta>';
        $app1 = "\xFF\xE1".pack('n', strlen($xmp) + 2).$xmp;
        $primary = $jpeg($width, $height);

        return substr($primary, 0, 2).$app1.substr($primary, 2).$jpeg(64, 64);
    }

    public function test_avatar_upload_is_shrunk_and_stripped_of_the_hdr_gain_map(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create();

        $original = $this->ultraHdrJpeg(1348, 1858);
        $this->assertStringContainsString('hdrgm', $original);
        $this->assertSame(2, substr_count($original, "\xFF\xD8\xFF"));

        $upload = UploadedFile::fake()->createWithContent('photo.jpg', $original);
        $path = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/avatar', ['file' => $upload])
            ->assertOk()
            ->json('avatar_path');

        $stored = Storage::disk('local')->get($path);
        $this->assertStringEndsWith('.jpg', $path);
        $this->assertStringNotContainsString('hdrgm', $stored);
        $this->assertSame(1, substr_count($stored, "\xFF\xD8\xFF"), 'only the primary image survives');

        [$w, $h] = getimagesizefromstring($stored);
        $this->assertSame(512, max($w, $h));
        $this->assertSame(371, $w);
    }

    public function test_normalize_avatars_command_rewrites_stored_originals(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create();
        Storage::disk('local')->put('profiles/1/old.jpeg', $this->ultraHdrJpeg(1000, 800));
        $profile = TeacherProfile::create([
            'user_id' => $teacher->id,
            'slug' => 'hdr-teacher',
            'avatar_path' => 'profiles/1/old.jpeg',
        ]);

        $this->artisan('avatars:normalize')->assertSuccessful();

        $profile->refresh();
        $this->assertNotSame('profiles/1/old.jpeg', $profile->avatar_path);
        Storage::disk('local')->assertMissing('profiles/1/old.jpeg');
        $this->assertStringNotContainsString('hdrgm', Storage::disk('local')->get($profile->avatar_path));
    }

    public function test_avatar_and_cv_upload_and_delete(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create();

        $avatar = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/avatar', ['file' => UploadedFile::fake()->image('me.jpg')])
            ->assertOk()
            ->json('avatar_path');
        Storage::disk('local')->assertExists($avatar);

        $cv = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/cv', ['file' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')])
            ->assertOk()
            ->json('cv_path');
        Storage::disk('local')->assertExists($cv);

        $this->actingAs($teacher, 'sanctum')->deleteJson('/api/teacher-profile/avatar')->assertOk();
        $this->actingAs($teacher, 'sanctum')->deleteJson('/api/teacher-profile/cv')->assertOk();
        Storage::disk('local')->assertMissing($avatar);
        Storage::disk('local')->assertMissing($cv);
    }

    public function test_certificate_crud_removes_file_on_delete(): void
    {
        Storage::fake('local');
        $teacher = User::factory()->create();

        $id = $this->actingAs($teacher, 'sanctum')
            ->post('/api/teacher-profile/certificates', [
                'title' => 'CELTA',
                'issuer' => 'Cambridge',
                'issued_on' => '2024-05-01',
                'file' => UploadedFile::fake()->create('celta.pdf', 50, 'application/pdf'),
            ])
            ->assertCreated()
            ->json('id');

        $path = TeacherProfile::first()->certificates()->find($id)->file_path;
        Storage::disk('local')->assertExists($path);

        $this->actingAs($teacher, 'sanctum')
            ->deleteJson("/api/teacher-profile/certificates/{$id}")
            ->assertOk();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_experience_validation_and_current_clears_end_date(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/teacher-profile/experiences', [
                'workplace' => 'School 42',
                'position' => 'Teacher',
                'start_date' => '2022-09-01',
                'end_date' => '2021-01-01',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_date');

        $exp = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/teacher-profile/experiences', [
                'workplace' => 'School 42',
                'position' => 'Teacher',
                'start_date' => '2022-09-01',
                'end_date' => '2024-06-30',
                'is_current' => true,
            ])
            ->assertCreated();

        $this->assertNull($exp->json('end_date'));
    }

    public function test_other_roles_cannot_touch_teacher_profile(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')->getJson('/api/teacher-profile')->assertForbidden();
    }
}
