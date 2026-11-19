<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdminAnalyticsController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminPostController;
use App\Http\Controllers\Api\AdminUserContentController;
use App\Http\Controllers\Api\AnalyticsCollectController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClassInviteController;
use App\Http\Controllers\Api\ClassroomController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\CurriculumController;
use App\Http\Controllers\Api\DocxController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\FigurePictureController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\JobApplicationController;
use App\Http\Controllers\Api\JobPostController;
use App\Http\Controllers\Api\LessonController;
use App\Http\Controllers\Api\MaterialController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\OrgInviteController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PdfController;
use App\Http\Controllers\Api\PhotoCheckController;
use App\Http\Controllers\Api\PremiumController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PublicJobController;
use App\Http\Controllers\Api\PublicOrgController;
use App\Http\Controllers\Api\PublicPostController;
use App\Http\Controllers\Api\PublicQuizController;
use App\Http\Controllers\Api\PublicTeacherController;
use App\Http\Controllers\Api\QuestionBankController;
use App\Http\Controllers\Api\QuestionSetController;
use App\Http\Controllers\Api\QuizController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\ResourceController;
use App\Http\Controllers\Api\RosterController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\TaxonomyController;
use App\Http\Controllers\Api\TeacherDashboardController;
use App\Http\Controllers\Api\TeacherProfileController;
use App\Http\Controllers\Api\TranscribeController;
use Illuminate\Support\Facades\Route;

// Rate limits: AppServiceProvider::registerRateLimits.
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/auth/google', [AuthController::class, 'google'])->middleware('throttle:google');
Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-forgot');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset');

// Email confirmation. The verify link arrives by mail, so it must work with no
// bearer token — the signed URL is the credential. Signature and throttle are
// route middleware; the id/hash pair is checked in the controller.
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

// Public student quiz (no auth — students have no account). The id identifies
// the quiz; a password (verified in the controller) gates entry.
Route::middleware('throttle:quiz')->group(function () {
    Route::get('/public/quiz/{id}', [PublicQuizController::class, 'info']);
    Route::post('/public/quiz/{id}/start', [PublicQuizController::class, 'start']);
    Route::post('/public/quiz/{id}/submit', [PublicQuizController::class, 'submit']);
});

// The directory's vocabulary (subjects/grades/cities/modes), already localised
// via Accept-Language so neither frontend has to keep its own label copies.
Route::get('/public/taxonomy', [TaxonomyController::class, 'index']);

// Public teacher directory + profiles (owners can preview unpublished ones
// via their bearer token — resolved inside the controller).
Route::get('/public/posts', [PublicPostController::class, 'index']);
Route::get('/public/posts/{slug}', [PublicPostController::class, 'show']);
Route::get('/public/teachers', [PublicTeacherController::class, 'index']);
Route::get('/public/teachers/sitemap', [PublicTeacherController::class, 'sitemap']);
Route::get('/public/founding-spots', [PublicTeacherController::class, 'foundingSpots']);
Route::get('/public/teachers/{slug}', [PublicTeacherController::class, 'show']);
Route::get('/public/teachers/{slug}/avatar', [PublicTeacherController::class, 'avatar']);
// Question pictures, by content hash (the quiz is anonymous).
Route::get('/public/figures/{file}', [FigurePictureController::class, 'show'])->where('file', '[a-f0-9]{40}\.(jpg|png)');
Route::get('/public/teachers/{slug}/cv', [PublicTeacherController::class, 'cv']);
Route::get('/public/teachers/{slug}/certificates/{certificate}', [PublicTeacherController::class, 'certificateFile']);

// Contact reveal. Throttled because it is the one endpoint worth walking to
// harvest every teacher's phone number. 20/min per IP is generous for a human clicking "show number" and
// hostile to a scraper enumerating the directory.
Route::middleware('throttle:20,1')
    ->get('/public/teachers/{slug}/contact', [PublicTeacherController::class, 'contact']);

