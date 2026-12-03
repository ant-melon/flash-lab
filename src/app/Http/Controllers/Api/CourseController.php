<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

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
     * 依赖注入用构造器（服务只初始化一次，比每次方法调用时解析更省），
     * $id 作为路由参数由框架按位置注入，单独保留在方法签名里。
     */
    public function show(int $id): JsonResponse
    {
        $data = $this->courseCache->getCourseDetail($id);

        if ($data === null) {
            return response()->json(['message' => '课程不存在'], 404);
        }

        return response()->json(['data' => $data]);
    }
}
