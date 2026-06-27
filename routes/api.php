<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\PdfController;
use App\Http\Controllers\Api\QuestionSetController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/credits', [CreditController::class, 'index']);

    Route::get('/question-sets', [QuestionSetController::class, 'index']);
    Route::post('/question-sets', [QuestionSetController::class, 'store']);
    Route::get('/question-sets/{id}', [QuestionSetController::class, 'show']);
    Route::put('/question-sets/{id}', [QuestionSetController::class, 'update']);
    Route::delete('/question-sets/{id}', [QuestionSetController::class, 'destroy']);

    Route::get('/question-sets/{id}/pdf/test', [PdfController::class, 'test']);
    Route::get('/question-sets/{id}/pdf/answers', [PdfController::class, 'answers']);
});
