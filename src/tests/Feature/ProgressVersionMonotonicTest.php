<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PersistProgress;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * 版本号单调性回归测试（2026-12-08 修复）
 *
 * ── 被测的缺陷 ──
 *
 * PersistProgress::stash() 原本是两步：
 *
 *     $version = (int) Cache::increment($key);        // ← 原子（redis INCRBY）
 *     Cache::put($key, $version, $ttl);               // ← 非原子，且写回同值
 *
 * increment 本身原子且单调。但紧接着的 put 是 **独立的第二次往返**，
 * 它把「自己读到的那个旧值」又写回去。两个请求交错时：
 *
 *     A: incr → 拿到 1
 *     B: incr → 拿到 2
 *     B: put(2)
 *     A: put(1)          ← 版本号从 2 回退到 1
 *     下一次 incr → 再次拿到 2，与 B 的版本号重复
 *
 * （完整交错过程见 test_the_old_incr_plus_put_pattern_can_roll_back）
 *
 * ── 为什么版本号重复是件严重的事 ──
 *
 * PersistProgress::handle() 末尾用版本号判断「写入期间是否又有新心跳」：
 *
 *     if ($latest['version'] > $writtenVersion) { 还有新数据，别删快照 }
 *
 * 若两次 stash 产生了相同的 version，这个 `>` 判断为 false，任务会认为
 * 「本任务已完整落盘」而 forget 掉快照 —— 而那份快照里其实是更新的进度。
 * 用户关掉视频后不会再有心跳来救，这次更新永久丢失。
 *
 * ── 修复方式 ──
 *
 * put 的唯一目的是给版本号键设 TTL（防长跑积累垃圾键）。值不该写 ——
 * 值由 INCRBY 维护才是对的。改为只续期：
 *
 *     $version = (int) Cache::increment($key);
 *     $store->connection()->expire($store->getPrefix().$key, $ttl);
 *
 * ── 测试策略说明 ──
 *
 * 「并发交错导致回退」这条路径在单进程 PHPUnit 里无法真实触发
 * （顺序执行时 put 写回的是同一个值，看不出问题）。因此本测试拆成两部分：
 *
 *   a) test_the_old_incr_plus_put_pattern_can_roll_back
 *      用真实缓存驱动**手动复现**那个交错，证明隐患不是纸上推测。
 *
 *   b) test_stash_never_puts_back_the_version_key
 *      用 Mockery spy 断言 stash() 不再对版本号键发起任何写值调用 ——
 *      这是修复的行为契约，一旦有人把 put 加回来就会红。
 */
class ProgressVersionMonotonicTest extends TestCase
{
    private const USER_ID = 1;

    private const COURSE_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearKeys();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    /**
     * 手动复现「incr + put 同值」在高并发交错下的回退。
     *
     * 这不是测 stash()，而是证明「为什么必须删掉那行 put」——
     * 隐患真实存在，不是防御性猜测。
     */
    public function test_the_old_incr_plus_put_pattern_can_roll_back(): void
    {
        $key = 'regression:version-rollback-probe';
        Cache::forget($key);

        // 模拟两个并发请求各自走完「incr 拿号 → put 写回」
        $a = (int) Cache::increment($key);    // A 拿到 1
        $b = (int) Cache::increment($key);    // B 拿到 2

        $this->assertSame(1, $a);
        $this->assertSame(2, $b);

        // 网络与调度顺序不确定：B 的 put 可能先到
        Cache::put($key, $b, 300);
        $this->assertSame(2, (int) Cache::get($key), 'B 写回后应为 2');

        // A 的 put 晚到，把更小的值盖回去
        Cache::put($key, $a, 300);
        $this->assertSame(
            1,
            (int) Cache::get($key),
            '这就是缺陷：版本号从 2 回退到 1',
        );

        // 回退的直接后果 —— 下一次 incr 产生重复版本号
        $next = (int) Cache::increment($key);
        $this->assertSame(
            2,
            $next,
            '回退后下一次 incr 与 B 已用过的版本号 2 重复，版本比较失去意义',
        );

        Cache::forget($key);
    }

