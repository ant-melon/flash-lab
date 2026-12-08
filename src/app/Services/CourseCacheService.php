<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use Illuminate\Support\Facades\Redis;

/**
 * 课程详情缓存服务：逻辑过期（logical expiration）+ 互斥重建。
 *
 * ── 为什么不用 Cache::remember($key, 600, fn() => ...) ──
 * 普通 TTL 缓存有个致命问题：TTL 到期的瞬间，所有并发请求同时发现缓存没了，
 * 一起冲向后端（缓存击穿）。100 并发打同一门课，缓存一过期就是 100 个请求同时落库。
 *
 * ── 逻辑过期的思路 ──
 * 1. Redis 层面不设业务 TTL（只设 1 天兜底防内存泄漏），过期时间存在 value 里面；
 * 2. 读到数据后，比对 value 里的 expire_at 和当前时间；
 * 3. 没超期   → 直接返回；
 * 4. 超期了   → 只有一个请求（抢到锁的）去重建，其余请求立刻返回旧数据（stale-while-revalidate）；
 * 5. 缓存完全没有 → 互斥重建，没抢到锁的短暂等待后重读。
 *
 * 效果：热点 key 过期时只有 1 个请求打后端，其余全部拿到旧值。
 *      用户体验是「数据最多旧几秒」，而不是「这一秒全站超时」。
 *
 * ── 为什么直接用 Redis facade 而不是 Cache facade ──
 * Cache:: 会给 key 再加一层框架前缀（laravel_cache_ 之类），而 Redis:: 只用
 * config/database.php 里 options.prefix 那一层。本服务统一用 Redis::，
 * 这样 key 的最终形态可预测，便于排查。
 *
 *   注意：phpredis 的 options.prefix 是 'edu-lab-database-'，
 *   所以在终端用 redis-cli 查 key 时必须带上这个前缀：
 *     redis-cli GET edu-lab-database-flash_lab:course:detail:1
 */
class CourseCacheService
{
    /** Redis key 前缀，便于 SCAN 精准清理 */
    private const KEY_PREFIX = 'flash_lab:course:detail:';

    /** 锁 key 前缀 */
    private const LOCK_PREFIX = 'flash_lab:lock:course:detail:';

    /** 业务过期时间（秒）：超过这个时间触发后台重建 */
    private const LOGICAL_TTL = 300;

    /** Redis 兜底 TTL（秒）：防 key 永久残留吃内存，不是业务过期 */
    private const PHYSICAL_TTL = 86400;

    /** 锁有效期（秒）：防止持锁进程崩溃导致永久死锁 */
    private const LOCK_TTL = 10;

    /**
     * 获取课程详情（含章节），带逻辑过期。
     *
     * @return array|null 课程不存在时返回 null
     */
    public function getCourseDetail(int $id): ?array
    {
        $cacheKey = self::KEY_PREFIX.$id;
        $lockKey  = self::LOCK_PREFIX.$id;

        $cached = Redis::get($cacheKey);

        // ═══════ 情况 1：缓存存在 ═══════
        if ($cached !== null) {
            // json_decode 第二个参数必须为 true，否则得到 stdClass 而不是数组
            $payload = json_decode($cached, true);

            // 数据损坏（手工改坏 / 旧格式）时当缓存不存在处理
            if (! is_array($payload) || ! array_key_exists('data', $payload)) {
                Redis::del($cacheKey);
                return $this->rebuild($cacheKey, $lockKey, $id);
            }

            // 未逻辑过期 → 直接返回
            if (($payload['expire_at'] ?? 0) > time()) {
                return $payload['data'];
            }

            // 已逻辑过期 → 尝试抢锁重建
            // SET key value EX ttl NX 是原子操作，只有第一个请求能成功
            if ($this->acquireLock($lockKey)) {
                try {
                    $data = $this->loadFromDb($id);
                    $this->putCache($cacheKey, $data);
                    return $data;
                } finally {
                    // 必须 finally：loadFromDb 抛异常时也要释放锁，否则后续 10 秒内
                    // 所有请求都拿不到锁，只能一直返回旧数据
                    Redis::del($lockKey);
                }
            }

            // 没抢到锁 → 返回旧数据（stale-while-revalidate）
            // 注意这里不等待，直接给旧值，保证响应速度
            return $payload['data'];
        }

        // ═══════ 情况 2：缓存完全没有（首次访问 / 被主动清除）═══════
        return $this->rebuild($cacheKey, $lockKey, $id);
    }

