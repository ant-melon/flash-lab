<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 持久化一条学习进度（阶段3 写优化核心）
 *
 * ── 解决的问题 ──
 * 阶段1/2 的 store() 每次心跳直接 INSERT 一行。100 并发 × 每秒一次心跳
 * = MySQL 每秒上千次单行写入，且同一 (user_id, course_id) 会产生大量
 * 重复行（实测 50000 行只对应 1000 个唯一组合，写放大 50 倍）。
 *
 * ── 两层优化 ──
 *   1. 【异步 + 合并窗口】请求侧只写一份快照到缓存再返回，HTTP 响应完全
 *      不等 MySQL。延迟 window 秒后落盘，窗口内的连续心跳覆盖同一份快照，
 *      最终只写一次库 —— 这是真正的「削峰」，合并率随心跳频率线性提升。
 *   2. 【upsert】按 (user_id, course_id) 唯一键合并，50000 行 → 1000 行。
 *
 * ── 为什么不用 ShouldBeUnique（本 Job 最容易踩的坑）──
 * Laravel 的 ShouldBeUnique 语义是「队列里已存在同 uniqueId 的任务则不再
 * 入队」，且【先入队的那个才会执行】，后续 dispatch 直接被丢弃。
 * 如果进度值固化在构造函数里，结果是：
 *     t0 dispatch(10%) → t1 dispatch(50%) → t2 dispatch(90%)
 *     t0 落库执行（写 10%），t1/t2 被丢弃 → 进度倒退到 10%。
 * 进度是「状态」而非「事件」，要的是最后写入者获胜，与 ShouldBeUnique
 * 的组合恰好相反。因此改用「快照 + 延迟」：值不随任务固化，
 * 任务执行时才去读当前最新快照。
 *
 * ── 为什么需要版本号（第二版踩到的坑）──
 * 最初的设计是「取走快照（Cache::pull），取不到就用构造函数里的兜底值」。
 * 实测发现这会丢失最后一次上报：连发 5 次心跳（20/40/60/80/95）时，
 * 5 个延迟任务几乎同时到期，第一个任务取走快照写入 95%，后 4 个任务
 * 取不到快照 → 各自退回自己的旧兜底值（20/40/60/80）→
 * 【最后执行的 60% 覆盖了正确的 95%】，进度倒退。
 *
 * 修正两点：
 *   ① 不设兜底值。快照取不到只可能是「已被别的任务消费落盘」或
 *      「TTL 过期」，两种情况写旧值都只会倒退，因此直接跳过。
 *   ② 引入单调递增的 version，写入前先判序。乱序执行时高版本先落盘，
 *      低版本任务读到快照后发现自己不是最新，就不会去清理快照，
 *      避免把更新的值误删。
 *
 * ── 幂等性 ──
 * upsert 本身幂等 —— 同一任务重试 3 次的结果与执行 1 次完全相同。
 * 且写库成功才 forget 快照，重试时快照仍在，不会因失败而丢数据。
 */
