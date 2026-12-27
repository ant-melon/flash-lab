<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\BusinessException;
use App\Exceptions\ErrorCode;
use App\Services\RateLimiter\RedisUnavailableException;
use App\Services\RateLimiter\TokenBucketLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API 入口限流中间件（分层令牌桶 + Redis 故障降级）。
 *
 * ── 分层策略 ──
 *   read  ：课程详情/列表、电子书等读接口，桶更大、补充更快；
 *   write ：进度上报、选课、弹幕等会触达 MySQL / 队列的接口，更严格。
 * 由路由显式指定层级，不靠隐式「组覆盖」—— 同组叠加两个限流中间件
 * 会双计令牌，排查时极容易误判。
 *
 * ── 按 IP 而不是按用户 ──
 * 入口限流的职责是「防洪峰」，按来源 IP 分桶最直接；
 * 业务层防刷（如 BarrageController 按 user_id 的限流）职责不同，两者互补。
 * ⚠️ 本项目 X-User-Id 头可伪造（见 AppServiceProvider 注释），
 *    因此入口层刻意不信任这个头。生产环境应配置可信代理并取真实客户端 IP。
 *
 * ── 降级语义 ──
 * Redis 不可用或熔断打开时：
 *   fail_open = true  → 放行（限流装置自身故障不应变成全站 503）
 *   fail_open = false → 503 SERVICE_DEGRADED（宁可拒绝也不压垮 MySQL）
 * 两种路径都写 warning 日志，便于和「正常 429 限流」区分。
 */
final class ApiRateLimit
{
    public function __construct(private readonly TokenBucketLimiter $limiter) {}

    public function handle(Request $request, Closure $next, string $tier = 'read'): Response
    {
        if (! config('ratelimit.enabled', true)) {
            return $next($request);
        }

        $subject = $this->subject($request);

        try {
            $result = $this->limiter->consume($tier, $subject);
        } catch (RedisUnavailableException $e) {
            logger()->warning('api.rate_limit.degraded', [
                'tier'      => $tier,
                'subject'   => $subject,
                'path'      => $request->path(),
                'fail_open' => (bool) config('ratelimit.fail_open', true),
                'reason'    => $e->getMessage(),
            ]);

            if (config('ratelimit.fail_open', true)) {
                return $next($request);
            }

            throw new BusinessException(
                ErrorCode::SERVICE_DEGRADED,
                '服务暂时不可用，请稍后重试',
                503,
                ['tier' => $tier, 'reason' => 'rate_limiter_unavailable'],
            );
        }

        if (! $result->allowed) {
            $retryAfter = $result->retryAfterSeconds();

            throw new BusinessException(
                ErrorCode::RATE_LIMITED,
                "请求过于频繁，请 {$retryAfter} 秒后再试",
                429,
                [
                    'tier'      => $tier,
                    'subject'   => $subject,
                    'retry_after' => $retryAfter,
                    'remaining' => max(0, floor($result->remaining)),
                ],
            );
        }

        $response = $next($request);

        // 把剩余令牌透出给客户端，便于调试与观测；
        // 只加响应头，不改 body，不影响现有 API 契约。
        $response->headers->set('X-RateLimit-Remaining', (string) floor($result->remaining));

        return $response;
    }

    private function subject(Request $request): string
    {
        $ip = (string) $request->ip();

        // IPv6 的冒号在 Redis key 里不冲突，但统一替换便于肉眼排查
        return 'ip:'.str_replace(':', '_', $ip);
    }
}