// Analytics beacon. Public: both sites relay page views here through their
// own /api/pulse route, which carries the shared secret so the forwarded IP
// and geo headers can be trusted. Keyed by that resolved IP, not the
// connection's — see AppServiceProvider::registerAnalyticsRateLimit.
Route::post('/analytics/collect', [AnalyticsCollectController::class, 'store'])
    ->middleware('throttle:analytics-collect');

// Public job board (token optional — adds the viewer's application state).
Route::get('/public/jobs', [PublicJobController::class, 'index']);
Route::get('/public/jobs/{id}', [PublicJobController::class, 'show']);

// Qurum invite preview (public — the /join/{code} landing page).
Route::get('/org-invites/{code}', [OrgInviteController::class, 'show']);

// Public qurum pages (/q/{slug}).
Route::get('/public/orgs/{slug}', [PublicOrgController::class, 'show']);
Route::get('/public/orgs/{slug}/logo', [PublicOrgController::class, 'logo']);

// Class join-code preview (public — shown on the student join form).
Route::get('/class-invites/{code}', [ClassInviteController::class, 'show']);

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    // Tight throttle: each send is a real outbound email through Resend.
    Route::post('/email/resend', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:3,60');
    Route::patch('/profile', [ProfileController::class, 'update']);
    // Re-authenticated and rate-limited: a guessed password must not get far.
    Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:5,10');
    Route::post('/impersonation/stop', [AdminUserContentController::class, 'stopImpersonation']);

    // Teacher features: exam generation, resources, credits, quiz management.
    Route::middleware('role:teacher')->group(function () {
        // Pictures for question figures: upload, search open-licensed images, import one.
        Route::post('/figures/pictures', [FigurePictureController::class, 'upload'])->middleware('throttle:30,1');
        Route::get('/figures/pictures/search', [FigurePictureController::class, 'search'])->middleware('throttle:30,1');
        Route::post('/figures/pictures/import', [FigurePictureController::class, 'import'])->middleware('throttle:30,1');
        Route::get('/teacher-profile', [TeacherProfileController::class, 'show']);
        Route::patch('/teacher-profile', [TeacherProfileController::class, 'update']);
        Route::post('/teacher-profile/avatar', [TeacherProfileController::class, 'storeAvatar']);
        Route::delete('/teacher-profile/avatar', [TeacherProfileController::class, 'destroyAvatar']);
        Route::post('/teacher-profile/cv', [TeacherProfileController::class, 'storeCv']);
        Route::delete('/teacher-profile/cv', [TeacherProfileController::class, 'destroyCv']);
        Route::post('/teacher-profile/certificates', [TeacherProfileController::class, 'storeCertificate']);
        Route::delete('/teacher-profile/certificates/{id}', [TeacherProfileController::class, 'destroyCertificate']);
        Route::post('/teacher-profile/experiences', [TeacherProfileController::class, 'storeExperience']);
        Route::patch('/teacher-profile/experiences/{id}', [TeacherProfileController::class, 'updateExperience']);
        Route::delete('/teacher-profile/experiences/{id}', [TeacherProfileController::class, 'destroyExperience']);

        Route::post('/premium/activate', [PremiumController::class, 'activate']);
        Route::get('/teacher/overview', [TeacherDashboardController::class, 'overview']);

        Route::get('/credits', [CreditController::class, 'index']);
        Route::get('/credits/packs', [CreditController::class, 'packs']);
        Route::post('/credits/purchase', [CreditController::class, 'purchase']);

        Route::get('/referrals', [ReferralController::class, 'show']);

        Route::get('/resources', [ResourceController::class, 'index']);
        Route::get('/resources/{id}/file', [ResourceController::class, 'file']);
        Route::post('/resources', [ResourceController::class, 'store']);
        Route::delete('/resources/{id}', [ResourceController::class, 'destroy']);
        Route::patch('/resources/{id}/share', [ResourceController::class, 'share']);

        Route::get('/materials', [MaterialController::class, 'index']);
        Route::post('/materials', [MaterialController::class, 'store']);
        Route::get('/materials/{id}', [MaterialController::class, 'show']);
        Route::patch('/materials/{id}', [MaterialController::class, 'update']);
        Route::delete('/materials/{id}', [MaterialController::class, 'destroy']);
        Route::patch('/materials/{id}/share', [MaterialController::class, 'share']);
        Route::patch('/materials/{id}/classes', [MaterialController::class, 'shareClasses']);
        Route::get('/materials/{id}/pdf', [MaterialController::class, 'pdf']);
        Route::get('/materials/{id}/docx', [MaterialController::class, 'docx']);

        Route::get('/curriculum/lookup', [CurriculumController::class, 'lookup']);

        Route::get('/question-sets', [QuestionSetController::class, 'index']);
        Route::post('/question-sets', [QuestionSetController::class, 'store']);
        // One sentence read into the new-exam form's fields, as the teacher types.
        Route::post('/question-sets/interpret', [QuestionSetController::class, 'interpret'])->middleware('throttle:30,1');
        Route::post('/transcribe', [TranscribeController::class, 'store'])->middleware('throttle:150,1'); // the piece being spoken is re-sent ~twice a second
        Route::get('/question-sets/{id}', [QuestionSetController::class, 'show']);
        Route::put('/question-sets/{id}', [QuestionSetController::class, 'update']);
        Route::post('/question-sets/{id}/retry', [QuestionSetController::class, 'retry']);
        Route::post('/question-sets/{id}/refine', [QuestionSetController::class, 'refine']);
        // Another parallel variant of a finished test, in the same group.
        Route::post('/question-sets/{id}/variant', [QuestionSetController::class, 'variant']);
        Route::post('/question-sets/{id}/undo-refine', [QuestionSetController::class, 'undoRefine']);
        Route::delete('/question-sets/{id}', [QuestionSetController::class, 'destroy']);
        // The question bank: every question the teacher made, reused by copying.
        Route::get('/question-bank', [QuestionBankController::class, 'index']);
        Route::get('/question-bank/facets', [QuestionBankController::class, 'facets']);
        Route::get('/question-bank/tests', [QuestionBankController::class, 'tests']);
        Route::post('/question-bank/new-set', [QuestionBankController::class, 'newSet']);
        Route::post('/question-sets/{id}/add-questions', [QuestionBankController::class, 'addTo']);

        Route::get('/question-sets/{id}/pdf/test', [PdfController::class, 'test']);
        Route::get('/question-sets/{id}/pdf/answers', [PdfController::class, 'answers']);

        Route::get('/question-sets/{id}/docx/test', [DocxController::class, 'test']);
        Route::get('/question-sets/{id}/docx/answers', [DocxController::class, 'answers']);

        Route::get('/groups/{group}/download/{format}', [GroupController::class, 'download']);

        Route::post('/groups/{group}/share', [QuizController::class, 'share']);
        // Photo check: students' written tests read and graded from photos.
        Route::get('/photo-checks', [PhotoCheckController::class, 'index']);
        Route::post('/photo-checks', [PhotoCheckController::class, 'store']);
        Route::get('/photo-checks/{id}', [PhotoCheckController::class, 'show']);
        Route::post('/photo-checks/{id}/papers', [PhotoCheckController::class, 'addPaper'])->middleware('throttle:60,1');
        Route::patch('/photo-checks/{id}/papers/{paper}', [PhotoCheckController::class, 'update']);
        Route::post('/photo-checks/{id}/papers/{paper}/retry', [PhotoCheckController::class, 'retry']);
        Route::delete('/photo-checks/{id}/papers/{paper}', [PhotoCheckController::class, 'destroyPaper']);
        Route::get('/photo-checks/{id}/papers/{paper}/pages/{page}', [PhotoCheckController::class, 'image']);
        Route::get('/quizzes', [QuizController::class, 'index']);
        Route::get('/quizzes/{id}', [QuizController::class, 'results']);
        Route::get('/quizzes/{id}/analysis', [QuizController::class, 'analysis']);
        Route::get('/quizzes/{id}/export', [QuizController::class, 'export']);
        Route::get('/quizzes/{quiz}/submissions/{submission}', [QuizController::class, 'submission']);
        Route::patch('/quizzes/{quiz}/submissions/{submission}', [QuizController::class, 'gradeSubmission']);
        Route::post('/quizzes/{quiz}/submissions/{submission}/ai-grade', [QuizController::class, 'retryAiGrading']);
        Route::delete('/quizzes/{quiz}/submissions/{submission}', [QuizController::class, 'destroySubmission']);
        Route::patch('/quizzes/{id}', [QuizController::class, 'update']);
        Route::delete('/quizzes/{id}', [QuizController::class, 'destroy']);

        Route::post('/jobs/{id}/apply', [JobApplicationController::class, 'store']);
        Route::get('/my-applications', [JobApplicationController::class, 'index']);
        Route::delete('/my-applications/{id}', [JobApplicationController::class, 'destroy']);

        Route::get('/roster', [RosterController::class, 'index']);
        Route::post('/roster', [RosterController::class, 'store']);
        Route::patch('/roster/{id}', [RosterController::class, 'update']);
        Route::delete('/roster/{id}', [RosterController::class, 'destroy']);

        Route::get('/classrooms', [ClassroomController::class, 'index']);
        Route::post('/classrooms', [ClassroomController::class, 'store']);
        Route::get('/classrooms/{id}', [ClassroomController::class, 'show']);
        Route::patch('/classrooms/{id}', [ClassroomController::class, 'update']);
        Route::delete('/classrooms/{id}', [ClassroomController::class, 'destroy']);
        Route::post('/classrooms/{id}/students', [ClassroomController::class, 'addStudent']);
        Route::delete('/classrooms/{id}/students/{rosterStudent}', [ClassroomController::class, 'removeStudent']);
        Route::post('/classrooms/{id}/code/regenerate', [ClassroomController::class, 'regenerateCode']);

        Route::get('/lessons', [LessonController::class, 'index']);
        Route::post('/lessons', [LessonController::class, 'store']);
        Route::patch('/lessons/{id}', [LessonController::class, 'update']);
        Route::delete('/lessons/{id}', [LessonController::class, 'destroy']);

        Route::post('/org-invites/{code}/join', [OrgInviteController::class, 'join']);
    });

    // Student features: dashboard with linked lessons + quiz history.
    Route::middleware('role:student')->group(function () {
        Route::get('/student/overview', [StudentController::class, 'overview']);
        Route::get('/student/lessons', [StudentController::class, 'lessons']);
        Route::get('/student/classes', [ClassInviteController::class, 'myClasses']);
        Route::post('/class-invites/{code}/join', [ClassInviteController::class, 'join']);
        Route::get('/student/assignments', [StudentController::class, 'assignments']);
        Route::get('/student/submissions/{id}', [StudentController::class, 'submission']);
        Route::get('/student/materials', [StudentController::class, 'materials']);
        Route::get('/student/materials/{id}', [StudentController::class, 'material']);
    });

    // Qurum (organization) space. Access is gated by MEMBERSHIP inside the
    // controllers (staff owners + promoted teacher org-admins manage; plain
    // teacher members view) — not by user role.
    Route::get('/org', [OrganizationController::class, 'index']);
    Route::get('/org/{id}', [OrganizationController::class, 'show']);
    Route::patch('/org/{id}', [OrganizationController::class, 'update']);
    Route::get('/org/{id}/overview', [OrganizationController::class, 'overview']);
    Route::get('/org/{id}/members', [OrganizationController::class, 'members']);
    Route::post('/org/{id}/members', [OrganizationController::class, 'addMember']);
    Route::patch('/org/{id}/members/{user}', [OrganizationController::class, 'updateMember']);
    Route::delete('/org/{id}/members/{user}', [OrganizationController::class, 'removeMember']);
    Route::delete('/org/{id}/membership', [OrganizationController::class, 'leave']);
    Route::post('/org/{id}/invite/regenerate', [OrganizationController::class, 'regenerateInvite']);
    Route::post('/org/{id}/logo', [OrganizationController::class, 'storeLogo']);
    Route::delete('/org/{id}/logo', [OrganizationController::class, 'destroyLogo']);
    Route::get('/org/{id}/library', [OrganizationController::class, 'library']);
    Route::get('/org/{id}/library/materials/{material}', [OrganizationController::class, 'libraryMaterial']);

    Route::get('/org/{organization}/jobs', [JobPostController::class, 'index']);
    Route::post('/org/{organization}/jobs', [JobPostController::class, 'store']);
    Route::patch('/org/{organization}/jobs/{id}', [JobPostController::class, 'update']);
    Route::delete('/org/{organization}/jobs/{id}', [JobPostController::class, 'destroy']);
    Route::get('/org/{organization}/jobs/{id}/applications', [JobPostController::class, 'applications']);
    Route::patch('/org/{organization}/jobs/{id}/applications/{application}', [JobPostController::class, 'updateApplication']);

    // Admin-only (enforced inside AdminController::ensureAdmin).
    Route::prefix('admin')->group(function () {
        Route::get('/stats', [AdminController::class, 'stats']);
        Route::get('/overview', [AdminController::class, 'overview']);
        Route::get('/revenue', [AdminController::class, 'revenue']);
        Route::get('/analytics', [AdminAnalyticsController::class, 'index']);
        Route::get('/analytics/breakdown', [AdminAnalyticsController::class, 'breakdown']);
        Route::get('/analytics/utm-visits', [AdminAnalyticsController::class, 'utmVisits']);
        Route::get('/users/{id}/content', [AdminUserContentController::class, 'content']);
        Route::patch('/users/{id}/teacher-profile', [AdminUserContentController::class, 'updateTeacherProfile']);
        Route::post('/users/{id}/impersonate', [AdminUserContentController::class, 'impersonate']);
        Route::get('/exams', [AdminController::class, 'exams']);
        Route::get('/exams/{id}', [AdminController::class, 'exam']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::get('/users/{id}', [AdminController::class, 'showUser']);
        Route::patch('/users/{id}', [AdminController::class, 'updateUser']);
        Route::delete('/users/{id}', [AdminController::class, 'destroyUser']);
        Route::patch('/users/{id}/active', [AdminController::class, 'setUserActive']);
        Route::get('/jobs', [AdminController::class, 'jobs']);
        Route::delete('/jobs/{id}', [AdminController::class, 'destroyJob']);
        Route::get('/orgs', [AdminController::class, 'orgs']);
        Route::post('/orgs/{id}/plan', [AdminController::class, 'activateOrgPlan']);
        Route::delete('/orgs/{id}', [AdminController::class, 'destroyOrg']);
        Route::get('/posts', [AdminPostController::class, 'index']);
        Route::post('/posts', [AdminPostController::class, 'store']);
        Route::get('/posts/{id}', [AdminPostController::class, 'show']);
        Route::patch('/posts/{id}', [AdminPostController::class, 'update']);
        Route::delete('/posts/{id}', [AdminPostController::class, 'destroy']);
        Route::get('/resources', [AdminController::class, 'resources']);
        Route::post('/resources', [AdminController::class, 'storeResource']);
        Route::delete('/resources/{id}', [AdminController::class, 'destroyResource']);
    });
});
