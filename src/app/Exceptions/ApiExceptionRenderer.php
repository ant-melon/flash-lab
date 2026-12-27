<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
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
            return $this->respond($request,
                $e->errorCode(),
                $e->getMessage(),
                $e->statusCode(),
                $requestId,
                $e->context(),
            );
        }

        // ── 分支 2：参数校验失败，要把字段级错误带出去 ──
        // Laravel 的 ValidationException 已经带了 errors()，前端表单需要它。
        //
        // message 不直接用 $e->getMessage()：那是 Laravel 的 summarize() 产物，
        // 会把第一条错误和 "(and 1 more error)" 拼在一起，中文语境下很夹生。
        // 这里自己组装，保证单条错误时就是一句干净的中文。
        if ($e instanceof ValidationException) {
            return $this->respond($request,
                ErrorCode::VALIDATION_FAILED,
                $this->summarizeValidation($e),
                422,
                $requestId,
                ['errors' => $e->errors()],
                includeContextInResponse: true, // 字段错误必须给前端
            );
        }

        // ── 分支 3：模型/路由找不到 ──
        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return $this->respond($request,
                ErrorCode::NOT_FOUND,
                '请求的资源不存在',
                404,
                $requestId,
                ['exception' => $e::class],
            );
        }

        // ── 分支 4：未认证 / 无权限 ──
        if ($e instanceof AuthenticationException) {
            return $this->respond($request, ErrorCode::UNAUTHENTICATED, '未认证', 401, $requestId);
        }

        if ($e instanceof AccessDeniedHttpException) {
            return $this->respond($request, ErrorCode::FORBIDDEN, '无权访问', 403, $requestId);
        }

        // ── 分支 4.5：签名 URL 校验失败 ──
        //
        // 必须单独处理，因为它虽然是 HttpException（走分支 5 也能拿到 403），
        // 但 message 是框架硬编码的英文 'Invalid signature.'（见
        // Illuminate\Routing\Exceptions\InvalidSignatureException:14），
        // 不透传成中文就会在中文环境里露出英文。
        //
        // 顺带把错误码归到 EBOOK_LINK_INVALID 而不是泛泛的 HTTP_403 ——
        // 前端拿到这个码就知道该提示「链接已过期，请重新进入」，
        // 而不是笼统的「无权访问」。
        if ($e instanceof InvalidSignatureException) {
            return $this->respond($request,
                ErrorCode::EBOOK_LINK_INVALID,
                '下载链接无效或已过期',
                403,
                $requestId,
            );
        }

        // ── 分支 5：其他带状态码的 HttpException（如 405、429）──
        // 保留原状态码，但错误码统一归到 HTTP_<code>，避免前端要为每个码写分支。
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return $this->respond($request,
                'HTTP_'.$status,
                $this->httpExceptionMessage($e, $status),
                $status,
                $requestId,
            );
        }

        // ── 分支 6：兜底 500 ──
        // 关键：绝不把 $e->getMessage() 返回给客户端。
        // 生产环境里 message 可能包含 SQL 片段、文件路径、甚至连接串。
        return $this->respond($request,
            ErrorCode::INTERNAL_ERROR,
            '服务器内部错误',
            500,
            $requestId,
            ['exception' => $e::class, 'message' => $e->getMessage()],
            includeContextInResponse: false,
        );
    }

    /**
     * 把 HttpException 的文案转成中文。
     *
     * 为什么不直接透传 $e->getMessage()：
     *   框架里有一批异常把英文文案硬编码在构造函数里（不走语言包），
     *   例如 InvalidSignatureException: 'Invalid signature.'、
     *   MalformedUrlException: 'Malformed URL.'。这类 message 透传出去
     *   就会在中文界面里露英文。
     *
     * 策略：
     *   1. 已知的硬编码英文按状态码映射成中文；
     *   2. 其余（如 abort(429, '自定义中文)）保留原 message —— 那是开发者
     *      自己写的中文，不该被覆盖；
     *   3. 空 message 给通用兜底。
     */
    private function httpExceptionMessage(HttpExceptionInterface $e, int $status): string
    {
        $message = $e->getMessage();

        // 框架硬编码的英文文案 → 中文
        $known = [
            'Invalid signature.'   => '下载链接无效或已过期',
            'Malformed URL.'       => '请求地址格式不正确',
            'This action is unauthorized.' => '无权执行该操作',
            'Unauthenticated.'     => '未认证',
        ];

        if (isset($known[$message])) {
            return $known[$message];
        }

        // 纯英文的 message（框架默认）按状态码兜底；
        // 含中文的保留 —— 那是业务代码自己指定的。
        if ($message === '' || ! preg_match('/\p{Han}/u', $message)) {
            return match ($status) {
                400     => '请求参数有误',
                401     => '未认证',
                403     => '无权访问',
                404     => '请求的资源不存在',
                405     => '请求方法不被允许',
                409     => '操作冲突，请稍后重试',
                429     => '请求过于频繁，请稍后重试',
                503     => '服务暂时不可用，请稍后重试',
                default => $status >= 500 ? '服务器内部错误' : '请求无法完成',
            };
        }

        return $message;
    }

    /**
     * 组装校验失败的中文摘要。
     *
     * 为什么不直接用 ValidationException::getMessage()：
     *   框架的 summarize() 逻辑是把第一条 message 和
     *   "(and :count more error)" 拼起来（见 ValidationException.php:98）。
     *   这个后缀是写死的英文占位串，不走语言包，中文环境下必然露出英文。
     *
     * 这里改成：
     *   1 条错误  → 直接返回那一条（"课程不存在"）
     *   N 条错误  → "课程不存在（另有 2 项不符合要求）"
     *
     * 始终返回第一项的具体原因，而不是笼统的"参数有误" ——
     * 前端弹 toast 时，用户最需要知道的就是第一个拦路的原因。
     */
    private function summarizeValidation(ValidationException $e): string
    {
        $messages = array_filter(
            $e->errors(),
            fn ($list) => is_array($list) && $list !== [],
        );

        if ($messages === []) {
            return '提交的数据不符合要求';
        }

        // errors() 是 字段 => [错误...]，取第一条作为主因。
        $first = (string) reset($messages)[0];

        $total = array_sum(array_map('count', $messages));

        if ($total <= 1) {
            return $first;
        }

        return $first . '（另有 ' . ($total - 1) . ' 项不符合要求）';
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
        Request $request,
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

        // ── 为什么显式接收 $request 而不是用全局 request() ──
        //
        // 原先这里写的是 request()->path() / request()->method()。
        // 在 php-fpm 下没问题（每请求新进程），但阶段4 切到 Octane 后，
        // 全局 request() 依赖 Octane 的 GiveNewRequestInstanceToApplication
        // 监听器在每次请求前刷新容器绑定 —— 那是个隐式依赖：
        // 一旦该监听器被误删或顺序变化，日志里就会记成上一个请求的路径，
        // 而这种错误只在并发下暴露、极难复现。
        //
        // 本方法是从 render(Throwable $e, Request $request) 调过来的，
        // 手边就有确切的 $request 实例。直接用参数，把这个隐式依赖去掉：
        //   - 常驻进程下不怕容器绑定没刷新；
        //   - 同一方法内只有一种取 request 的方式，读代码不用猜。
        //
        // 注意 $requestId 同理，已经由 render() 从 $request 算好传入，
        // 不再在这里二次调用 requestId()。
        //
        // 结构化日志：一条异常一行，字段固定，便于 ELK / Loki 检索。
        // 注意这里用 warning 而非 error：4xx 是客户端问题，不该触发告警；
        // 只有 5xx 才升级为 error 级别。
        $logPayload = [
            'code'       => $code,
            'status'     => $status,
            'request_id' => $requestId,
            'path'       => $request->path(),
            'method'     => $request->method(),
        ] + $logContext;

        if ($status >= 500) {
            logger()->error('api.exception', $logPayload);
        } else {
            logger()->warning('api.exception', $logPayload);
        }

        $response = response()
            ->json(['error' => $error, 'request_id' => $requestId], $status)
            ->header('X-Request-Id', $requestId);

        // 429 的 Retry-After 告诉客户端多久后重试，避免无脑重试形成二次洪峰。
        // 限流中间件把秒数放在 context 里（不会进响应 body，避免泄漏内部细节）。
        if (isset($logContext['retry_after'])) {
            $response->header('Retry-After', (string) (int) $logContext['retry_after']);
        }

        if (isset($logContext['remaining'])) {
            $response->header('X-RateLimit-Remaining', (string) (int) $logContext['remaining']);
        }

        return $response;
    }
}
