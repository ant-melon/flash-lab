<?php

declare(strict_types=1);

namespace App\Services\RateLimiter;

use Illuminate\Support\Facades\Cache;

/**
 * Redis 电路熔断器（closed / open / half_open 三态）。
 *
 * ── 为什么需要它 ──
 * 限流和课程缓存都依赖 Redis。Redis 故障时（例如 Sentinel 切换的 5s 窗口），
 * 如果每个请求都继续尝试连 Redis 并等待超时，PHP worker 会被慢连接占满，
 * 故障从「Redis 不可用」放大成「整个 Web 层不可用」。
 * 熔断器在连续失败达到阈值后直接打开，短时间内跳过 Redis 调用，
 * 让请求走降级路径，给 Redis 留出恢复时间。
 *
 * ── 状态为什么放进程内 array cache ──
 * 1. Redis 已挂，不能把「Redis 挂了」这个事实存在 Redis 里；
 * 2. 不引入 static 属性 / 单例可变属性，符合 Octane 状态审计 0 命中要求；
 *    Laravel 的 array cache store 是框架管理的容器实例，状态按 worker 进程
 *    独立且有意跨请求保留 —— 这正是熔断器需要的语义（不是状态泄漏）。
 *
 * ── 三态转换 ──
 *   closed    ：正常放行；失败累计到 threshold → open
 *   open      ：直接拒绝 Redis 访问，直到 cooldown 到期 → half_open
 *   half_open ：放行一次探测；成功 → closed，失败 → open（重新计时）
 */
final class RedisCircuitBreaker
{
    private const STORE = 'array';

    private const KEY_PREFIX = 'flash_lab:cb:';

    /**
     * 当前是否应跳过 Redis 访问（熔断打开）。
     */
    public function isOpen(string $name = 'redis'): bool
    {
        if (! config('ratelimit.circuit.enabled', true)) {
            return false;
        }

        $state = $this->read($name);

        if ($state === null || $state['status'] === 'closed') {
            return false;
        }

        // half_open 本身允许一次探测，不视为打开
        if ($state['status'] === 'half_open') {
            return false;
        }

        $elapsed = time() - (int) $state['opened_at'];

        if ($elapsed >= $this->cooldown()) {
            // 冷却结束，进入半开，放一个请求去探测 Redis 是否恢复
            $this->write($name, 'half_open', 0);

            return false;
        }

        return true;
    }

    /**
     * 一次 Redis 调用成功：关闭熔断，清零失败计数。
     */
    public function recordSuccess(string $name = 'redis'): void
    {
        $this->write($name, 'closed', 0);
    }

    /**
     * 一次 Redis 调用失败：累计失败，达到阈值则打开熔断。
     */
    public function recordFailure(string $name = 'redis'): void
    {
        if (! config('ratelimit.circuit.enabled', true)) {
            return;
        }

        $state   = $this->read($name);
        $status  = $state['status'] ?? 'closed';
        $failures = (int) ($state['failures'] ?? 0);

        // half_open 探测失败 → 立刻重新打开，重新计时
        if ($status === 'half_open') {
            $this->write($name, 'open', 0);

            return;
        }

        $failures++;

        if ($failures >= $this->threshold()) {
            $this->write($name, 'open', $failures);

            return;
        }

        $this->write($name, 'closed', $failures);
    }

    /** 测试/运维手动复位 */
    public function reset(string $name = 'redis'): void
    {
        Cache::store(self::STORE)->forget(self::KEY_PREFIX.$name);
    }

    /** 供测试与日志读取当前内部状态 */
    public function state(string $name = 'redis'): ?array
    {
        return $this->read($name);
    }

    private function read(string $name): ?array
    {
        $value = Cache::store(self::STORE)->get(self::KEY_PREFIX.$name);

        return is_array($value) ? $value : null;
    }

    /**
     * 不设 TTL：open 状态靠 opened_at + cooldown 判定退出，
     * 若给 array cache 项设 cooldown 秒的 TTL，冷却到期时状态先被清掉，
     * 就永远观察不到 half_open 探测态了。
     */
    private function write(string $name, string $status, int $failures): void
    {
        Cache::store(self::STORE)->put(self::KEY_PREFIX.$name, [
            'status'    => $status,
            'failures'  => $failures,
            'opened_at' => $status === 'open' ? time() : 0,
        ]);
    }

    private function threshold(): int
    {
        return max(1, (int) config('ratelimit.circuit.failure_threshold', 5));
    }

    private function cooldown(): int
    {
        return max(1, (int) config('ratelimit.circuit.cooldown_seconds', 10));
    }
}
