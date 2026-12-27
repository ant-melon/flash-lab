<?php

declare(strict_types=1);

namespace App\Services\RateLimiter;

/**
 * 令牌桶判定结果（不可变值对象，无跨请求状态）。
 */
final readonly class BucketResult
{
    public function __construct(
        public bool $allowed,
        public float $remaining,
        public int $retryAfterMs,
    ) {}

    /** 供 Retry-After 响应头使用的秒数（向上取整，至少 1 秒） */
    public function retryAfterSeconds(): int
    {
        return max(1, (int) ceil($this->retryAfterMs / 1000));
    }
}
