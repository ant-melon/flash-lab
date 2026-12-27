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
/*
 * 按读写分层挂入口限流（限流专题）：
 *   read  = 课程/电子书读接口，桶大、补充快；
 *   write = 会触达 MySQL / 队列 / Reverb 的写接口，额度更紧。
 * 两组都带 /v1 前缀，但分别挂不同层级的中间件，避免叠加双计。
 * /health 在组外，不受限流影响（基础设施探针必须永远可达）。
 */
Route::prefix('v1')->middleware('api.throttle:read')->group(function () {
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

});

Route::prefix('v1')->middleware('api.throttle:write')->group(function () {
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

/*
 * 健康检查。
 *
 * 放在 v1 前缀之外是刻意的：它描述的是「这个服务活着吗」，
 * 属于基础设施探针，不随 API 版本演进 —— 容器 healthcheck、
 * 负载均衡器探活都打这个地址，若挂在 v1 下，将来出 v2 时
 * 探针配置要跟着改一遍。
 *
 * stage 字段：反映当前所处的演进阶段，供人肉确认部署版本。
 * 阶段4 已上线 Octane + FrankenPHP，故为 4。
 * 注意它不由代码逻辑驱动，纯标注 —— 升级阶段时记得同步这一行。
 */
Route::get('/health', function () {
    return response()->json(['status' => 'ok', 'stage' => 4]);
});
