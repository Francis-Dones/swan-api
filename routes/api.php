<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\API\DrillSubmissionController;
use App\Http\Controllers\API\ExamReviewController;
use App\Http\Controllers\API\InspectionImageController;
use App\Http\Controllers\API\ModuleSettingController;
use App\Http\Controllers\API\VesselController;
use App\Http\Controllers\API\ViqController;
use App\Http\Controllers\TbExamController;
use App\Http\Controllers\DrillQuestionController;

/*
|--------------------------------------------------------------------------
| Public routes
|--------------------------------------------------------------------------
| Everything else lives in the auth:sanctum group below. Both clients (the
| Flutter app and the portal) already send a bearer token.
*/

Route::get('/test', function () {
    return response()->json(['status' => 'success', 'message' => 'API is working!']);
});

Route::post('/register', [LoginController::class, 'register'])->middleware('throttle:5,1');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');

/*
|--------------------------------------------------------------------------
| Protected routes (Sanctum)
|--------------------------------------------------------------------------
*/

// throttle:120,1 -- a generous per-authenticated-caller ceiling (120 req/min).
// The 273-question questionnaire save is a single POST /viq/answers, so it is
// nowhere near this limit; the tighter throttle:30,1 on the upload endpoints
// below is what guards the heavy base64 paths.
Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {

    // ---- Session / account ------------------------------------------------
    Route::get('/user', [LoginController::class, 'getUser']);
    Route::post('/logout', [LoginController::class, 'logout']);
    Route::put('/user/username', [LoginController::class, 'updateUsername']);
    Route::put('/user/password', [LoginController::class, 'updatePassword']);
    Route::put('/user', [LoginController::class, 'updateUser']);

    // Admin route for updating any user by ID
    Route::put('/admin/users/{id}', [LoginController::class, 'updateUserById']);

    // ---- Vessel -----------------------------------------------------------
    Route::get('/vessel/current', [VesselController::class, 'current']);

    // ---- Per-vessel module on/off switches ---------------------------------
    // Developer only: GET /all and POST (a shore/admin account is refused
    // here too). Crew may only GET their own vessel.
    Route::prefix('module-settings')->group(function () {
        // Literal, so it must precede the bare '/' the same way the other
        // prefixed groups above put their literal routes first.
        Route::get('/all', [ModuleSettingController::class, 'all']);
        Route::get('/', [ModuleSettingController::class, 'index']);
        Route::post('/', [ModuleSettingController::class, 'store']);
    });

    // ---- VIQ questionnaire (shared per vessel) ----------------------------
    Route::prefix('viq')->group(function () {
        Route::get('/questions', [ViqController::class, 'questions']);
        Route::get('/answers', [ViqController::class, 'answers']);
        Route::post('/answers', [ViqController::class, 'storeAnswers']);
        Route::get('/status', [ViqController::class, 'status']);
        // Heavier path (creates one tb_exam per PIC) -- tighter ceiling.
        Route::post('/upload', [ViqController::class, 'upload'])->middleware('throttle:30,1');
    });

    // ---- Exams ------------------------------------------------------------
    Route::prefix('exams')->group(function () {
        Route::get('/', [TbExamController::class, 'index']);
        Route::post('/', [TbExamController::class, 'store']);

        // ORDER MATTERS. `/exams/{id}` matches any single segment, so these
        // literal routes have to be declared first or 'status' and 'batch'
        // would be swallowed as exam ids.
        Route::get('/status', [ExamReviewController::class, 'vesselStatus']);
        // Literal, so it must precede /exams/{id} or 'vessels' is read as an id.
        Route::get('/vessels', [TbExamController::class, 'vessels']);
        Route::post('/batch/{batchId}/review', [ExamReviewController::class, 'reviewBatch']);
        Route::post('/{id}/review', [ExamReviewController::class, 'review']);

        Route::get('/{id}', [TbExamController::class, 'show']);
        Route::put('/{id}', [TbExamController::class, 'update']);
        Route::delete('/{id}', [TbExamController::class, 'destroy']);

        // Custom routes
        Route::get('/vessel/{vesselName}', [TbExamController::class, 'getByVessel']);
        Route::get('/person/{personName}', [TbExamController::class, 'getByPersonInCharge']);
        Route::post('/date-range', [TbExamController::class, 'getByDateRange']);
    });

    // ---- Inspection images ------------------------------------------------
    Route::prefix('inspection-images')->group(function () {
        // Base64 blob uploads -- tighter ceiling than the group default.
        Route::post('/upload', [InspectionImageController::class, 'storeBase64Image'])->middleware('throttle:30,1');
        Route::post('/upload-group', [InspectionImageController::class, 'uploadGroupImages'])->middleware('throttle:30,1');

        // List images the caller may see (shore = all, crew = own), optional ?vessel_name= filter.
        // Declared before /{id} so the literal segments are not parsed as an id.
        Route::get('/', [InspectionImageController::class, 'index']);
        Route::get('/vessels', [InspectionImageController::class, 'vesselNames']);
        Route::get('/vessel/{vesselId}', [InspectionImageController::class, 'getByVessel']);

        // The only endpoint that returns the base64 blob.
        Route::get('/{id}', [InspectionImageController::class, 'getImage']);
        Route::delete('/{id}', [InspectionImageController::class, 'deleteImage']);

        Route::get('/check/{inspectionId}', [InspectionImageController::class, 'hasImages']);
        Route::get('/inspection/{inspectionId}', [InspectionImageController::class, 'getByInspection']);
        Route::delete('/inspection/{inspectionId}', [InspectionImageController::class, 'deleteByInspection']);
    });

    // ---- Drill questions --------------------------------------------------
    Route::prefix('drill-questions')->group(function () {
        Route::get('/', [DrillQuestionController::class, 'index']);
        Route::get('/{id}', [DrillQuestionController::class, 'show']);
        Route::post('/', [DrillQuestionController::class, 'store']);
        Route::put('/{id}', [DrillQuestionController::class, 'update']);
        Route::delete('/{id}', [DrillQuestionController::class, 'destroy']);
    });

    // ---- SIRE Readiness Drill submissions ----------------------------------
    // Results only -- the rank-based practice quiz's question bank is
    // bundled client-side (app + portal) and never touches the API.
    Route::prefix('drill-submissions')->group(function () {
        Route::get('/', [DrillSubmissionController::class, 'index']);
        Route::post('/', [DrillSubmissionController::class, 'store']);
        // Literal routes above are declared first so /{id} does not swallow them.
        Route::get('/{id}', [DrillSubmissionController::class, 'show']);
    });

});
