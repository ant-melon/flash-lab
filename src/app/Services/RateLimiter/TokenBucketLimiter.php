<?php

declare(strict_types=1);

namespace App\Services\RateLimiter;

use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * 基于 Redis Lua 的原子令牌桶限流器。
 *
 * ── 为什么不用 Laravel 自带的 RateLimiter ──
 * Laravel 的 RateLimiter::hit() 是「固定窗口计数」：每分钟重置一次，
 * 窗口切换瞬间可能放过 2 倍突发（前一分钟末尾 + 后一分钟开头），
 * 而且流量是阶梯式的，不是平滑的。这里用标准令牌桶 Lua 脚本：
 *   - 桶容量 capacity 决定瞬时突发上限；
 *   - 每秒按 refill_per_sec 平滑补充；
 *   - 单条 Lua 脚本完成「补充 → 判定 → 扣减 → 续期」，全程原子，
 *     100 并发下不会出现超发（不需要 SETNX 或额外锁）。
 *
 * ── key 与过期 ──
 * hash 存 tokens（浮点字符串）与 last_ms（上次补充的毫秒时间戳）。
 * TTL 设为「补满一整桶所需时间的 2 倍」，既避免长期不访问的 key 泄漏，
 * 又保证正常活跃 subject 的令牌不会被意外清空。
 *
 * ── 与 Redis HA 的关系 ──
 * Redis::eval 走 Sentinel 连接器，故障转移后自动追随新主；
 * 切换窗口内若报 READONLY / 连接异常，由熔断器统计失败并走降级策略。
 */
final class TokenBucketLimiter
{
    private const SCRIPT = <<<'LUA'
local capacity = tonumber(ARGV[1])
local rate = tonumber(ARGV[2])
local now = tonumber(ARGV[3])
local ttl = tonumber(ARGV[4])

local data = redis.call('HMGET', KEYS[1], 'tokens', 'last_ms')
local tokens = tonumber(data[1])
local last_ms = tonumber(data[2])

if tokens == nil or last_ms == nil then
  tokens = capacity
  last_ms = now
end

-- 按距上次访问的时间线性补充，但不超过桶容量
local elapsed = math.max(0, now - last_ms) / 1000.0
tokens = math.min(capacity, tokens + elapsed * rate)

local allowed = 0
local retry_after_ms = 0
if tokens >= 1 then
  allowed = 1
  tokens = tokens - 1
else
  -- 还差 (1 - tokens) 个令牌，按补充速率换算成等待毫秒
  retry_after_ms = math.ceil((1 - tokens) / rate * 1000)
end

redis.call('HSET', KEYS[1], 'tokens', tostring(tokens), 'last_ms', now)
redis.call('EXPIRE', KEYS[1], ttl)
return {allowed, tostring(tokens), retry_after_ms}
LUA;

    public function __construct(private readonly RedisCircuitBreaker $breaker) {}

    /**
     * 消费一个令牌。
     *
     * @param string $tier    config/ratelimit.php tiers 下的层级名（read / write）
     * @param string $subject 限流主体（认证用户 id 或客户端 IP）
     *
     * @throws RedisUnavailableException 熔断打开或 Redis 调用失败时
     */
    public function consume(string $tier, string $subject): BucketResult
    {
        if ($this->breaker->isOpen('redis')) {
            throw new RedisUnavailableException('Redis 熔断已打开，跳过限流检查');
        }

        $config = config("ratelimit.tiers.{$tier}");
        $capacity = (float) ($config['capacity'] ?? 60);
        $rate = (float) ($config['refill_per_sec'] ?? 1);

        if ($capacity <= 0 || $rate <= 0) {
            throw new \InvalidArgumentException("无效的令牌桶配置 [tier={$tier}]");
        }

        $key = config('ratelimit.prefix', 'flash_lab:ratelimit:').$tier.':'.$subject;
        $now = (int) floor(microtime(true) * 1000);
        $ttl = (int) max(60, ceil($capacity / $rate * 2));

        try {
            $raw = Redis::eval(self::SCRIPT, 1, $key, $capacity, $rate, $now, $ttl);
            $this->breaker->recordSuccess('redis');
        } catch (RuntimeException $e) {
            $this->breaker->recordFailure('redis');

            throw new RedisUnavailableException('Redis 限流执行失败：'.$e->getMessage(), 0, $e);
        }

        return new BucketResult(
            (bool) $raw[0],
            (float) $raw[1],
            (int) $raw[2],
        );
    }
}
