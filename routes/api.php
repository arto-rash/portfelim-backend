<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\DocxController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\JobApplicationController;
use App\Http\Controllers\Api\JobPostController;
use App\Http\Controllers\Api\LessonController;
use App\Http\Controllers\Api\PdfController;
use App\Http\Controllers\Api\PremiumController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PublicJobController;
use App\Http\Controllers\Api\PublicQuizController;
use App\Http\Controllers\Api\PublicTeacherController;
use App\Http\Controllers\Api\QuestionSetController;
use App\Http\Controllers\Api\QuizController;
use App\Http\Controllers\Api\ResourceController;
use App\Http\Controllers\Api\RosterController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\TeacherDashboardController;
use App\Http\Controllers\Api\TeacherProfileController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Public student quiz (no auth — students have no account). The id identifies
// the quiz; a password (verified in the controller) gates entry.
Route::get('/public/quiz/{id}', [PublicQuizController::class, 'info']);
Route::post('/public/quiz/{id}/start', [PublicQuizController::class, 'start']);
Route::post('/public/quiz/{id}/submit', [PublicQuizController::class, 'submit']);

// Public teacher directory + profiles (owners can preview unpublished ones
// via their bearer token — resolved inside the controller).
Route::get('/public/teachers', [PublicTeacherController::class, 'index']);
Route::get('/public/teachers/{slug}', [PublicTeacherController::class, 'show']);
Route::get('/public/teachers/{slug}/avatar', [PublicTeacherController::class, 'avatar']);
Route::get('/public/teachers/{slug}/cv', [PublicTeacherController::class, 'cv']);
Route::get('/public/teachers/{slug}/certificates/{certificate}', [PublicTeacherController::class, 'certificateFile']);

// Public job board (token optional — adds the viewer's application state).
Route::get('/public/jobs', [PublicJobController::class, 'index']);
Route::get('/public/jobs/{id}', [PublicJobController::class, 'show']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::patch('/profile', [ProfileController::class, 'update']);

    // Teacher features: exam generation, resources, credits, quiz management.
    Route::middleware('role:teacher')->group(function () {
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

        Route::get('/resources', [ResourceController::class, 'index']);
        Route::post('/resources', [ResourceController::class, 'store']);
        Route::delete('/resources/{id}', [ResourceController::class, 'destroy']);

        Route::get('/question-sets', [QuestionSetController::class, 'index']);
        Route::post('/question-sets', [QuestionSetController::class, 'store']);
        Route::get('/question-sets/{id}', [QuestionSetController::class, 'show']);
        Route::put('/question-sets/{id}', [QuestionSetController::class, 'update']);
        Route::delete('/question-sets/{id}', [QuestionSetController::class, 'destroy']);

        Route::get('/question-sets/{id}/pdf/test', [PdfController::class, 'test']);
        Route::get('/question-sets/{id}/pdf/answers', [PdfController::class, 'answers']);

        Route::get('/question-sets/{id}/docx/test', [DocxController::class, 'test']);
        Route::get('/question-sets/{id}/docx/answers', [DocxController::class, 'answers']);

        Route::get('/groups/{group}/download/{format}', [GroupController::class, 'download']);

        Route::post('/groups/{group}/share', [QuizController::class, 'share']);
        Route::get('/quizzes', [QuizController::class, 'index']);
        Route::get('/quizzes/{id}', [QuizController::class, 'results']);
        Route::get('/quizzes/{quiz}/submissions/{submission}', [QuizController::class, 'submission']);
        Route::patch('/quizzes/{quiz}/submissions/{submission}', [QuizController::class, 'gradeSubmission']);
        Route::patch('/quizzes/{id}', [QuizController::class, 'update']);
        Route::delete('/quizzes/{id}', [QuizController::class, 'destroy']);

        Route::post('/jobs/{id}/apply', [JobApplicationController::class, 'store']);
        Route::get('/my-applications', [JobApplicationController::class, 'index']);
        Route::delete('/my-applications/{id}', [JobApplicationController::class, 'destroy']);

        Route::get('/roster', [RosterController::class, 'index']);
        Route::post('/roster', [RosterController::class, 'store']);
        Route::patch('/roster/{id}', [RosterController::class, 'update']);
        Route::delete('/roster/{id}', [RosterController::class, 'destroy']);

        Route::get('/lessons', [LessonController::class, 'index']);
        Route::post('/lessons', [LessonController::class, 'store']);
        Route::patch('/lessons/{id}', [LessonController::class, 'update']);
        Route::delete('/lessons/{id}', [LessonController::class, 'destroy']);
    });

    // Student features: dashboard with linked lessons + quiz history.
    Route::middleware('role:student')->group(function () {
        Route::get('/student/overview', [StudentController::class, 'overview']);
        Route::get('/student/lessons', [StudentController::class, 'lessons']);
    });

    // Hirer features: job posts + applicant review.
    Route::middleware('role:hirer')->group(function () {
        Route::get('/my-jobs', [JobPostController::class, 'index']);
        Route::post('/my-jobs', [JobPostController::class, 'store']);
        Route::patch('/my-jobs/{id}', [JobPostController::class, 'update']);
        Route::delete('/my-jobs/{id}', [JobPostController::class, 'destroy']);
        Route::get('/my-jobs/{id}/applications', [JobPostController::class, 'applications']);
        Route::patch('/my-jobs/{id}/applications/{application}', [JobPostController::class, 'updateApplication']);
    });

    // Admin-only (enforced inside AdminController::ensureAdmin).
    Route::prefix('admin')->group(function () {
        Route::get('/stats', [AdminController::class, 'stats']);
        Route::get('/overview', [AdminController::class, 'overview']);
        Route::get('/revenue', [AdminController::class, 'revenue']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::delete('/users/{id}', [AdminController::class, 'destroyUser']);
        Route::get('/jobs', [AdminController::class, 'jobs']);
        Route::delete('/jobs/{id}', [AdminController::class, 'destroyJob']);
        Route::get('/resources', [AdminController::class, 'resources']);
        Route::post('/resources', [AdminController::class, 'storeResource']);
        Route::delete('/resources/{id}', [AdminController::class, 'destroyResource']);
    });
});
