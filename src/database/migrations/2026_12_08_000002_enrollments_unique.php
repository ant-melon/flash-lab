<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 阶段3 · enrollments 加唯一约束（抢课原子性的最后一道防线）
 *
 * 为什么单靠应用层的「先查后插」不够：
 *   两个请求同时进来，都查到「未选课」，然后都执行 INSERT ——
 *   check-then-act 的经典竞态，中间没有原子性。
 *   应用层加 Cache::lock 能把并发窗口收窄，但锁有失效风险
 *   （redis 主从切换、锁过期、进程被 kill），唯一索引才是硬约束：
 *   哪怕所有应用层防护全失效，数据库也会拒绝第二条重复记录。
 *
 * 为什么去掉 idx_user_course 换成 uk_enrollments_user_course：
 *   唯一索引本身就能服务 WHERE user_id=? AND course_id=? 的等值查询，
 *   再留一条普通索引纯属重复维护（每次写入多一棵 B+ 树）。
 *
 * ⚠️ 破坏性：现有数据 20000 行只对应 1000 个唯一组合（20 倍写放大），
 *    必须先清理重复才能加唯一索引，否则索引创建直接失败。
 *    清理保留每个组合 id 最大的一条（即最后一次选课记录）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── 第 1 步：清理重复，每个 (user_id, course_id) 只留 id 最大的一条 ──
        //
        // MySQL 不允许在 DELETE 的子查询里直接引用目标表，所以外面套一层
        // 派生表 t 规避。这样能在库内一次完成，不用逐行往返。
        $duplicated = DB::table('enrollments')
            ->select('user_id', 'course_id')
            ->groupBy('user_id', 'course_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicated) {
            DB::statement('
                DELETE e FROM enrollments e
                INNER JOIN (
                    SELECT user_id, course_id, MAX(id) AS keep_id
                    FROM enrollments
                    GROUP BY user_id, course_id
                ) t ON e.user_id = t.user_id
                   AND e.course_id = t.course_id
                   AND e.id < t.keep_id
            ');
        }

        // ── 第 2 步：加唯一约束 ──
        if (! $this->indexExists('enrollments', 'uk_enrollments_user_course')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->unique(['user_id', 'course_id'], 'uk_enrollments_user_course');
            });
        }

        // ── 第 3 步：删掉被唯一索引完全覆盖的普通索引 ──
        if ($this->indexExists('enrollments', 'idx_user_course')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->dropIndex('idx_user_course');
            });
        }
    }

    public function down(): void
    {
        // 只还原结构，不还原已删除的重复行（那些是噪音）。需要时从备份恢复。
        if (! $this->indexExists('enrollments', 'idx_user_course')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->index(['user_id', 'course_id'], 'idx_user_course');
            });
        }

        if ($this->indexExists('enrollments', 'uk_enrollments_user_course')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->dropUnique('uk_enrollments_user_course');
            });
        }
    }

    /**
     * 按索引名判断「这张表上」是否存在该索引，跨 MySQL / sqlite 实现。
     *
     * ⚠️ 必须同时限定表名。progress 迁移也建了一个叫 uk_enrollments_user_course 的索引，
     * 只按 name 查会在 sqlite 上误判为「已存在」而跳过建索引 ——
     * 这个 bug 曾让 enrollments 的唯一约束静默缺失，测试才发现。
     */
    private function indexExists(string $table, string $index): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return DB::table('sqlite_master')
                ->where('type', 'index')
                ->where('name', $index)
                ->where('tbl_name', $table)
                ->exists();
        }

        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->exists();
    }
};
