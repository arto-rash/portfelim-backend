<?php

namespace Database\Seeders;

use App\Models\Classroom;
use App\Models\Lesson;
use App\Models\Material;
use App\Models\Organization;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\RosterStudent;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\RosterLinker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo accounts for the login page "Try a demo" buttons.
 *
 * Idempotent – safe to run repeatedly in production:
 *     php artisan db:seed --class=DemoSeeder --force
 *
 * Credentials are public by design (the buttons log straight in):
 *     demo.admin@portfelim.app   / demopass123   (is_admin + teacher tools)
 *     demo.teacher@portfelim.app / demopass123   (teacher, published profile, credits; member of BOTH qurums)
 *     demo.student@portfelim.app / demopass123   (student, linked to the demo teacher)
 *     demo.qurum@portfelim.app   / demopass123   (staff – owns the first demo qurum)
 *     demo.qurum2@portfelim.app  / demopass123   (staff – owns the second demo qurum)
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

        $staff = $this->upsertUser('demo.qurum@portfelim.app', [
            'name' => 'Demo Director',
            'role' => User::ROLE_STAFF,
            'organization' => 'Demo Liseyi',
        ]);

        // A second staff account owning a second qurum. Teachers can belong to
        // more than one qurum, so the demo teacher joins both — this is what
        // makes the org switcher and the whole multi-qurum flow visible.
        $staff2 = $this->upsertUser('demo.qurum2@portfelim.app', [
            'name' => 'Demo Director 2',
            'role' => User::ROLE_STAFF,
            'organization' => 'Demo Gimnaziyası',
        ]);

        // Qurum #1: trial plan, Baku.
        $org = $this->upsertOrg($staff, [
            'name' => 'Demo Liseyi',
            'about' => 'Demo qurum – Portfelim-in qurum panelini araşdırmaq üçün.',
            'location' => 'Bakı, Azərbaycan',
            'plan' => Organization::PLAN_TRIAL,
            'plan_until' => now()->addDays(30),
        ]);

        // Qurum #2: active plan, Ganja — visibly different (name, plan badge,
        // library) when the teacher switches to it.
        $org2 = $this->upsertOrg($staff2, [
            'name' => 'Demo Gimnaziyası',
            'about' => 'İkinci demo qurum – bir müəllimin bir neçə quruma üzv ola biləcəyini göstərir.',
            'location' => 'Gəncə, Azərbaycan',
            'plan' => Organization::PLAN_ACTIVE,
            'plan_until' => now()->addYear(),
        ]);

        // The demo teacher is an ACTIVE member of BOTH qurums; each staff owner
        // is the admin of their own. Status is set explicitly so a re-seed heals
        // any earlier 'pending' row into a working demo.
        $org->members()->syncWithoutDetaching([
            $staff->id => ['org_role' => Organization::ROLE_ADMIN, 'status' => Organization::MEMBER_ACTIVE],
            $teacher->id => ['org_role' => Organization::ROLE_TEACHER, 'status' => Organization::MEMBER_ACTIVE],
        ]);
        $org2->members()->syncWithoutDetaching([
            $staff2->id => ['org_role' => Organization::ROLE_ADMIN, 'status' => Organization::MEMBER_ACTIVE],
            $teacher->id => ['org_role' => Organization::ROLE_TEACHER, 'status' => Organization::MEMBER_ACTIVE],
        ]);

        // Published profile so the demo teacher shows up in the public directory.
        $existingSlug = TeacherProfile::where('user_id', $teacher->id)->value('slug');
        TeacherProfile::updateOrCreate(
            ['user_id' => $teacher->id],
            [
                'slug' => $existingSlug ?? TeacherProfile::generateSlug($teacher),
                'headline' => 'Mathematics & Physics teacher',
                'bio' => 'Demo teacher account for exploring Portfelim – exams, resources, the calendar and the public profile. Look around freely.',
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

        // A demo class containing the demo student.
        $classroom = Classroom::updateOrCreate(
            ['user_id' => $teacher->id, 'name' => '9A'],
            [
                'subject' => 'Riyaziyyat',
                'join_code' => Classroom::where('user_id', $teacher->id)->where('name', '9A')->value('join_code')
                    ?? Classroom::generateJoinCode(),
            ],
        );
        $classroom->students()->syncWithoutDetaching([$roster->id]);

        // A completed homework set shared to the demo class (no password),
        // so the demo student sees an assignment and can take it online.
        $hwSet = QuestionSet::firstOrCreate(
            ['user_id' => $teacher->id, 'title' => 'Kəsrlər – ev tapşırığı'],
            [
                'group_id' => (string) \Illuminate\Support\Str::uuid(),
                'variant_number' => 1,
                'purpose' => QuestionSet::PURPOSE_HOMEWORK,
                'language' => 'Azerbaijani',
                'num_mcq' => 1,
                'num_open' => 1,
                'status' => QuestionSet::STATUS_COMPLETED,
                'credits_spent' => 0,
            ],
        );
        if ($hwSet->questions()->count() === 0) {
            $hwSet->questions()->create([
                'type' => 'mcq', 'position' => 1,
                'prompt' => '1/2 + 1/4 neçə edir?',
                'options' => ['1/6', '3/4', '2/6', '1/8'],
                'answer' => '3/4', 'points' => 1,
                'explanation' => 'Ortaq məxrəc 4-dür: 2/4 + 1/4 = 3/4.',
            ]);
            $hwSet->questions()->create([
                'type' => 'open', 'position' => 2,
                'prompt' => 'Kəsrləri toplayarkən ortaq məxrəcin nə üçün lazım olduğunu izah edin.',
                'options' => [], 'answer' => 'Kəsrləri toplamaq üçün hissələr eyni ölçüdə olmalıdır – ortaq məxrəc bunu təmin edir.',
                'points' => 2,
            ]);
        }
        Quiz::firstOrCreate(
            ['user_id' => $teacher->id, 'group_id' => $hwSet->group_id, 'classroom_id' => $classroom->id],
            [
                'title' => $hwSet->title,
                'kind' => Quiz::KIND_HOMEWORK,
                'code' => strtoupper(\Illuminate\Support\Str::random(6)),
                'is_open' => true,
                'password_required' => false,
                'show_results' => true,
            ],
        );

        // A completed material shared to the demo qurum library AND the demo class.
        $material = Material::firstOrCreate(
            ['user_id' => $teacher->id, 'title' => 'Kəsrlər – dərs planı'],
            [
                'kind' => 'lesson_plan',
                'language' => 'Azerbaijani',
                'status' => Material::STATUS_COMPLETED,
                'organization_id' => $org->id,
                'content' => "## Məqsədlər\n\n- Kəsr anlayışını başa düşmək\n- Ortaq məxrəclə toplama\n\n## Gedişat\n\n1. **Isınma (5 dəq):** gündəlik həyatda kəsrlər\n2. **İzah (15 dəq):** ortaq məxrəc nümunələri\n3. **Məşq (15 dəq):** iş vərəqi üzərində cütlərlə iş\n4. **Yekun (5 dəq):** qısa sorğu\n\n## Ev tapşırığı\n\nKəsrlərin toplanmasına aid 5 misal.",
            ],
        );
        $material->classrooms()->syncWithoutDetaching([$classroom->id]);

        // A material in the SECOND qurum's library, so switching to it shows
        // real content instead of an empty shelf.
        Material::firstOrCreate(
            ['user_id' => $teacher->id, 'title' => 'Həndəsə – giriş dərsi'],
            [
                'kind' => 'lesson_plan',
                'language' => 'Azerbaijani',
                'status' => Material::STATUS_COMPLETED,
                'organization_id' => $org2->id,
                'content' => "## Məqsəd\n\n- Əsas həndəsi fiqurlarla tanışlıq\n\n## Gedişat\n\n1. Nöqtə, xətt, bucaq\n2. Üçbucaq və dördbucaqlılar\n3. Qısa məşq (10 dəq)",
            ],
        );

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

    /**
     * Create or update the demo qurum owned by $owner, keyed on owner_id (one
     * qurum per demo owner). An existing slug / invite code is preserved so
     * shared links stay valid across re-seeds. $attributes must include 'name'
     * and must NOT include slug or invite_code.
     */
    private function upsertOrg(User $owner, array $attributes): Organization
    {
        return Organization::updateOrCreate(
            ['owner_id' => $owner->id],
            array_merge([
                'slug' => Organization::where('owner_id', $owner->id)->value('slug')
                    ?? Organization::generateSlug($attributes['name']),
                'invite_code' => Organization::where('owner_id', $owner->id)->value('invite_code')
                    ?? Organization::generateInviteCode(),
            ], $attributes),
        );
    }
}
