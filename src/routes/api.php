<?php

use App\Http\Controllers\Api\BarrageController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\EbookController;
use App\Http\Controllers\Api\EnrollmentController;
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

    /*
     * 电子书下载：signed 中间件校验 HMAC 签名与 expires 参数。
     * 这个路由只能由 EbookController::show() 生成的签名 URL 访问，
     * 手写 /api/v1/ebooks/1/download 会因为没有 signature 而返回 403。
     */
    Route::get('/ebooks/{id}/download', [EbookController::class, 'download'])
        ->whereNumber('id')
        ->middleware('signed')
        ->name('ebooks.download');

    Route::post('/progress', [ProgressController::class, 'store']);
    Route::get('/progress/{userId}/{courseId}', [ProgressController::class, 'show'])
        ->whereNumber(['userId', 'courseId']);

    /*
     * 选课（阶段3 · 抢课原子性）。
     *
     * 重复选课返回 409 ENROLLMENT_ALREADY_EXISTS，不是 200 也不是 500 ——
     * 「已经选过」是一个明确的业务结果，客户端要能区分它和「刚选成功」。
     */
    Route::post('/enrollments', [EnrollmentController::class, 'store']);

    /*
     * 直播弹幕（阶段3 · ③ 实时消息）。
     *
     * 发送走 HTTP（这条路由），接收走 Reverb 的 WebSocket 私有频道
     * private-live-room.{roomId}（见 routes/channels.php）。
     *
     * 为什么发送不直接用 WebSocket 双向通道：
     *   1. 鉴权、限流、内容校验这些逻辑在 HTTP 层已经有成熟的关键字
     *      （中间件、RateLimiter、validate），搬到 WS 里要全部手写；
     *   2. HTTP 请求天然有明确的「受理/拒绝」结果，客户端能据 202/403/429
     *      准确提示用户；WS 里发出去就没有回执了；
     *   3. Reverb 的客户端→服务端消息默认不做持久化，HTTP 接口可以顺手
     *      加审计日志。
     *
     * 身份来自 X-User-Id 请求头（见 AppServiceProvider::registerHeaderTokenGuard）。
     * 没有该头时返回 401 UNAUTHENTICATED。
     */
    Route::post('/live-rooms/{roomId}/barrages', [BarrageController::class, 'store'])
        ->whereNumber('roomId');
});

Route::get('/health', function () {
    return response()->json(['status' => 'ok', 'stage' => 1]);
});
