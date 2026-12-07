<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\PersistProgress;
use App\Models\Progress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProgressController extends Controller
{
    /**
     * 进度上报。
     *
     * ── 阶段1 缺陷（保留在 features.progress_async_enabled=false 的分支里）──
     * 每次心跳一条 INSERT，同步等 MySQL 落盘。100 并发 × 每秒心跳 = 每秒
     * 上千次单行写入，且同一 (user_id, course_id) 反复插入造成 50 倍写放大。
     *
     * ── 阶段3 优化 ──
     *   1. 只把进度写进缓存快照（一次 redis SET），不等 MySQL；
     *   2. 延迟 merge_window 秒后再派发 Job 落盘；
     *   3. 窗口内同一用户的连续心跳覆盖同一份快照，只在最后写一次库。
     *
     * 为什么用 delay 而不是「立刻入队 + 消费时合并」：
     *   立刻入队时任务已经躺在队列里了，worker 随时可能消费掉第一条，
     *   后续心跳来不及合并。delay 把消费时间推到窗口末尾，合并窗口才成立。
     *
     * 代价：写入延迟 merge_window 秒。视频进度场景完全无感，
     *      但若业务要求「刷新即见」，需要把窗口调到 0 并接受写放大。
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id'           => 'required|integer|min:1',
            'course_id'         => 'required|integer|min:1',
            'chapter_id'        => 'nullable|integer|min:1',
            'progress_percent'  => 'required|integer|min:0|max:100',
            'last_position'     => 'required|integer|min:0',
        ]);

        $userId   = (int) $validated['user_id'];
        $courseId = (int) $validated['course_id'];

        // ── 回退分支：同步直写，用于压测对照 ──
        if (! config('features.progress_async_enabled')) {
            $progress = Progress::create($validated);

            return response()->json(['data' => $progress], 201);
        }

        // ── 阶段3：写快照 + 延迟落盘 ──
        $payload = [
            'chapter_id'       => isset($validated['chapter_id']) ? (int) $validated['chapter_id'] : null,
            'progress_percent' => (int) $validated['progress_percent'],
            'last_position'    => (int) $validated['last_position'],
        ];

        $version = PersistProgress::stash($userId, $courseId, $payload);

        $window = (int) config('features.progress_merge_window', 3);

        // ── 只有窗口内的第一个请求负责派发任务 ──
        //
        // 这一行是整个合并机制的核心。若不判断，50 并发 × 每秒心跳会产生
        // 海量任务，每个任务 pop 出来、加锁、读快照、发现已被消费、再返回 ——
        // 纯空转，实测比同步直写还慢（72 req/s vs 93 req/s）。
        //
        // 判断之后，一个窗口只有一个任务，其余请求只是覆盖快照（一次 redis SET），
        // 合并率才真正等于「心跳次数 / 任务数」。
        $isFirstInWindow = PersistProgress::claimWindow($userId, $courseId);

        if ($isFirstInWindow) {
            PersistProgress::dispatch($userId, $courseId, $version)
                ->delay(now()->addSeconds($window));
        }

        // 202 而非 201：语义上是「已受理，尚未落盘」。
        // 返回 ack 与 merge_window 让客户端知道数据何时可查，
        // 也方便压测脚本核对 —— 不需要它去轮询数据库。
        return response()->json([
            'data' => [
                'accepted'     => true,
                'merge_window' => $window,
                'merged'       => ! $isFirstInWindow,
                'user_id'      => $userId,
                'course_id'    => $courseId,
            ],
        ], 202);
    }

    /**
     * 进度查询。
     *
     * ── 阶段1 缺陷 ──
     * 全表扫描 + get() 返回全部历史行，客户端还得自己取最后一条。
     *
     * ── 阶段3 ──
     * progress 已改为 (user_id, course_id) 唯一，一个组合只有一行，
     * 用 first() 命中 uk_user_course 唯一索引，直接取到当前状态。
     *
     * 注意：若上报后立刻查询，可能还没到 merge_window 的落盘时间，
     * 此时会拿到「上一次落盘的值」。这是异步化的固有 trade-off，
     * 前端应把本地进度作为即时展示、接口结果作为最终一致对账。
     */
    public function show(int $userId, int $courseId): JsonResponse
    {
        $progress = Progress::where('user_id', $userId)
            ->where('course_id', $courseId)
            ->first();

        if ($progress === null) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => $progress]);
    }
}
