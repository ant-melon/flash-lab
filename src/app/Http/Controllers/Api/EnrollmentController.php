<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Exceptions\ErrorCode;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 选课（阶段3 · ② 抢课原子性）
 *
 * ── 阶段1 的写法为什么是错的 ──
 *
 *     if (Enrollment::where(...)->exists()) { return '已选过'; }
 *     Enrollment::create([...]);
 *
 * 这是 check-then-act：查和写是两条独立语句，中间没有任何原子性保证。
 * 两个请求同时到达时，都查到「未选课」，然后都插入成功 —— 同一用户
 * 在一门课上出现两条选课记录。并发越高，重复越多。
 * （现有数据 20000 行只对应 1000 个唯一组合，就是这个 bug 的化石证据。）
 *
 * ── 三层防护，从软到硬 ──
 *
 *   ① 快速失败：先查一次。命中直接返回「已选过」。
 *      这一步不能防并发，但能把 99% 的重复请求挡在锁之外，
 *      避免无谓地去抢 redis 锁（抢锁本身也有成本）。
 *
 *   ② 分布式锁：Cache::lock 只锁「同一用户 + 同一课程」这个细粒度键，
 *      不是全局锁。不同用户抢同一门课互不阻塞，只是同一用户重复点击
 *      会被串行化 —— 这是关键的粒度选择，锁粗了吞吐直接崩。
 *
 *   ③ 唯一索引：最后一道防线。哪怕锁失效（redis 主从切换导致锁丢失、
 *      锁 TTL 提前过期、进程被 kill 没释放），数据库也会拒绝第二条。
 *      捕获 UniqueConstraintViolationException 转成业务错误，
 *      而不是让它变成 500。
 *
 * 为什么三层都要：
 *   只有 ① 有竞态；只有 ② 依赖外部组件可用性；只有 ③ 会让重复请求
 *   走完整个事务再报错（浪费资源，且错误信息是 SQL 原文）。
 *   三层叠加才是「高并发下的正确性」。
 */
class EnrollmentController extends Controller
{
    /**
     * 锁的持有上限（秒）。
     *
     * 选课事务本身是毫秒级的，这个值只是「进程崩溃后锁多久自动释放」的
     * 保险丝。取得太大 → 崩了之后用户要等很久；太小 → 事务还没完锁就
     * 过期，失去保护。10 秒对单条选课事务是充裕的。
     */
    private const LOCK_TTL = 10;

    /**
     * 抢锁的最长等待时间（秒）。
     *
     * 同一用户重复点击时，后到的请求等前一个完成即可（毫秒级），
     * 等不到说明系统异常，直接返回「请稍后重试」，不要无限阻塞
     * 占用 PHP-FPM 进程 —— 每个被阻塞的 worker 都是被浪费的并发容量。
     */
    private const LOCK_WAIT = 3;

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id'   => 'required|integer|min:1|exists:users,id',
            'course_id' => 'required|integer|min:1|exists:courses,id',
        ]);

        $userId   = (int) $validated['user_id'];
        $courseId = (int) $validated['course_id'];

        // ── ① 快速失败：把明显的重复请求挡在锁之外 ──
        if ($this->alreadyEnrolled($userId, $courseId)) {
            throw new BusinessException(
                ErrorCode::ENROLLMENT_ALREADY_EXISTS,
                '你已经选过这门课了',
                409,
                ['user_id' => $userId, 'course_id' => $courseId],
            );
        }

        // ── ② 分布式锁：只串行化「同一用户 + 同一课程」 ──
        //
        // 锁键的粒度是整个设计的关键：用 user:course 而不是 course，
        // 否则一门热门课会把所有选它的用户全部串行化，吞吐直接降到 1。
        $lock = Cache::lock("enroll:{$userId}:{$courseId}", self::LOCK_TTL);

        try {
            return $lock->block(self::LOCK_WAIT, function () use ($userId, $courseId) {
                return $this->enroll($userId, $courseId);
            });
        } catch (LockTimeoutException $e) {
            // 等了几秒还没拿到锁，说明前一个请求卡住了。
            // 不重试、不静默成功 —— 让客户端知道「没选上」，它才会重试。
            throw new BusinessException(
                ErrorCode::ENROLLMENT_BUSY,
                '选课请求处理中，请稍后重试',
                409,
                ['user_id' => $userId, 'course_id' => $courseId],
                $e,
            );
        }
    }

    /**
     * 持锁后执行的实际选课逻辑。
     *
     * 注意：这里再查一次是否已选（double-check）。前一次检查在锁外，
     * 到拿到锁这段时间里，可能有另一个请求已经完成了选课。
     * 这行检查是「锁内二次确认」，不能省。
     */
    private function enroll(int $userId, int $courseId): JsonResponse
    {
        if ($this->alreadyEnrolled($userId, $courseId)) {
            throw new BusinessException(
                ErrorCode::ENROLLMENT_ALREADY_EXISTS,
                '你已经选过这门课了',
                409,
                ['user_id' => $userId, 'course_id' => $courseId],
            );
        }

        try {
            // ── ③ 唯一索引兜底 ──
            //
            // 用 insert + 捕获唯一约束冲突，而不是 upsert：
            //   upsert 在重复时会静默更新，调用方分不清「新选」和「已选」；
            //   insert 让数据库明确报错，我们才能返回正确的 409 语义。
            $enrollment = Enrollment::create([
                'user_id'     => $userId,
                'course_id'   => $courseId,
                'status'      => 1,
                'enrolled_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // 锁失效情况下的兜底：数据库拒绝了重复写入。
            // 这不是 500 —— 业务结果很明确：已经选过了。
            Log::warning('enrollment.unique_violation', [
                'user_id'   => $userId,
                'course_id' => $courseId,
                'hint'      => '锁未生效，唯一索引兜底',
            ]);

            throw new BusinessException(
                ErrorCode::ENROLLMENT_ALREADY_EXISTS,
                '你已经选过这门课了',
                409,
                ['user_id' => $userId, 'course_id' => $courseId],
                $e,
            );
        }

        return response()->json([
            'data' => [
                'id'          => $enrollment->id,
                'user_id'     => $userId,
                'course_id'   => $courseId,
                'enrolled_at' => $enrollment->enrolled_at?->toIso8601String(),
            ],
        ], 201);
    }

    private function alreadyEnrolled(int $userId, int $courseId): bool
    {
        // 命中 uk_user_course 唯一索引，等值查询，O(log n)。
        return Enrollment::where('user_id', $userId)
            ->where('course_id', $courseId)
            ->exists();
    }
}
