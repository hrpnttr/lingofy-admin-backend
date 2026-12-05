<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AdminDataController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\ClassMaterialUploadController;
use App\Http\Controllers\Api\ClassSessionController;
use App\Http\Controllers\Api\MaterialStorageController;
use App\Http\Controllers\Api\StaffController;
use Illuminate\Support\Facades\Route;

Route::post('/admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/admin/forgot-password', [AdminAuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/admin/reset-password', [AdminAuthController::class, 'resetPassword'])->middleware('throttle:5,1');

Route::middleware('tenant.admin')->prefix('admin')->group(function () {
    Route::get('/me', [AdminAuthController::class, 'me']);
    Route::post('/logout', [AdminAuthController::class, 'logout']);
    Route::get('/class-sessions', [ClassSessionController::class, 'index']);
    Route::patch('/class-sessions/{sessionId}/status', [ClassSessionController::class, 'updateStatus'])->whereNumber('sessionId');
    Route::get('/class-sessions/{sessionId}/attendance', [AttendanceController::class, 'show'])->whereNumber('sessionId');
    Route::post('/class-sessions/{sessionId}/attendance', [AttendanceController::class, 'store'])->whereNumber('sessionId');
    Route::patch('/session-excuses/{excuseId}/review', [AttendanceController::class, 'reviewExcuse'])->whereNumber('excuseId');

    Route::middleware('tenant.role:owner,admin')->group(function () {
        Route::get('/dashboard', [AdminDataController::class, 'dashboard']);
        Route::get('/students', [AdminDataController::class, 'students']);
        Route::get('/progress-reviews', [AdminDataController::class, 'progressReviews']);
        Route::post('/students', [AdminDataController::class, 'createStudent']);
        Route::get('/students/{studentId}/enrollments', [AdminDataController::class, 'studentEnrollments'])->whereNumber('studentId');
        Route::post('/students/{studentId}/enrollments', [AdminDataController::class, 'enrollStudent'])->whereNumber('studentId');
        Route::patch('/students/{studentId}/status', [AdminDataController::class, 'updateStudentStatus'])->whereNumber('studentId');
        Route::get('/courses', [AdminDataController::class, 'courses']);
        Route::post('/courses', [AdminDataController::class, 'createCourse']);
        Route::patch('/courses/{courseId}', [AdminDataController::class, 'updateCourse']);
        Route::get('/classes', [AdminDataController::class, 'classes']);
        Route::get('/quizzes', [AdminDataController::class, 'quizzes']);
        Route::patch('/quizzes/{quizId}', [AdminDataController::class, 'updateQuiz']);
        Route::get('/placement-tests', [AdminDataController::class, 'placementTests']);
        Route::post('/placement-tests', [AdminDataController::class, 'createPlacementTest']);
        Route::get('/placement-tests/{placementTestId}', [AdminDataController::class, 'placementTest'])->whereNumber('placementTestId');
        Route::put('/placement-tests/{placementTestId}', [AdminDataController::class, 'updatePlacementTest'])->whereNumber('placementTestId');
        Route::post('/classes', [AdminDataController::class, 'createClass']);
        Route::get('/classes/{classId}/content', [AdminDataController::class, 'classContent']);
        Route::post('/classes/{classId}/material-uploads', [ClassMaterialUploadController::class, 'store'])->whereNumber('classId')->middleware('throttle:30,1');
        Route::get('/material-storage', [MaterialStorageController::class, 'index']);
        Route::patch('/classes/{classId}', [AdminDataController::class, 'updateClass']);
        Route::put('/classes/{classId}/quiz', [AdminDataController::class, 'saveClassQuiz']);
        Route::get('/response-types', [AdminDataController::class, 'responseTypes']);
        Route::post('/response-types', [AdminDataController::class, 'createResponseType']);
        Route::patch('/response-types/{responseTypeId}', [AdminDataController::class, 'updateResponseType']);
        Route::patch('/quiz-results/{resultId}/grades', [AdminDataController::class, 'gradeQuizResult']);
        Route::patch('/quiz-results/{resultId}/reopen', [AdminDataController::class, 'reopenQuizResult'])->whereNumber('resultId');
        Route::get('/staff', [StaffController::class, 'index']);
        Route::post('/staff', [StaffController::class, 'store']);
        Route::patch('/staff/{staffId}', [StaffController::class, 'update'])->whereNumber('staffId');
        Route::get('/class-sessions/options', [ClassSessionController::class, 'options']);
        Route::post('/class-sessions', [ClassSessionController::class, 'store']);
        Route::put('/class-sessions/{sessionId}', [ClassSessionController::class, 'update'])->whereNumber('sessionId');
    });
});
