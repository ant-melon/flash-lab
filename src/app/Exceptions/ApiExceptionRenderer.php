<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * 统一异常 → JSON 响应渲染器。
 *
 * 解决的问题：
 *   阶段1/2 的控制器各自 return response()->json(['message'=>...], 404)，
 *   而非预期异常（如 DB 断连、签名校验失败、路由 404）走框架默认渲染，
 *   对 API 请求会返回 HTML 错误页或带堆栈的 JSON，前端无法统一处理。
 *
 * 设计要点：
 *   1. 【只影响 API】通过 $request->is('api/*') 判定，web 路由保持框架默认行为，
 *      否则浏览器访问出错时会看到裸 JSON 而不是友好的错误页。
 *   2. 【不泄漏内部细节】500 一律返回通用文案，堆栈只进日志。
 *      这是安全底线：APP_DEBUG=true 时框架默认会把 SQL、路径、环境变量
 *      全打进响应，一旦误上线就是重大泄露。
 *   3. 【request_id 贯穿】每个响应带 request_id，日志里也记同一个值，
 *      用户报障时凭这个 id 就能定位到完整链路。
 *   4. 【错误码机器可读】业务异常用 BusinessException 的 code；
 *      框架异常映射到 ErrorCode 里的通用码，前端只需认这一套。
 */
final class ApiExceptionRenderer
{
    /**
     * 把任意异常渲染成统一的 JSON 响应。
     */
    public function render(Throwable $e, Request $request): JsonResponse
    {
        $requestId = $this->requestId($request);

        // ── 分支 1：业务异常，信息最完整，直接按异常自带的码返回 ──
        if ($e instanceof BusinessException) {
            return $this->respond(
                $e->errorCode(),
                $e->getMessage(),
                $e->statusCode(),
                $requestId,
                $e->context(),
            );
        }

        // ── 分支 2：参数校验失败，要把字段级错误带出去 ──
        // Laravel 的 ValidationException 已经带了 errors()，前端表单需要它。
        if ($e instanceof ValidationException) {
            return $this->respond(
                ErrorCode::VALIDATION_FAILED,
                $e->getMessage(),
                422,
                $requestId,
                ['errors' => $e->errors()],
                includeContextInResponse: true, // 字段错误必须给前端
            );
        }

        // ── 分支 3：模型/路由找不到 ──
        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return $this->respond(
                ErrorCode::NOT_FOUND,
                '请求的资源不存在',
                404,
                $requestId,
                ['exception' => $e::class],
            );
        }

        // ── 分支 4：未认证 / 无权限 ──
        if ($e instanceof AuthenticationException) {
            return $this->respond(ErrorCode::UNAUTHENTICATED, '未认证', 401, $requestId);
        }

        if ($e instanceof AccessDeniedHttpException) {
            return $this->respond(ErrorCode::FORBIDDEN, '无权访问', 403, $requestId);
        }

        // ── 分支 5：其他带状态码的 HttpException（如 405、429）──
        // 保留原状态码，但错误码统一归到 HTTP_<code>，避免前端要为每个码写分支。
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return $this->respond(
                'HTTP_'.$status,
                $e->getMessage() !== '' ? $e->getMessage() : '请求无法完成',
                $status,
                $requestId,
            );
        }

        // ── 分支 6：兜底 500 ──
        // 关键：绝不把 $e->getMessage() 返回给客户端。
        // 生产环境里 message 可能包含 SQL 片段、文件路径、甚至连接串。
        return $this->respond(
            ErrorCode::INTERNAL_ERROR,
            '服务器内部错误',
            500,
            $requestId,
            ['exception' => $e::class, 'message' => $e->getMessage()],
            includeContextInResponse: false,
        );
    }

    /**
     * 判断这个请求是否该走 API 渲染。
     *
     * 同时看两个条件，任一成立即视为 API：
     *   1. 路径以 api/ 开头 —— 我们自己的路由约定；
     *   2. 客户端显式声明 Accept: application/json —— 容错，
     *      便于以后把 API 挂到别的前缀下。
     */
    public function shouldRender(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    /**
     * 取请求 ID：优先用上游（网关/nginx）注入的，没有就生成一个。
     *
     * 为什么优先用上游的：分布式链路里，nginx 已经生成的 id 才是
     * 贯穿全链路的那个，app 自己再生成一个就断链了。
     */
    private function requestId(Request $request): string
    {
        $existing = $request->header('X-Request-Id');

        return $existing !== null && $existing !== ''
            ? $existing
            : (string) str()->uuid();
    }

    /**
     * 统一构造响应体。
     *
     * 响应结构固定为：
     *   {
     *     "error": { "code": "...", "message": "..." },
     *     "request_id": "..."
     *   }
     *
     * 校验错误额外带 error.details.errors，供表单逐字段展示。
     *
     * @param array<string,mixed> $logContext 只进日志的上下文
     */
    private function respond(
        string $code,
        string $message,
        int $status,
        string $requestId,
        array $logContext = [],
        bool $includeContextInResponse = false,
    ): JsonResponse {
        $error = ['code' => $code, 'message' => $message];

        if ($includeContextInResponse && $logContext !== []) {
            $error['details'] = $logContext;
        }

        // 结构化日志：一条异常一行，字段固定，便于 ELK / Loki 检索。
        // 注意这里用 warning 而非 error：4xx 是客户端问题，不该触发告警；
        // 只有 5xx 才升级为 error 级别。
        $logPayload = [
            'code'       => $code,
            'status'     => $status,
            'request_id' => $requestId,
            'path'       => request()->path(),
            'method'     => request()->method(),
        ] + $logContext;

        if ($status >= 500) {
            logger()->error('api.exception', $logPayload);
        } else {
            logger()->warning('api.exception', $logPayload);
        }

        return response()
            ->json(['error' => $error, 'request_id' => $requestId], $status)
            ->header('X-Request-Id', $requestId);
    }
}
