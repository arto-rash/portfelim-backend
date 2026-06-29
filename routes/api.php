<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\DocxController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\PdfController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PublicQuizController;
use App\Http\Controllers\Api\QuestionSetController;
use App\Http\Controllers\Api\QuizController;
use App\Http\Controllers\Api\ResourceController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Public student quiz (no auth — students have no account). The id identifies
// the quiz; a password (verified in the controller) gates entry.
Route::get('/public/quiz/{id}', [PublicQuizController::class, 'info']);
Route::post('/public/quiz/{id}/start', [PublicQuizController::class, 'start']);
Route::post('/public/quiz/{id}/submit', [PublicQuizController::class, 'submit']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::patch('/profile', [ProfileController::class, 'update']);

    Route::get('/credits', [CreditController::class, 'index']);
    Route::post('/credits/topup', [CreditController::class, 'topup']);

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

    // Admin-only (enforced inside AdminController::ensureAdmin).
    Route::prefix('admin')->group(function () {
        Route::get('/stats', [AdminController::class, 'stats']);
        Route::get('/resources', [AdminController::class, 'resources']);
        Route::post('/resources', [AdminController::class, 'storeResource']);
        Route::delete('/resources/{id}', [AdminController::class, 'destroyResource']);
    });
});
