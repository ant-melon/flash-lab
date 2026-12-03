<?php

use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\EbookController;
use App\Http\Controllers\Api\ProgressController;
use Illuminate\Support\Facades\Route;

/**
 * 阶段1 API：统一 /api/v1 前缀。
 * 所有接口故意保留缺陷，作为压测基线；修复点见各控制器注释。
 */
Route::prefix('v1')->group(function () {
    Route::get('/courses', [CourseController::class, 'index']);
    Route::get('/courses/{id}', [CourseController::class, 'show'])->whereNumber('id');
    Route::get('/ebooks/{id}', [EbookController::class, 'show'])->whereNumber('id');
    Route::post('/progress', [ProgressController::class, 'store']);
    Route::get('/progress/{userId}/{courseId}', [ProgressController::class, 'show'])
        ->whereNumber(['userId', 'courseId']);
});

Route::get('/health', function () {
    return response()->json(['status' => 'ok', 'stage' => 1]);
});
