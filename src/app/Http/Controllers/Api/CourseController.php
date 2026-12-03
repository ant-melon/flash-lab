<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    /**
     * [阶段1缺陷] 课程列表：全表扫描 + 无缓存 + 无索引过滤。
     * 阶段2 改为 Cache::remember 缓存热门课程，status 加索引。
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
     * [阶段1缺陷] 课程详情：N+1 查询（章节单独查，无预加载、无缓存）。
     * 阶段2 用 with('chapters') + Redis 逻辑过期缓存。
     */
    public function show(int $id): JsonResponse
    {
        $course = Course::findOrFail($id);
        $chapters = Chapter::where('course_id', $id)
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'data' => array_merge($course->toArray(), ['chapters' => $chapters->toArray()]),
        ]);
    }
}