    /**
     * 核心回归：stash() 不得对版本号键发起写值调用。
     *
     * 修复后 stash 只有一步写操作（increment），TTL 通过 expire 续期，
     * 不经 Cache::put。这里断言 put 从未作用在版本号键上。
     */
    public function test_stash_never_puts_back_the_version_key(): void
    {
        $versionKey = PersistProgress::versionKey(self::USER_ID, self::COURSE_ID);

        Cache::spy();

        // increment 返回一个确定值，便于断言快照里的 version
        Cache::shouldReceive('increment')
            ->once()
            ->with($versionKey)
            ->andReturn(7);

        // 允许对快照键的 put（那是正常业务写入），但版本号键不行
        Cache::shouldNotReceive('put')->with($versionKey, Mockery::any(), Mockery::any());

        $version = PersistProgress::stash(self::USER_ID, self::COURSE_ID, [
            'chapter_id'       => 1,
            'progress_percent' => 50,
            'last_position'    => 500,
        ]);

        $this->assertSame(7, $version, 'stash 应原样返回 increment 的结果');
    }

    /**
     * 版本号必须随每次 stash 递增，且快照里携带同一个版本。
     *
     * 这条用真实缓存驱动验证「正常路径」—— 也是 handle() 版本比较的前提：
     * 快照里的 version 与 stash 返回值必须一致，否则整条防线失效。
     */
    public function test_version_increments_and_matches_snapshot(): void
    {
        $versions = [];
        $lastPayloadPercent = 0;

        foreach ([20, 40, 60, 80, 95] as $percent) {
            $versions[] = PersistProgress::stash(
                self::USER_ID,
                self::COURSE_ID,
                $this->payload($percent),
            );
            $lastPayloadPercent = $percent;
        }

        $this->assertSame([1, 2, 3, 4, 5], $versions, '连续 stash 应产生严格递增的 1..5');

        $snapshot = Cache::get(PersistProgress::snapshotKey(self::USER_ID, self::COURSE_ID));

        $this->assertIsArray($snapshot);
        $this->assertSame(5, (int) $snapshot['version'], '快照必须携带最新版本号');
        $this->assertSame(
            $lastPayloadPercent,
            (int) $snapshot['progress_percent'],
            '快照被最后一次 stash 覆盖（这是合并窗口的预期行为）',
        );
    }

    /**
     * 版本号键必须有 TTL，否则长跑后每个 (user, course) 都留一个永久键。
     *
     * 修复时把 put 换成 expire，这条确保 TTL 没被一起弄丢。
     * ArrayStore 的 increment 不维护 TTL，故仅在 redis 驱动下断言。
     */
    public function test_version_key_keeps_a_ttl(): void
    {
        $store = Cache::getStore();

        if (! method_exists($store, 'connection')) {
            $this->markTestSkipped('当前缓存驱动不暴露 connection()，跳过 TTL 断言');
        }

        $key = PersistProgress::versionKey(self::USER_ID, self::COURSE_ID);
        PersistProgress::stash(self::USER_ID, self::COURSE_ID, $this->payload(50));

        $ttl = $store->connection()->ttl($store->getPrefix().$key);

        $this->assertGreaterThan(0, $ttl, '版本号键必须带 TTL，当前无过期时间（-1 表示永久）');
        $this->assertLessThanOrEqual(
            (int) config('features.progress_pending_ttl', 300),
            $ttl,
            'TTL 不应超过配置的 progress_pending_ttl',
        );
    }

    private function clearKeys(): void
    {
        Cache::forget(PersistProgress::versionKey(self::USER_ID, self::COURSE_ID));
        Cache::forget(PersistProgress::snapshotKey(self::USER_ID, self::COURSE_ID));
        Cache::forget(PersistProgress::windowFlagKey(self::USER_ID, self::COURSE_ID));
    }

    /**
     * @return array{chapter_id: int|null, progress_percent: int, last_position: int}
     */
    private function payload(int $percent): array
    {
        return [
            'chapter_id'       => 1,
            'progress_percent' => $percent,
            'last_position'    => $percent * 10,
        ];
    }
}