    /**
     * 清除指定课程的缓存（课程数据变更时调用）。
     *
     * ── ⚠️ 当前零调用点 —— 这是刻意的预留，不是漏接线 ──
     *
     * 方法体本身是对的，但本项目没有「修改课程」的写接口：
     * CourseController 只有 index / show 两个只读动作，课程数据由 seeder
     * 一次性生成后再不变化，因此不会产生脏缓存，也就不需要主动失效。
     *
     * 保留它的理由与 ErrorCode::COURSE_FULL 相同：失效路径要和缓存一起
     * 设计，等真加了写接口再回头补，容易漏掉「详情缓存里还嵌着 chapters」
     * 这类关联数据 —— 那时才发现，脏数据的排查成本远高于现在留一个方法。
     *
     * 若将来实现课程编辑接口，注意两点：
     *   1. 章节表（course_chapters）变动时也要清这门课的详情缓存，
     *      因为详情缓存把 chapters 一起序列化进去了；
     *   2. 先更新数据库再删缓存（Cache-Aside 的删除顺序），
     *      不要反过来 —— 先删缓存后更新库会留下更长的脏窗口。
     */
    public function forgetCourseDetail(int $id): void
    {
        Redis::del(self::KEY_PREFIX.$id);
    }

    /**
     * 互斥重建：抢锁后加载，没抢到的短暂等待后重读缓存。
     */
    private function rebuild(string $cacheKey, string $lockKey, int $id): ?array
    {
        if ($this->acquireLock($lockKey)) {
            try {
                $data = $this->loadFromDb($id);
                $this->putCache($cacheKey, $data);
                return $data;
            } finally {
                Redis::del($lockKey);
            }
        }

        // 别人正在重建 → 等 100ms 再读一次缓存
        // 这 100ms 的存在意义：避免 N 个并发请求全部落库
        usleep(100_000);

        $cached = Redis::get($cacheKey);
        if ($cached !== null) {
            $payload = json_decode($cached, true);
            if (is_array($payload) && array_key_exists('data', $payload)) {
                return $payload['data'];
            }
        }

        // 极端兜底：等待后依然没有缓存，直接查库（宁可慢也不让用户卡住）
        return $this->loadFromDb($id);
    }

    /**
     * 抢锁。
     *
     * phpredis 的 set() 支持完整参数：set(key, value, ['EX' => ttl, 'NX'])
     * 或省略式 set(key, value, 'EX', ttl, 'NX')。两者等价。
     *
     * 注意：不能用 SETNX（Laravel 的 Redis::setnx 没有 TTL 参数），
     * 否则进程崩溃后锁永不释放。
     */
    private function acquireLock(string $lockKey): bool
    {
        return (bool) Redis::set($lockKey, '1', 'EX', self::LOCK_TTL, 'NX');
    }

    /**
     * 从数据库加载课程详情 + 章节。
     *
     * 用 with('chapters') 预加载：把「1 次课程查询 + 1 次章节查询」固定为 2 次 SQL。
     * 注意 with() 只解决查询次数（N+1），不解决缺索引 —— 索引已在阶段 2 S2 补好。
     */
    private function loadFromDb(int $id): ?array
    {
        $course = Course::query()
            ->with(['chapters' => fn ($q) => $q->orderBy('sort_order')])
            ->find($id);

        // 课程不存在时不写缓存，避免「缓存了 null，之后课程创建了也读不到」
        return $course?->toArray();
    }

    /**
     * 写入缓存：value 里带逻辑过期时间戳。
     */
    private function putCache(string $key, ?array $data): void
    {
        // 课程不存在 → 不缓存，直接返回
        // （如果要防穿透，可以缓存一个短暂的空值，那是阶段 3 的缓存穿透治理）
        if ($data === null) {
            return;
        }

        $payload = [
            'expire_at' => time() + self::LOGICAL_TTL,
            'data'      => $data,
        ];

        // setex = SET + EXPIRE 原子组合
        Redis::setex(
            $key,
            self::PHYSICAL_TTL,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
    }
}
