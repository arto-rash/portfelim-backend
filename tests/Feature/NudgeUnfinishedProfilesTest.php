<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use App\Notifications\UnfinishedProfileReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NudgeUnfinishedProfilesTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(array $user = [], ?array $profile = []): User
    {
        $u = User::factory()->create(['role' => User::ROLE_TEACHER]);
        $u->forceFill(['created_at' => now()->subDays(2), ...$user])->save();
        if ($profile !== null) {
            TeacherProfile::create(['user_id' => $u->id, 'slug' => 't'.$u->id, 'is_public' => false, ...$profile]);
        }

        return $u;
    }

    public function test_new_hidden_profiles_get_one_mail_once_with_a_link_to_the_missing_step(): void
    {
        Notification::fake();
        $hidden = $this->teacher(['name' => 'Jalə'], ['headline' => 'Riyaziyyat']);
        $noProfile = $this->teacher([], null);
        $tooNew = $this->teacher(['created_at' => now()->subHours(3)]);
        $tooOld = $this->teacher(['created_at' => now()->subDays(20)]);
        $public = $this->teacher([], ['is_public' => true]);
        $nudged = $this->teacher(['profile_nudged_at' => now()->subDay()]);

        $this->artisan('profiles:nudge-unfinished')->assertSuccessful();
        $this->artisan('profiles:nudge-unfinished')->assertSuccessful();

        Notification::assertSentToTimes($hidden, UnfinishedProfileReminder::class, 1);
        Notification::assertSentTo($noProfile, UnfinishedProfileReminder::class);
        foreach ([$tooNew, $tooOld, $public, $nudged] as $u) {
            Notification::assertNotSentTo($u, UnfinishedProfileReminder::class);
        }
        $this->assertNotNull($hidden->fresh()->profile_nudged_at);

        Notification::assertSentTo($hidden, UnfinishedProfileReminder::class, function (UnfinishedProfileReminder $n) use ($hidden) {
            $mail = $n->toMail($hidden);
            $text = implode("\n", $mail->introLines);

            return str_ends_with($mail->actionUrl, '/onboarding?step=2')
                && str_contains($text, 'qalanlar: fənn, siniflər, dərs qiyməti, telefon və ya WhatsApp nömrəsi.')
                && str_contains($text, 'hamıya açıq yazılmır')
                && ! str_contains($text, 'dərc');
        });
    }

    public function test_only_the_phone_left_is_one_step(): void
    {
        $u = User::factory()->create(['name' => 'Nijat']);
        $mail = (new UnfinishedProfileReminder(['phone'], 3))->toMail($u);

        $this->assertStringContainsString('bir addım qalıb', $mail->subject);
        $this->assertStringContainsString('Yalnız telefon və ya WhatsApp nömrəsi qalıb', implode("\n", $mail->introLines));
        $this->assertStringContainsString('3 yer qalıb', implode("\n", $mail->introLines));
        $this->assertStringEndsWith('/onboarding?step=5', $mail->actionUrl);
    }
}
