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
 * Demo accounts for local development.
 *
 * These used to back one-click "Try a demo" buttons on the login page. Those
 * buttons are gone and the seeded accounts have been deleted from production,
 * because a shared password published in the JS bundle is a way in for anyone
 * who read it — and one of these accounts is an admin.
 *
 * Refuses to run in production for that reason. Locally it is idempotent:
 *     php artisan db:seed --class=DemoSeeder
 *
 * Credentials are deliberately weak and deliberately local-only:
 *     demo.admin@jabish.az   / demopass123   (is_admin + teacher tools)
 *     demo.teacher@jabish.az / demopass123   (teacher, published profile, credits; member of BOTH qurums)
 *     demo.student@jabish.az / demopass123   (student, linked to the demo teacher)
 *     demo.qurum@jabish.az   / demopass123   (staff – owns the first demo qurum)
 *     demo.qurum2@jabish.az  / demopass123   (staff – owns the second demo qurum)
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'demopass123';

    public function run(): void
    {
        // A weak shared password is fine on a laptop and indefensible on the
        // live box. Refusing here rather than trusting whoever types the
        // command: the accounts this creates include an admin.
        if (app()->environment('production')) {
            throw new \RuntimeException(
                'DemoSeeder will not run in production: it creates accounts with a public password, one of them an admin.'
            );
        }

        $this->upsertUser('demo.admin@jabish.az', [
            'name' => 'Demo Admin',
            'role' => User::ROLE_TEACHER,
            'is_admin' => true,
            'credits' => 200,
        ]);

        $teacher = $this->upsertUser('demo.teacher@jabish.az', [
            'name' => 'Demo Teacher',
            'role' => User::ROLE_TEACHER,
            'school' => 'Demo School',
            'credits' => 200,
        ]);

        $student = $this->upsertUser('demo.student@jabish.az', [
            'name' => 'Demo Student',
            'role' => User::ROLE_STUDENT,
        ]);

        $staff = $this->upsertUser('demo.qurum@jabish.az', [
            'name' => 'Demo Director',
            'role' => User::ROLE_STAFF,
            'organization' => 'Demo Liseyi',
        ]);

        // A second staff account owning a second qurum. Teachers can belong to
        // more than one qurum, so the demo teacher joins both — this is what
        // makes the org switcher and the whole multi-qurum flow visible.
        $staff2 = $this->upsertUser('demo.qurum2@jabish.az', [
            'name' => 'Demo Director 2',
            'role' => User::ROLE_STAFF,
            'organization' => 'Demo Gimnaziyası',
        ]);

        // Qurum #1: trial plan, Baku.
        $org = $this->upsertOrg($staff, [
            'name' => 'Demo Liseyi',
            'about' => 'Demo qurum – Jabishin qurum panelini araşdırmaq üçün.',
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
        $demoProfile = TeacherProfile::updateOrCreate(
            ['user_id' => $teacher->id],
            [
                'slug' => $existingSlug ?? TeacherProfile::generateSlug($teacher),
                'headline' => 'Riyaziyyat və fizika müəllimi',
                'bio' => 'Demo teacher account for exploring Jabish – exams, resources, the calendar and the public profile. Look around freely.',
                'city' => 'baki',
                'district' => 'nesimi',
                'phone' => '+994 50 000 00 00',
                'whatsapp' => '+994 50 000 00 00',
                'is_public' => true,
                'listing_until' => now()->addMonths(6),
            ],
        );
        $this->taxonomy($demoProfile, ['riyaziyyat', 'fizika'], ['9', '10', '11'], [
            'online' => 20,
            'teacher_place' => 25,
        ]);

        $this->seedDirectory();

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

        // A completed EXAM (2 variants) so the exams library, share dialog and
        // dashboard have real content to show.
        $exam1 = QuestionSet::firstOrCreate(
            ['user_id' => $teacher->id, 'title' => 'Tənliklər – yoxlama işi', 'variant_number' => 1],
            [
                'group_id' => (string) \Illuminate\Support\Str::uuid(),
                'purpose' => QuestionSet::PURPOSE_EXAM,
                'language' => 'Azerbaijani',
                'num_mcq' => 2,
                'num_open' => 1,
                'status' => QuestionSet::STATUS_COMPLETED,
                'credits_spent' => 0,
            ],
        );
        $exam2 = QuestionSet::firstOrCreate(
            ['user_id' => $teacher->id, 'title' => 'Tənliklər – yoxlama işi', 'variant_number' => 2],
            [
                'group_id' => $exam1->group_id,
                'purpose' => QuestionSet::PURPOSE_EXAM,
                'language' => 'Azerbaijani',
                'num_mcq' => 2,
                'num_open' => 1,
                'status' => QuestionSet::STATUS_COMPLETED,
                'credits_spent' => 0,
            ],
        );
        foreach ([[$exam1, '5x = 20 tənliyində x neçədir?', ['2', '4', '5', '10'], '4'],
            [$exam2, '3x = 18 tənliyində x neçədir?', ['3', '6', '9', '12'], '6']] as [$set, $prompt, $options, $answer]) {
            if ($set->questions()->count() === 0) {
                $set->questions()->create([
                    'type' => 'mcq', 'position' => 1,
                    'prompt' => $prompt, 'options' => $options,
                    'answer' => $answer, 'points' => 1,
                    'explanation' => 'Hər iki tərəfi əmsala bölürük.',
                ]);
                $set->questions()->create([
                    'type' => 'mcq', 'position' => 2,
                    'prompt' => 'x + 7 = 12 olarsa, x-i tapın.',
                    'options' => ['3', '4', '5', '7'],
                    'answer' => '5', 'points' => 1,
                    'explanation' => '12 − 7 = 5.',
                ]);
                $set->questions()->create([
                    'type' => 'open', 'position' => 3,
                    'prompt' => 'Tənliyi həll edin və addımları izah edin: 2x + 4 = 10',
                    'options' => [], 'answer' => '2x = 6, x = 3.',
                    'points' => 2,
                ]);
            }
        }

        // The exam shared as a link, with one graded and one ungraded
        // submission — populates the results screen and the "to grade" count.
        $examQuiz = Quiz::firstOrCreate(
            ['user_id' => $teacher->id, 'group_id' => $exam1->group_id, 'classroom_id' => null],
            [
                'title' => $exam1->title,
                'kind' => Quiz::KIND_EXAM,
                'code' => strtoupper(\Illuminate\Support\Str::random(6)),
                'is_open' => true,
                'password_required' => false,
                'show_results' => true,
            ],
        );
        if ($examQuiz->submissions()->count() === 0) {
            $q = $exam1->questions()->orderBy('position')->get();
            $examQuiz->submissions()->create([
                'question_set_id' => $exam1->id,
                'token' => (string) \Illuminate\Support\Str::uuid(),
                'student_name' => 'Aysel Məmmədova',
                'answers' => [$q[0]->id => 1, $q[1]->id => 2, $q[2]->id => '2x = 10 - 4 = 6, x = 3'],
                'grades' => [$q[2]->id => 2],
                'score' => 2, 'max_score' => 2,
                'submitted_at' => now()->subDay(),
            ]);
            $examQuiz->submissions()->create([
                'question_set_id' => $exam1->id,
                'token' => (string) \Illuminate\Support\Str::uuid(),
                'student_name' => 'Tural Əliyev',
                'answers' => [$q[0]->id => 0, $q[1]->id => 2, $q[2]->id => 'x = 3 alınır'],
                'score' => 1, 'max_score' => 2,
                'submitted_at' => now()->subHours(3),
            ]);
        }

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

    /**
     * Replace a profile's taxonomy rows. $rates is mode => hourly price in AZN.
     */
    private function taxonomy(TeacherProfile $profile, array $subjects, array $grades, array $rates): void
    {
        $profile->subjectRows()->delete();
        foreach ($subjects as $subject) {
            $profile->subjectRows()->create(['subject' => $subject]);
        }

        $profile->gradeRows()->delete();
        foreach ($grades as $grade) {
            $profile->gradeRows()->create(['grade' => (string) $grade]);
        }

        $profile->rates()->delete();
        foreach ($rates as $mode => $price) {
            $profile->rates()->create(['mode' => $mode, 'price_azn' => $price]);
        }
    }

    /**
     * A directory with enough teachers in it to actually exercise the filters —
     * spread across subjects, grades, cities, districts, modes and price bands,
     * with a couple of premium and one unpublished profile.
     *
     * These are seed accounts, not real people: emails are @jabish.az and
     * the phone numbers are the reserved +994 50 000 00 XX range so nobody real
     * gets called by someone poking at a demo.
     */
    private function seedDirectory(): void
    {
        foreach (self::DIRECTORY as $i => $row) {
            $user = User::updateOrCreate(
                ['email' => $row['email']],
                [
                    'name' => $row['name'],
                    'role' => User::ROLE_TEACHER,
                    'email_verified_at' => now(),
                    'password' => self::PASSWORD,
                    'school' => $row['school'] ?? null,
                ],
            );

            $slug = TeacherProfile::where('user_id', $user->id)->value('slug');
            $profile = TeacherProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'slug' => $slug ?? TeacherProfile::generateSlug($user),
                    'headline' => $row['headline'],
                    'bio' => $row['bio'],
                    'city' => $row['city'],
                    'district' => $row['district'] ?? null,
                    'phone' => sprintf('+994 50 000 00 %02d', $i + 1),
                    'whatsapp' => $row['whatsapp'] ?? null,
                    'telegram' => $row['telegram'] ?? null,
                    'is_public' => $row['is_public'] ?? true,
                    'listing_until' => now()->addMonths(6),
                    'premium_until' => ($row['premium'] ?? false) ? now()->addMonth() : null,
                ],
            );

            $this->taxonomy($profile, $row['subjects'], $row['grades'], $row['rates']);
        }
    }

    /** @var list<array<string,mixed>> */
    private const DIRECTORY = [
        [
            'email' => 'seed.aysel@jabish.az',
            'name' => 'Aysel Məmmədova',
            'school' => '№ 132 tam orta məktəb',
            'headline' => 'Riyaziyyat müəllimi · 12 illik təcrübə',
            'bio' => 'Buraxılış və qəbul imtahanlarına hazırlaşan şagirdlərlə işləyirəm. Hər dərsdən sonra qısa ev tapşırığı və geri dönüş verirəm.',
            'city' => 'baki', 'district' => 'nesimi',
            'subjects' => ['riyaziyyat', 'imtahana-hazirliq'],
            'grades' => ['9', '10', '11'],
            'rates' => ['online' => 25, 'teacher_place' => 30, 'student_place' => 40],
            'whatsapp' => '+994 50 000 00 01',
            'premium' => true,
        ],
        [
            'email' => 'seed.rauf@jabish.az',
            'name' => 'Rauf Əliyev',
            'headline' => 'Fizika və riyaziyyat, onlayn',
            'bio' => 'Yalnız onlayn dərs deyirəm. Məsələ həlli üzərində qurulmuş dərslər, ekran paylaşımı ilə.',
            'city' => 'gence',
            'subjects' => ['fizika', 'riyaziyyat'],
            'grades' => ['7', '8', '9', '10', '11'],
            'rates' => ['online' => 18],
            'telegram' => '@raufeliyev',
        ],
        [
            'email' => 'seed.nurana@jabish.az',
            'name' => 'Nuranə Hüseynova',
            'headline' => 'İngilis dili · IELTS hazırlığı',
            'bio' => 'IELTS və ümumi ingilis dili. Danışıq bacarığına ayrıca vaxt ayırıram.',
            'city' => 'baki', 'district' => 'yasamal',
            'subjects' => ['ingilis-dili'],
            'grades' => ['9', '10', '11', 'universitet'],
            'rates' => ['online' => 30, 'student_place' => 45],
            'whatsapp' => '+994 50 000 00 03',
            'premium' => true,
        ],
        [
            'email' => 'seed.elnur@jabish.az',
            'name' => 'Elnur Qasımov',
            'headline' => 'Kimya müəllimi',
            'bio' => 'Kimyanı formula əzbərləmədən, məntiqlə izah edirəm. Laboratoriya videoları ilə dəstəkləyirəm.',
            'city' => 'baki', 'district' => 'xetai',
            'subjects' => ['kimya', 'biologiya'],
            'grades' => ['8', '9', '10', '11'],
            'rates' => ['teacher_place' => 22, 'online' => 20],
        ],
        [
            'email' => 'seed.leyla@jabish.az',
            'name' => 'Leyla Rəhimli',
            'headline' => 'İbtidai siniflər · ev tapşırığı dəstəyi',
            'bio' => 'İbtidai sinif şagirdləri ilə oxu, yazı və hesab üzərində işləyirəm. Şagirdin evinə gedirəm.',
            'city' => 'baki', 'district' => 'binaqadi',
            'subjects' => ['ibtidai-sinifler', 'azerbaycan-dili'],
            'grades' => ['1', '2', '3', '4'],
            'rates' => ['student_place' => 20],
        ],
        [
            'email' => 'seed.samir@jabish.az',
            'name' => 'Samir Bağırov',
            'headline' => 'İnformatika və proqramlaşdırma',
            'bio' => 'Məktəb informatikası, həmçinin Python ilə ilk addımlar. Universitet tələbələri ilə də işləyirəm.',
            'city' => 'sumqayit',
            'subjects' => ['informatika', 'mentiq'],
            'grades' => ['9', '10', '11', 'universitet'],
            'rates' => ['online' => 35],
            'telegram' => '@samirbagirov',
        ],
        [
            'email' => 'seed.gunel@jabish.az',
            'name' => 'Günel Səfərova',
            'headline' => 'Azərbaycan dili və ədəbiyyat',
            'bio' => 'İnşa yazmaq, mətn təhlili və qrammatika. Buraxılış imtahanına hazırlıq.',
            'city' => 'baki', 'district' => 'sebail',
            'subjects' => ['azerbaycan-dili', 'edebiyyat'],
            'grades' => ['5', '6', '7', '8', '9', '10', '11'],
            'rates' => ['online' => 15, 'teacher_place' => 18],
        ],
        [
            'email' => 'seed.orxan@jabish.az',
            'name' => 'Orxan Vəliyev',
            'headline' => 'Tarix və coğrafiya',
            'bio' => 'Xəritə və cədvəllərlə işləyən dərslər. Tarixi tarixləri əzbərləmək yerinə səbəb-nəticə üzərində qururam.',
            'city' => 'mingecevir',
            'subjects' => ['tarix', 'cografiya'],
            'grades' => ['6', '7', '8', '9', '10', '11'],
            'rates' => ['online' => 14, 'student_place' => 20],
        ],
        [
            'email' => 'seed.zeynab@jabish.az',
            'name' => 'Zeynəb Muradova',
            'headline' => 'Rus dili · sıfırdan başlayanlar üçün',
            'bio' => 'Rus dilini sıfırdan öyrədirəm, həmçinin rus bölməsi şagirdlərinə dəstək.',
            'city' => 'baki', 'district' => 'narimanov',
            'subjects' => ['rus-dili'],
            'grades' => ['1', '2', '3', '4', '5', '6', 'universitet'],
            'rates' => ['online' => 20, 'teacher_place' => 24],
        ],
        [
            'email' => 'seed.kamran@jabish.az',
            'name' => 'Kamran İsmayılov',
            'headline' => 'Alman dili (A1–B2)',
            'bio' => 'Almaniyada təhsil almaq istəyənlər üçün dil hazırlığı. Goethe imtahan formatı.',
            'city' => 'baki', 'district' => 'nizami',
            'subjects' => ['alman-dili'],
            'grades' => ['9', '10', '11', 'universitet'],
            'rates' => ['online' => 28],
        ],
        [
            'email' => 'seed.sevinc@jabish.az',
            'name' => 'Sevinc Abbasova',
            'headline' => 'Biologiya · tibb universitetinə hazırlıq',
            'bio' => 'Tibb istiqamətində qəbul imtahanına hazırlıq. Sxem və testlərlə möhkəmləndirmə.',
            'city' => 'lenkeran',
            'subjects' => ['biologiya', 'imtahana-hazirliq'],
            'grades' => ['10', '11'],
            'rates' => ['online' => 24, 'teacher_place' => 26],
        ],
        [
            'email' => 'seed.tural@jabish.az',
            'name' => 'Tural Həsənov',
            'headline' => 'Musiqi · gitara və solfec',
            // Deliberately left unpublished: proves the directory hides drafts
            // and that an owner can still preview their own profile.
            'bio' => 'Bu profil hələ dərc olunmayıb.',
            'city' => 'baki', 'district' => 'yasamal',
            'subjects' => ['musiqi'],
            'grades' => ['1', '2', '3', '4', '5'],
            'rates' => ['teacher_place' => 30],
            'is_public' => false,
        ],
    ];
}
