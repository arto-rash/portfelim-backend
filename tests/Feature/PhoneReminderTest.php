<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use App\Notifications\PhoneMissingReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PhoneReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_hidden_profiles_without_a_phone_get_it_and_the_mail_lists_whats_left(): void
    {
        Notification::fake();
        $noPhone = User::factory()->create(['role' => User::ROLE_TEACHER, 'name' => 'Alima']);
        TeacherProfile::create(['user_id' => $noPhone->id, 'slug' => 't'.$noPhone->id, 'headline' => 'Riyaziyyat', 'is_public' => false]);
        $withPhone = User::factory()->create(['role' => User::ROLE_TEACHER]);
        TeacherProfile::create(['user_id' => $withPhone->id, 'slug' => 't'.$withPhone->id, 'phone' => '+994501234567', 'is_public' => false]);
        $skipped = User::factory()->create(['role' => User::ROLE_TEACHER]);
        TeacherProfile::create(['user_id' => $skipped->id, 'slug' => 't'.$skipped->id, 'is_public' => false]);

        $this->artisan('profiles:remind-phone', ['--except' => (string) $skipped->id])->assertSuccessful();

        Notification::assertSentTo($noPhone, PhoneMissingReminder::class, function (PhoneMissingReminder $n) use ($noPhone) {
            $mail = $n->toMail($noPhone);
            $text = implode("\n", $mail->introLines);

            return str_contains($mail->subject, 'profilinizi açmağa bir addım qalıb')
                && str_contains($mail->actionUrl, '/onboarding?step=5')
                && str_contains($text, 'Profilinizi açmaq üçün qalanlar: telefon nömrəsi, fənn, sinif, dərs qiyməti.')
                && ! str_contains($text, 'dərc');
        });
        Notification::assertNotSentTo($withPhone, PhoneMissingReminder::class);
        Notification::assertNotSentTo($skipped, PhoneMissingReminder::class);
    }

    public function test_only_the_phone_missing_reads_as_one_minute(): void
    {
        $u = User::factory()->create(['name' => 'Alima']);
        $text = implode("\n", (new PhoneMissingReminder(['phone'], 0))->toMail($u)->introLines);

        $this->assertStringContainsString('Yalnız nömrə qalıb', $text);
        $this->assertStringContainsString('hələlik tamamilə pulsuzdur', $text);
        $this->assertStringNotContainsString('25 müəllim', $text);
    }
}
