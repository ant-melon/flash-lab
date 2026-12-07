<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Exceptions\ErrorCode;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\CourseCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    public function __construct(
        private readonly CourseCacheService $courseCache,
    ) {}

    /**
     * 课程列表。
     *
     * 阶段2 说明：这里【没有】加缓存。
     * 原因：分页 + status 的组合会形成大量不同 key（page×status×per_page），
     *      命中率低，反而白占 Redis 内存；而且列表数据本身变化频率高于详情。
     *      真正的收益在详情页（热点集中），所以阶段2 只缓存详情。
     *
     * status 已加索引（courses.idx_status_id），status 过滤不再全表扫。
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->input('per_page', 20), 100);

        $courses = Course::query()
            ->when($request->input('status'), fn ($q, $v) => $q->where('status', $v))
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $courses->items(),
            'meta' => [
                'current_page' => $courses->currentPage(),
                'total' => $courses->total(),
                'per_page' => $courses->perPage(),
            ],
        ]);
    }

    /**
     * 课程详情（含章节）。
     *
     * 阶段2 改造：
     *   1. 走 CourseCacheService，逻辑过期 + 互斥重建；
     *   2. 缓存未命中时用 with('chapters') 预加载，把 N+1 压到固定 2 条 SQL；
     *   3. 命中缓存时完全不碰 MySQL。
     *
     * 「开/关缓存」通过 config('features.course_cache_enabled') 控制，
     * 用于对照实验隔离缓存的独立贡献（关闭时等价于阶段 1 的实现）。
     * 注意读的是 config() 而不是 env()：config:cache 之后 env() 返回 null。
     */
    public function show(int $id): JsonResponse
    {
        if (! config('features.course_cache_enabled')) {
            // 对照实验用：不经过缓存，直接查库（等价阶段 1 行为，
            // 但保留 with('chapters') 预加载，避免把 N+1 和缓存两个变量混在一起）
            $course = Course::query()
                ->with(['chapters' => fn ($q) => $q->orderBy('sort_order')])
                ->find($id);

            // 抛业务异常而不是就地 return，响应格式由 ApiExceptionRenderer 统一决定。
            // 好处：以后要给 404 加 request_id、加日志、改文案，只改一处。
            if ($course === null) {
                throw new BusinessException(
                    ErrorCode::COURSE_NOT_FOUND,
                    '课程不存在',
                    404,
                    ['course_id' => $id],
                );
            }

            return response()->json(['data' => $course->toArray()]);
        }

        $data = $this->courseCache->getCourseDetail($id);

        if ($data === null) {
            throw new BusinessException(
                ErrorCode::COURSE_NOT_FOUND,
                '课程不存在',
                404,
                ['course_id' => $id],
            );
        }

        return response()->json(['data' => $data]);
    }
}
