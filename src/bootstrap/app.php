<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\ApiRateLimit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 入口限流中间件别名；层级由路由显式传入（read / write）
        $middleware->alias(['api.throttle' => ApiRateLimit::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * 统一 API 异常响应（阶段2 技术债 D3 的修复）。
         *
         * 只在 API 请求上生效，web 路由保留框架默认的 HTML 错误页 ——
         * 否则用户在浏览器里看到一坨裸 JSON，体验反而更差。
         *
         * 渲染逻辑集中在 ApiExceptionRenderer，这里只做「要不要接管」的判断，
         * 保持 bootstrap 文件足够薄，便于一眼看出全局行为。
         */
        $exceptions->render(function (Throwable $e, $request) {
            $renderer = new ApiExceptionRenderer;

            if (! $renderer->shouldRender($request)) {
                return null; // 交回框架默认处理
            }

            return $renderer->render($e, $request);
        });
    })->create();
