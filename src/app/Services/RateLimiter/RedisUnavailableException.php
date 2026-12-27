<?php

declare(strict_types=1);

namespace App\Services\RateLimiter;

use RuntimeException;

/**
 * Redis 依赖不可用（连接异常或熔断已打开）。
 *
 * 与「令牌耗尽」是两回事：前者是基础设施故障，走 fail-open / fail-closed
 * 降级策略；后者是正常业务限流，返回 429 RATE_LIMITED。
 */
final class RedisUnavailableException extends RuntimeException {}
