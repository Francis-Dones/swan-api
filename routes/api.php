<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\API\InspectionImageController;
use App\Http\Controllers\TbExamController;
use App\Http\Controllers\DrillQuestionController;

// Test route
Route::get('/test', function () {
    return response()->json(['status' => 'success', 'message' => 'API is working!']);
});

// Public routes
Route::post('/register', [LoginController::class, 'register']);
Route::post('/login', [LoginController::class, 'login']);

Route::prefix('drill-questions')->group(function () {

    Route::get('/', [DrillQuestionController::class, 'index']);

    Route::get('/{id}', [DrillQuestionController::class, 'show']);

    Route::post('/', [DrillQuestionController::class, 'store']);

    Route::put('/{id}', [DrillQuestionController::class, 'update']);

    Route::delete('/{id}', [DrillQuestionController::class, 'destroy']);

});

// Protected routes (Sanctum)
// Add these routes to your api.php file
Route::middleware('auth:sanctum')->group(function () {
    // User update routes
    Route::put('/user/username', [LoginController::class, 'updateUsername']);
    Route::put('/user/password', [LoginController::class, 'updatePassword']);
    Route::put('/user', [LoginController::class, 'updateUser']);

    // Admin route for updating any user by ID
    Route::put('/admin/users/{id}', [LoginController::class, 'updateUserById']);
});

// routes/api.php
Route::prefix('inspection-images')->group(function () {
    // Existing routes
    Route::post('/upload', [InspectionImageController::class, 'storeBase64Image']);
    Route::post('/upload-group', [InspectionImageController::class, 'uploadGroupImages']);
    Route::get('/vessel/{vesselId}', [InspectionImageController::class, 'getByVessel']);
    Route::get('/{id}', [InspectionImageController::class, 'getImage']);
    Route::delete('/{id}', [InspectionImageController::class, 'deleteImage']);

    // New routes for handling no/existing uploads
    Route::get('/check/{inspectionId}', [InspectionImageController::class, 'hasImages']);
    Route::get('/inspection/{inspectionId}', [InspectionImageController::class, 'getByInspection']);
    Route::delete('/inspection/{inspectionId}', [InspectionImageController::class, 'deleteByInspection']);
});

Route::prefix('exams')->group(function () {
    Route::get('/', [TbExamController::class, 'index']);
    Route::post('/', [TbExamController::class, 'store']);
    Route::get('/{id}', [TbExamController::class, 'show']);
    Route::put('/{id}', [TbExamController::class, 'update']);
    Route::delete('/{id}', [TbExamController::class, 'destroy']);

    // Custom routes
    Route::get('/vessel/{vesselName}', [TbExamController::class, 'getByVessel']);
    Route::get('/person/{personName}', [TbExamController::class, 'getByPersonInCharge']);
    Route::post('/date-range', [TbExamController::class, 'getByDateRange']);
});
