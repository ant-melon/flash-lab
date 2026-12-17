<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 深挖专题 · Cache::lock() 正确用法
 *
 * ── 为什么需要这个文件（它补的是现有测试的盲区）──
 *
 * EnrollmentAtomicTest 的 setUp 把 cache.default 改成了 array，
 * 所以那份测试里控制器拿到的锁其实是 Illuminate\Cache\ArrayLock：
 * 进程内数组 + Carbon 时间判断，没有 Lua 脚本、没有 owner token 比对、
 * 没有 redis 的 SET NX 原子语义。它验证的是「业务逻辑对不对」，
 * 但完全没验证「生产真正用的那把锁对不对」。
 *
 * 生产环境 CACHE_STORE=redis，Cache::lock() 返回 PhpRedisLock。
 * 本文件显式走 Cache::store('redis')，锁定这些边界行为：
 *   - owner token 防误删（releaseLock Lua 脚本的核心）
 *   - block() 的 finally 释放
 *   - TTL 自动过期（进程崩溃保险丝）
 *   - 锁 key 粒度互不阻塞
 *   - 拿不到锁必须抛超时而非静默执行回调
 *
 * ⚠️ 诚实边界（变异 3 实测确认）：把这 5 条里的 store('redis') 全换成
 * store('array')，测试依然全绿。所以它们锁定的是【锁的行为契约】，
 * 不是 Redis 特有的 SET NX 原子性 —— 后者由框架 Lua/SET NX 保证，
 * 单进程 PHPUnit 无法复现真实并发，别把这里的 PASS 误读成
 * 「并发安全已验证」。真正验证并发的路径是 HTTP 层压测 + 唯一索引兜底。
 * 显式指定 redis store 仍有意义：能抓到 redis 连接/前缀配置被改坏
 * 导致的驱动行为差异。
 *
 * 另加一条控制器用例：LockTimeoutException → ENROLLMENT_BUSY 的转换
 * 在 EnrollmentController 里写了，但此前没有任何测试覆盖它。
 *
 * 真实 Redis 用例在无 Redis 环境会 markTestSkipped（控制器那条用 mock，
 * 不依赖 Redis，始终运行）。
 */
class CacheLockCorrectnessTest extends TestCase
{
    use RefreshDatabase;

    /** 本用例用过的锁 key，tearDown 里统一 forceRelease，避免污染开发 Redis */
    private array $probeKeys = [];

    protected function tearDown(): void
    {
        // 必须先于 parent::tearDown()：那时 facade 可能已被清理。
        // forceRelease 走 RedisLock 的 del，且它知道正确的双层前缀，
        // 比自己拼 redis-cli 的键名可靠。
        foreach ($this->probeKeys as $key) {
            try {
                Cache::store('redis')->lock($key)->forceRelease();
            } catch (\Throwable) {
                // redis 不可用或 key 已过期，忽略
            }
        }

        parent::tearDown();
    }

    // ═══════════════ 一、控制器层：超时语义 ═══════════════

