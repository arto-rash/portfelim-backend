<?php

namespace Database\Seeders;

use App\Models\Lesson;
use App\Models\RosterStudent;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\RosterLinker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo accounts for the login page "Try a demo" buttons.
 *
 * Idempotent — safe to run repeatedly in production:
 *     php artisan db:seed --class=DemoSeeder --force
 *
 * Credentials are public by design (the buttons log straight in):
 *     demo.admin@portfelim.app   / demopass123   (is_admin + teacher tools)
 *     demo.teacher@portfelim.app / demopass123   (teacher, published profile, credits)
 *     demo.student@portfelim.app / demopass123   (student, linked to the demo teacher)
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'demopass123';

    public function run(): void
    {
        $this->upsertUser('demo.admin@portfelim.app', [
            'name' => 'Demo Admin',
            'role' => User::ROLE_TEACHER,
            'is_admin' => true,
            'credits' => 200,
        ]);

        $teacher = $this->upsertUser('demo.teacher@portfelim.app', [
            'name' => 'Demo Teacher',
            'role' => User::ROLE_TEACHER,
            'school' => 'Demo School',
            'credits' => 200,
        ]);

        $student = $this->upsertUser('demo.student@portfelim.app', [
            'name' => 'Demo Student',
            'role' => User::ROLE_STUDENT,
        ]);

        // Published profile so the demo teacher shows up in the public directory.
        $existingSlug = TeacherProfile::where('user_id', $teacher->id)->value('slug');
        TeacherProfile::updateOrCreate(
            ['user_id' => $teacher->id],
            [
                'slug' => $existingSlug ?? TeacherProfile::generateSlug($teacher),
                'headline' => 'Mathematics & Physics teacher',
                'bio' => 'Demo teacher account for exploring Portfelim — exams, resources, the calendar and the public profile. Look around freely.',
                'subjects' => ['Mathematics', 'Physics'],
                'location' => 'Baku, Azerbaijan',
                'is_public' => true,
            ],
        );

        // Put the demo student on the teacher's roster and link the account by email.
        $roster = RosterStudent::updateOrCreate(
            ['user_id' => $teacher->id, 'email' => $student->email],
            ['name' => $student->name],
        );
        RosterLinker::linkRosterEntry($roster);

        // A weekly lesson so the teacher calendar and student dashboard show
        // something. Anchored to this week (Tue 15:00), repeating with no end.
        $start = Carbon::now()->startOfWeek()->addDay()->setTime(15, 0);
        Lesson::updateOrCreate(
            ['user_id' => $teacher->id, 'roster_student_id' => $roster->id, 'title' => 'Weekly maths lesson'],
            [
                'starts_at' => $start,
                'ends_at' => $start->copy()->addHour(),
                'recurs_weekly' => true,
                'recurrence_until' => null,
                'notes' => 'Demo recurring lesson.',
            ],
        );
    }

    /**
     * Create or update a user by email. Password is passed as plaintext and
     * hashed by the model's `hashed` cast (which no-ops if already hashed).
     */
    private function upsertUser(string $email, array $attributes): User
    {
        return User::updateOrCreate(
            ['email' => $email],
            array_merge($attributes, [
                'email_verified_at' => now(),
                'password' => self::PASSWORD,
            ]),
        );
    }
}
