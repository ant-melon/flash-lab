<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PersistProgress;
use App\Models\Course;
use App\Models\Progress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 阶段3 · 进度上报异步化 + upsert 合并
 *
 * 测试重点不是「HTTP 200」，而是三条容易悄悄退化的性质：
 *   1. 请求不再同步写库（异步化的前提）；
 *   2. 合并窗口内多次上报后，最终落库的是最后一次的值（不倒退）；
 *   3. 快照被消费后，重复任务不得用旧值覆盖新值（版本号守卫）。
 *
 * 第 3 条是最初版本真实踩到的 bug：连发 5 次心跳后落库变成 60%
 * 而不是 95%。原因是没有版本守卫时会退回构造函数里固化的旧值。
 * 这条测试就是那个 bug 的回归防线。
 */
class ProgressAsyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 用 array 驱动 + 内存库，避免测试触碰真实 redis。
        Cache::store('array')->flush();
        config(['cache.default' => 'array']);
        config(['features.progress_async_enabled' => true]);
        config(['features.progress_merge_window' => 3]);
    }

    private function makeCourse(): Course
    {
        return Course::create([
            'title'        => '并发实战',
            'slug'         => 'concurrency-'.uniqid(),
            'description'  => '从 0 到 1',
            'teacher'      => 'xtgxiso',
            'price'        => 199.00,
            'cover_url'    => 'covers/1.jpg',
            'status'       => 1,
            'published_at' => now(),
        ]);
    }

    public function test_store_returns_202_and_does_not_write_db_synchronously(): void
    {
        Queue::fake();
        $course = $this->makeCourse();

        $response = $this->postJson('/api/v1/progress', [
            'user_id'          => 1,
            'course_id'        => $course->id,
            'chapter_id'       => 2,
            'progress_percent' => 30,
            'last_position'    => 300,
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.merge_window', 3);

        // 关键断言：此刻数据库里还没有这条进度 —— 请求不阻塞在 MySQL 上。
        $this->assertDatabaseMissing('progress', [
            'user_id'   => 1,
            'course_id' => $course->id,
        ]);

        // 但任务已经入队，且带上了延迟。
        Queue::assertPushed(PersistProgress::class);
    }

    public function test_async_disabled_falls_back_to_synchronous_insert(): void
    {
        config(['features.progress_async_enabled' => false]);
        $course = $this->makeCourse();

        $response = $this->postJson('/api/v1/progress', [
            'user_id'          => 2,
            'course_id'        => $course->id,
            'chapter_id'       => 1,
            'progress_percent' => 10,
            'last_position'    => 100,
        ]);

        // 回退分支沿用阶段1 的 201 语义。
        $response->assertStatus(201);
        $this->assertDatabaseHas('progress', [
            'user_id'          => 2,
            'course_id'        => $course->id,
            'progress_percent' => 10,
        ]);
    }

    public function test_upsert_merges_repeated_heartbeats_into_single_row(): void
    {
        $course = $this->makeCourse();

        // 直接调用 Job 三次，模拟窗口内被覆盖后的落盘（只写最后一份快照）。
        PersistProgress::stash(3, $course->id, [
            'chapter_id'       => 1,
            'progress_percent' => 50,
            'last_position'    => 500,
        ]);

        (new PersistProgress(3, $course->id, 1))->handle();

        $rows = Progress::where('user_id', 3)->where('course_id', $course->id)->get();
        $this->assertCount(1, $rows, 'upsert 应保证同一 (user_id, course_id) 只有一行');
        $this->assertSame(50, (int) $rows->first()->progress_percent);
    }

    public function test_latest_snapshot_wins_when_multiple_jobs_run_in_order(): void
    {
        $course = $this->makeCourse();
        $uid    = 4;
        $cid    = $course->id;

        // 模拟 5 次心跳：每次 stash 都把快照覆盖成更大的值，版本号递增。
        $versions = [];
        foreach ([20, 40, 60, 80, 95] as $i => $percent) {
            $versions[$percent] = PersistProgress::stash($uid, $cid, [
                'chapter_id'       => 5,
                'progress_percent' => $percent,
                'last_position'    => $percent * 10,
            ]);
        }

        // 5 个任务按顺序执行（模拟延迟到期后依次被消费）。
        foreach ($versions as $percent => $version) {
            (new PersistProgress($uid, $cid, $version))->handle();
        }

        $row = Progress::where('user_id', $uid)->where('course_id', $cid)->first();

        $this->assertNotNull($row);
        // 这是最初版本的 bug 所在：会变成 60 而不是 95。
        $this->assertSame(95, (int) $row->progress_percent, '最终落库必须是最后一次上报的值');
        $this->assertSame(950, (int) $row->last_position);
        $this->assertSame(1, Progress::where('user_id', $uid)->where('course_id', $cid)->count());
    }

    public function test_stale_job_skips_when_snapshot_already_consumed(): void
    {
        $course = $this->makeCourse();
        $uid    = 5;
        $cid    = $course->id;

        // 先写入 90% 并让「第 1 个任务」消费掉，快照被清理。
        $v1 = PersistProgress::stash($uid, $cid, [
            'chapter_id'       => 2,
            'progress_percent' => 90,
            'last_position'    => 900,
        ]);
        (new PersistProgress($uid, $cid, $v1))->handle();

        // 此时再来一个「过期的任务」（快照已被取走）。它必须什么都不写，
        // 否则就会用不存在的旧数据把 90% 覆盖掉。
        (new PersistProgress($uid, $cid, $v1))->handle();

        $row = Progress::where('user_id', $uid)->where('course_id', $cid)->first();
        $this->assertSame(90, (int) $row->progress_percent, '快照已消费的重复任务不得改写数据');
    }

    public function test_show_returns_single_state_not_history(): void
    {
        $course = $this->makeCourse();
        $uid    = 6;
        $cid    = $course->id;

        Progress::create([
            'user_id'          => $uid,
            'course_id'        => $cid,
            'chapter_id'       => 3,
            'progress_percent' => 70,
            'last_position'    => 700,
        ]);

        $response = $this->getJson("/api/v1/progress/{$uid}/{$cid}");

        // 返回对象而不是数组 —— 阶段1 的 get() 返回列表，客户端还得自己取最后一条。
        $response->assertOk()
            ->assertJsonPath('data.progress_percent', 70)
            ->assertJsonPath('data.last_position', 700);
    }

    public function test_show_returns_null_when_no_progress(): void
    {
        $response = $this->getJson('/api/v1/progress/999/999');

        $response->assertOk()->assertJsonPath('data', null);
    }

    public function test_only_first_request_in_window_dispatches_a_job(): void
    {
        Queue::fake();
        $course = $this->makeCourse();
        $uid    = 7;
        $cid    = $course->id;

        // 同一窗口内连发 5 次心跳。
        //
        // 只有第 1 次应该派发任务，其余 4 次只覆盖快照。
        // 这是合并机制的核心 —— 若不判断，50 并发压测时会往队列里塞
        // 几万个任务，每个都空转（pop → 加锁 → 读快照 → 已消费 → 返回），
        // 实测比同步直写还慢。
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/progress', [
                'user_id'          => $uid,
                'course_id'        => $cid,
                'chapter_id'       => 1,
                'progress_percent' => $i * 20,
                'last_position'    => $i * 200,
            ])->assertStatus(202);
        }

        Queue::assertPushed(PersistProgress::class, 1);
    }

    public function test_response_marks_merged_requests(): void
    {
        Queue::fake();
        $course = $this->makeCourse();
        $uid    = 8;
        $cid    = $course->id;

        $payload = [
            'user_id'          => $uid,
            'course_id'        => $cid,
            'chapter_id'       => 1,
            'progress_percent' => 10,
            'last_position'    => 100,
        ];

        // 第一个请求负责派发，所以 merged=false。
        $this->postJson('/api/v1/progress', $payload)
            ->assertStatus(202)
            ->assertJsonPath('data.merged', false);

        // 窗口内的后续请求被合并，merged=true，客户端据此知道自己的值
        // 不会单独落盘（但已被覆盖进快照，最终仍会写库）。
        $this->postJson('/api/v1/progress', $payload)
            ->assertStatus(202)
            ->assertJsonPath('data.merged', true);
    }

    public function test_new_window_dispatches_again_after_flag_expires(): void
    {
        Queue::fake();
        $course = $this->makeCourse();
        $uid    = 9;
        $cid    = $course->id;

        $payload = [
            'user_id'          => $uid,
            'course_id'        => $cid,
            'chapter_id'       => 1,
            'progress_percent' => 30,
            'last_position'    => 300,
        ];

        $this->postJson('/api/v1/progress', $payload)->assertStatus(202);
        Queue::assertPushed(PersistProgress::class, 1);

        // 手动删掉窗口标记，模拟窗口自然过期。
        Cache::forget(PersistProgress::windowFlagKey($uid, $cid));

        $this->postJson('/api/v1/progress', $payload)->assertStatus(202);

        // 新窗口应重新派发任务，否则数据永远没机会落盘。
        Queue::assertPushed(PersistProgress::class, 2);
    }

    /**
     * 快照在「读写之间」被更新时，任务必须释放窗口并重新派发。
     *
     * ── 这条测试曾经是假通过的（2026-12-08 修正）──
     *
     * 原写法：stash 两次后用 Cache::put 手写一份 version=999 的快照，
     * 再 new PersistProgress(..., 1)->handle()，然后断言
     *   (a) 落库是 95
     *   (b) windowFlag 不存在
     *
     * 两处都靠不住：
     *
     *   (a) handle() 读的是「当前快照」，那份被手写成 95 + version 999，
     *       所以 writtenVersion 就是 999。复核时 latest.version 也是 999，
     *       999 > 999 为 false —— 根本没进重派分支，走的是正常收尾路径。
     *       名字叫 redispatches，实际连一行重派代码都没执行。
     *
     *   (b) 更隐蔽：测试从头到尾没调过 claimWindow()（那是 Controller 的活），
     *       窗口标记压根没被创建过。断言「它不存在」恒为真 ——
     *       无论 handle() 有没有 forget，这条断言都通过。
     *       实测探针确认：handle 执行【前】windowFlag 已经是 false。
     *
     * ── 现在的写法 ──
     * 用 Cache::spy() 让快照键的两次 get 返回不同内容，精确复现
     * 「任务读到 v1 → 写库 → 复核时已是 v2」这个交错。这样才真的
     * 走进 `version > writtenVersion` 那个分支。
     */
    public function test_handle_redispatches_when_snapshot_advanced_during_write(): void
    {
        $course = $this->makeCourse();
        $uid    = 10;
        $cid    = $course->id;

        // 先用真实缓存跑一次 stash，拿到快照的真实结构（避免手搓字段漏项）
        $v1 = PersistProgress::stash($uid, $cid, [
            'chapter_id' => 1, 'progress_percent' => 40, 'last_position' => 400,
        ]);
        $snapshotV1 = Cache::get(PersistProgress::snapshotKey($uid, $cid));
        $this->assertIsArray($snapshotV1);

        // 模拟「写入期间又来了心跳」：复核时读到的是更高版本 + 更大进度
        $snapshotV2 = [
            'chapter_id'       => 1,
            'progress_percent' => 95,
            'last_position'    => 950,
            'version'          => $v1 + 5,
        ];

        Queue::fake();
        Cache::spy();
        Cache::shouldReceive('get')
            ->with(PersistProgress::snapshotKey($uid, $cid))
            ->andReturn($snapshotV1, $snapshotV2);   // 首次读 v1，复核读 v2

        (new PersistProgress($uid, $cid, $v1))->handle();

        // 本任务只负责自己读到的那份 —— 40%，不是 95%
        $row = Progress::where('user_id', $uid)->where('course_id', $cid)->first();
        $this->assertNotNull($row);
        $this->assertSame(
            40,
            (int) $row->progress_percent,
            '任务落盘的是它读到的快照；复核发现的 v2 由下一个任务处理',
        );

        // 关键：发现快照更新后必须重新派发，否则 95% 会永远留在缓存里。
        Queue::assertPushed(PersistProgress::class);

        // 并且必须释放窗口标记，让新心跳能开启下一轮
        Cache::shouldHaveReceived('forget')
            ->with(PersistProgress::windowFlagKey($uid, $cid))
            ->atLeast()->once();
    }

    public function test_invalid_payload_is_rejected(): void
    {
        $this->postJson('/api/v1/progress', [
            'user_id'          => 0,      // min:1 违反
            'course_id'        => 1,
            'progress_percent' => 200,    // max:100 违反
            'last_position'    => 0,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }
}