    public function test_lock_timeout_becomes_enrollment_busy_not_500_or_silent_success(): void
    {
        $user   = $this->makeUser();
        $course = $this->makeCourse();

        // 用「永远拿不到锁」的假锁精确触发 LockTimeoutException。
        //
        // 用 spy 而非 shouldReceive 整体替换：spy 是部分 mock，
        // 只拦截 lock()，其余 Cache 方法仍走真实实现。
        // 若把整个 Cache facade 换成 mock，框架内部（session /
        // rate limiter / 异常渲染）对 Cache 的调用会一起炸掉。
        Cache::spy();

        $fakeLock = \Mockery::mock(\Illuminate\Cache\PhpRedisLock::class);
        $fakeLock->shouldReceive('block')
            ->once()
            ->andThrow(new LockTimeoutException);

        Cache::shouldReceive('lock')->once()->andReturn($fakeLock);

        $this->postJson('/api/v1/enrollments', [
            'user_id'   => $user->id,
            'course_id' => $course->id,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'ENROLLMENT_BUSY');

        // 超时绝不能静默成功。返回 409 让客户端知道「没选上」并重试；
        // 若这里悄悄插了一行，用户会以为选上了，而实际状态不一致。
        $this->assertDatabaseCount('enrollments', 0);
    }

    // ═══════════════ 二、真实 RedisLock 的边界 ═══════════════

    public function test_release_refuses_to_delete_a_lock_owned_by_another_request(): void
    {
        $this->requireRedis();
        $key = $this->probeKey('owner');

        $holder = Cache::store('redis')->lock($key, 30);
        $this->assertTrue($holder->acquire());

        // 另一个「请求」= 新的锁实例 = 新的 owner token（Lock 基类构造函数
        // 里 Str::random() 生成）。这是防误删机制的前提。
        $intruder = Cache::store('redis')->lock($key, 30);
        $this->assertNotSame($holder->owner(), $intruder->owner());
        $this->assertFalse($intruder->acquire(), '同一 key 的锁不能被第二个 owner 拿到');

        // 关键断言：intruder 调 release() 不能删掉 holder 的锁。
        // releaseLock Lua 脚本先 get 比对 token，不匹配返回 0（不执行 del）。
        // 如果这里用了朴素的 DEL，锁会被无关请求删掉，第三个请求立刻闯入
        // 临界区 —— 而且这种 bug 只在「业务耗时 > TTL」时暴露，极难复现。
        $this->assertFalse($intruder->release());
        $this->assertTrue($holder->isOwnedByCurrentProcess(), '锁仍归 holder 所有');

        // 真正的主人才能释放；释放后新请求应能拿到。
        $this->assertTrue($holder->release());
        $this->assertTrue($intruder->acquire());
    }

    public function test_block_releases_the_lock_even_when_the_callback_throws(): void
    {
        $this->requireRedis();
        $key = $this->probeKey('finally');

        try {
            Cache::store('redis')->lock($key, 30)->block(1, function () {
                throw new \RuntimeException('业务回调炸了');
            });
            $this->fail('block 应把回调异常原样抛出');
        } catch (\RuntimeException $e) {
            $this->assertSame('业务回调炸了', $e->getMessage());
        }

        // block() 内部是 try { return $callback(); } finally { $this->release(); }。
        // 少了 finally，回调一抛异常锁就泄漏，后续所有同 key 请求都要
        // 白等满 LOCK_WAIT(3s) 才超时 —— 一个异常拖垮一个用户的所有重试。
        $this->assertTrue(
            Cache::store('redis')->lock($key, 30)->acquire(),
            '回调抛异常后锁必须已释放',
        );
    }

    public function test_lock_ttl_auto_releases_when_the_process_dies(): void
    {
        $this->requireRedis();
        $key = $this->probeKey('ttl');

        // 模拟进程被 kill：拿到锁后不调 release，只让 TTL 到期。
        // 这正是选课控制器注释里 LOCK_TTL=10 的用途 ——
        // 「进程崩溃后锁多久自动释放」的保险丝。
        $crashed = Cache::store('redis')->lock($key, 1);
        $this->assertTrue($crashed->acquire());
        usleep(1_300_000);

        $this->assertTrue(
            Cache::store('redis')->lock($key, 1)->acquire(),
            'TTL 到期后必须自动释放，否则进程崩溃会让该用户永久无法选课',
        );
    }

    public function test_locks_of_different_user_course_pairs_do_not_block_each_other(): void
    {
        $this->requireRedis();

        // 锁键粒度是 (user, course)。若写成只锁 course，一门热门课会把
        // 所有选它的用户串行化，吞吐直接降到 1。
        // 这条在真实 RedisLock 下重验 EnrollmentAtomicTest 里的同款断言
        // （那份用的是 ArrayLock）。
        foreach (['u1c1', 'u1c2', 'u2c1'] as $suffix) {
            $lock = Cache::store('redis')->lock($this->probeKey($suffix), 30);
            $this->assertTrue($lock->acquire(), "锁 {$suffix} 不应被其他 (user,course) 的锁阻塞");
        }
    }

    public function test_block_throws_timeout_instead_of_running_callback_without_the_lock(): void
    {
        $this->requireRedis();
        $key = $this->probeKey('timeout');

        $holder = Cache::store('redis')->lock($key, 30);
        $this->assertTrue($holder->acquire());

        $callbackRan = false;

        try {
            Cache::store('redis')->lock($key, 30)->block(1, function () use (&$callbackRan) {
                $callbackRan = true;

                return '不该执行';
            });
            $this->fail('拿不到锁却执行了回调，等于 unprotected 临界区');
        } catch (LockTimeoutException) {
            // 期望路径。block() 的超时判定预留了一次
            // sleepMilliseconds(250ms)，所以实际等待约 0.75s 而非 1s。
        }

        $this->assertFalse($callbackRan, '超时后回调绝不能被执行');
    }

    // ═══════════════ 辅助 ═══════════════

    private function probeKey(string $suffix): string
    {
        $key              = 'probe:lock:spec:'.$suffix.':'.uniqid('', true);
        $this->probeKeys[] = $key;

        return $key;
    }

    private function requireRedis(): void
    {
        try {
            Redis::connection()->ping();
        } catch (\Throwable) {
            $this->markTestSkipped('需要可连接的 Redis 才能验证真实 RedisLock 行为');
        }
    }

    private function makeUser(): User
    {
        return User::create([
            'name'     => 'lock-spec-'.uniqid(),
            'email'    => 'lock-spec-'.uniqid().'@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);
    }

    private function makeCourse(): Course
    {
        return Course::create([
            'title'        => '锁专题',
            'slug'         => 'lock-spec-'.uniqid(),
            'teacher'      => 'xtgxiso',
            'price'        => 0,
            'status'       => 1,
            'published_at' => now(),
        ]);
    }
}
