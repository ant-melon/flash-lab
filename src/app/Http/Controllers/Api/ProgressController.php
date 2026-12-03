<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Progress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProgressController extends Controller
{
    /**
     * [阶段1缺陷] 进度上报：每次心跳一条 INSERT，直接写库。
     * 压测时 500 并发 × 每秒心跳 = MySQL 写入 QPS 飙升，成为第一个被打挂的瓶颈。
     * 阶段3 改为：客户端节流 30s + 入队 + 聚合批量 upsert。
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|min:1',
            'course_id' => 'required|integer|min:1',
            'chapter_id' => 'nullable|integer|min:1',
            'progress_percent' => 'required|integer|min:0|max:100',
            'last_position' => 'required|integer|min:0',
        ]);

        $progress = Progress::create($validated); // [阶段1缺陷] 直写库，无队列

        return response()->json(['data' => $progress], 201);
    }

    /**
     * [阶段1缺陷] 进度查询：全表扫描，无索引。
     * 阶段3 补 (user_id, course_id) 索引 + 缓存。
     */
    public function show(int $userId, int $courseId): JsonResponse
    {
        $progress = Progress::where('user_id', $userId)
            ->where('course_id', $courseId)
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $progress]);
    }
}