class PersistProgress implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * 最大尝试次数。
     *
     * 取 3 而不是 1：DB 偶发死锁/连接抖动值得重试。
     * 不取更多：进度数据时效性强，重试太多次不如让用户下次心跳覆盖。
     */
    public int $tries = 3;

    /**
     * 重试退避（秒）。
     *
     * 指数退避：1s → 5s → 15s。DB 压力大时给它喘息时间，
     * 而不是立刻重试把压力叠加上去。
     */
    public array $backoff = [1, 5, 15];

    /**
     * @param int $userId   用户 ID
     * @param int $courseId 课程 ID
     * @param int $version  本任务对应的快照版本号（由 stash 时分配）
     */
    public function __construct(
        private readonly int $userId,
        private readonly int $courseId,
        private readonly int $version,
    ) {}

    /**
     * 快照缓存键。
     *
     * 按 (user, course) 维度聚合 —— 同一用户在不同课程的进度互不影响，
     * 不能共用一个键。外层花括号是 Redis Cluster 的 hash tag，
     * 保证同一用户相关的键落在同一 slot，避免未来分片后跨 slot 操作报错。
     */
    public static function snapshotKey(int $userId, int $courseId): string
    {
        return 'progress:pending:{'.$userId.'}:'.$courseId;
    }

    /**
     * 版本号缓存键。
     *
     * 独立于快照，用 INCR 保证单调递增且原子。
     */
    public static function versionKey(int $userId, int $courseId): string
    {
        return 'progress:version:{'.$userId.'}:'.$courseId;
    }

    /**
     * 合并窗口标记的缓存键。
     *
     * 作用：让「窗口内只有第一个请求派发任务，其余只更新快照」。
     * 这是真正实现合并的关键 —— 没有它，N 次心跳就产生 N 个任务，
     * 队列里堆满空转任务（每个都要 pop、加锁、读快照、发现已消费、返回），
     * 白白烧掉 worker 的消费能力，压测时反而比同步版更慢。
     */
    public static function windowFlagKey(int $userId, int $courseId): string
    {
        return 'progress:window:{'.$userId.'}:'.$courseId;
    }

    /**
     * 写快照，并返回本次的版本号。
     *
     * 由 Controller 调用。窗口内被反复覆盖是预期行为 ——
     * 每次覆盖都会拿到更大的 version。
     *
     * @param array{chapter_id: int|null, progress_percent: int, last_position: int} $payload
     */
    public static function stash(int $userId, int $courseId, array $payload): int
    {
        $ttl = (int) config('features.progress_pending_ttl', 300);

        $versionKey = self::versionKey($userId, $courseId);

        // INCR 是 redis 原子操作（INCRBY），天然单调递增。
        $version = (int) Cache::increment($versionKey);

        // ── 为什么续期而不是 Cache::put($versionKey, $version, $ttl) ──
        //
        // 上面这行 put 曾经真实存在，是个隐蔽的竞态：
        //
        //     A: incr → 1        B: incr → 2
        //                        B: put(2)      键 = 2
        //     A: put(1)                         键 = 1   ← 版本号回退
        //     下一次 incr → 2    与 B 用过的版本号重复
        //
        // increment 本身原子，但紧接着的 put 是**独立的第二次往返**，
        // 它把「自己早先读到的那个旧值」又写回去 —— 中间别的请求已经把
        // 值推到更高，这一写就把它盖回低处。
        //
        // 后果不是「数字不好看」，而是 handle() 末尾的版本比较失效：
        //
        //     if ($latest['version'] > $writtenVersion) { 还有新数据，别删快照 }
        //
        // 两次 stash 撞出相同 version 时，这个 `>` 为 false，任务会误判
        // 「已完整落盘」而 forget 快照 —— 而快照里其实是更新的进度。
        // 用户关掉视频后不再有心跳来救，那次更新永久丢失。
        //
        // put 的真实目的只是设 TTL（防长跑积累垃圾键），值不该写。
        // 用 expire 原子续期，值仍由 INCRBY 独家维护，单调性才成立。
        //
        // 键前缀：RedisStore 会把自己的 prefix 加到传入的 key 前面，
        // 而 connection 又叠加一层全局 prefix，两者合起来才是 redis 里
        // 真实的键名（本项目为 edu-lab-database-edu-lab-cache-*）。
        // 这里传 RedisStore 的 prefix + 原始 key，让 connection 补上另一半 ——
        // 若传完整键名，connection 会再叠一次，expire 打在不存在的键上。
        $store = Cache::getStore();
        if (method_exists($store, 'connection')) {
            $store->connection()->expire($store->getPrefix().$versionKey, $ttl);
        }

        Cache::put(
            self::snapshotKey($userId, $courseId),
            $payload + ['version' => $version, 'at' => now()->toIso8601String()],
            $ttl,
        );

        return $version;
    }

    /**
     * 尝试占用窗口：返回 true 表示「本请求是窗口内的第一个，该由你派发任务」。
     *
     * 用 Cache::add（底层是 redis SET NX）做原子占位，
     * 而不是先 get 再 put —— 后者在并发下会让多个请求都认为自己是第一个。
     *
     * TTL 取合并窗口长度：窗口结束后标记自动消失，下一个心跳会重新派发。
     */
    public static function claimWindow(int $userId, int $courseId): bool
    {
        $window = max(1, (int) config('features.progress_merge_window', 3));

        return Cache::add(self::windowFlagKey($userId, $courseId), 1, $window);
    }

    /**
     * 并发控制：同一 (user, course) 不并发执行。
     *
     * 即使版本号已经让「读到最新值」变得安全，两个 worker 同时 upsert
     * 同一行仍会产生锁等待甚至死锁重试，这里加锁把它们串行化。
     *
     * 锁的有效期必须大于 --timeout（60s），否则任务还没跑完锁就过期，
     * 后一个 worker 进来造成并发。这里取 120s。
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("progress:{$this->userId}:{$this->courseId}"))
                ->expireAfter(120)
                ->releaseAfter(5),
        ];
    }

    public function handle(): void
    {
        $key = self::snapshotKey($this->userId, $this->courseId);

        // 用 get 而不是 pull：写库成功后才 forget。
        // 若用 pull 提前取走，一旦写库失败，重试时快照已不在，数据就丢了。
        $snapshot = Cache::get($key);

        if (! is_array($snapshot)) {
            // 快照不存在只可能是两种情况：
            //   a) 已被别的任务消费并落盘（库里已是窗口内最新值）；
            //   b) TTL 过期（已经太久，写旧值只会让进度倒退）。
            // 两种都不该写库，直接跳过。这是修正「旧值覆盖新值」的关键一行。
            Log::debug('progress.snapshot_gone', [
                'user_id'   => $this->userId,
                'course_id' => $this->courseId,
                'version'   => $this->version,
            ]);

            return;
        }

        $writtenVersion = (int) ($snapshot['version'] ?? 0);

        // 用 upsert 而非 updateOrInsert：
        //   updateOrInsert 是「先查后写」两条 SQL，并发下有竞态；
        //   upsert 编译成单条 INSERT ... ON DUPLICATE KEY UPDATE，
        //   由 MySQL 在唯一索引上原子完成，且只需一次往返。
        //
        // 依赖：progress 表的 uk_user_course (user_id, course_id) 唯一索引。
        //       没有这个唯一索引，upsert 会退化成纯 INSERT，反而制造重复行。
        DB::table('progress')->upsert(
            [[
                'user_id'          => $this->userId,
                'course_id'        => $this->courseId,
                'chapter_id'       => $snapshot['chapter_id'] ?? null,
                'progress_percent' => (int) ($snapshot['progress_percent'] ?? 0),
                'last_position'    => (int) ($snapshot['last_position'] ?? 0),
                'created_at'       => now(),
                'updated_at'       => now(),
            ]],
            ['user_id', 'course_id'],   // 唯一键：命中则更新
            ['chapter_id', 'progress_percent', 'last_position', 'updated_at'], // 更新列
        );

        // ── 安全网：写入期间是否又来了更新的心跳？ ──
        //
        // 场景：本任务在窗口末尾执行，读写之间恰好有个心跳把快照覆盖成 v2。
        // 若此时直接删快照，v2 就永久丢失（用户关掉视频后不会再有心跳来救）。
        //
        // 判断依据是版本号，不受「谁先谁后」影响：
        // 只要当前快照的 version 比刚落盘的更大，说明还有未落盘的数据。
        $latest = Cache::get($key);

        if (is_array($latest) && (int) ($latest['version'] ?? 0) > $writtenVersion) {
            Log::debug('progress.snapshot_advanced', [
                'user_id'          => $this->userId,
                'course_id'        => $this->courseId,
                'written_version'  => $writtenVersion,
                'latest_version'   => (int) $latest['version'],
            ]);

            // 释放窗口标记并让下一轮接手，这样新数据最迟一个窗口后落盘。
            // 不在这里递归 handle()，避免单个任务长时间占用 worker。
            Cache::forget(self::windowFlagKey($this->userId, $this->courseId));

            self::dispatch($this->userId, $this->courseId, (int) $latest['version'])
                ->delay(now()->addSeconds(max(1, (int) config('features.progress_merge_window', 3))));

            return;
        }

        // 本任务已把当前快照完整落盘，清理快照与窗口标记。
        // 删掉窗口标记后，下一个心跳会开启新窗口并派发新任务 ——
        // 这正是「一个窗口一次写库」的节奏来源。
        Cache::forget($key);
        Cache::forget(self::windowFlagKey($this->userId, $this->courseId));

        // 结构化日志，便于观察「上报次数」与「实际写库次数」的比值。
        // 压测时这个比值就是队列带来的写削峰倍数。
        Log::debug('progress.persisted', [
            'user_id'   => $this->userId,
            'course_id' => $this->courseId,
            'percent'   => $snapshot['progress_percent'] ?? null,
            'version'   => $writtenVersion,
        ]);
    }

    /**
     * 最终失败回调。
     *
     * 重试 3 次仍失败说明不是瞬时抖动（多半是 DB 不可用或数据违反约束）。
     * 此时必须留下痕迹 —— 进度数据虽然是「可丢弃」的低价值数据，
     * 但静默丢弃会让人误以为链路正常，掩盖真实故障。
     */
    public function failed(Throwable $e): void
    {
        Log::error('progress.persist_failed', [
            'user_id'   => $this->userId,
            'course_id' => $this->courseId,
            'version'   => $this->version,
            'error'     => $e->getMessage(),
        ]);
    }
}
