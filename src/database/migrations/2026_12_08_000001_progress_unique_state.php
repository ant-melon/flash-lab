<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 阶段3 · progress 从「多行流水」改为「单行状态」
 *
 * 语义变更：
 *   旧：(user_id, course_id) 每次心跳 INSERT 一行 → 同一组合有 N 行历史流水
 *   新：(user_id, course_id) 唯一，一行 = 该用户在该课程的当前进度
 *
 * 为什么必须改：
 *   1. upsert 需要唯一键才能工作，否则退化为纯 INSERT，反而更糟；
 *   2. 实测 50000 行只对应 1000 个唯一组合，写放大 50 倍，
 *      进度查询要序列化 50 条 JSON 才能拿到「最新进度」；
 *   3. 业务语义上，「学习进度」本来就是状态而非事件，
 *      单行才符合真实模型。
 *
 * ⚠️ 这是破坏性变更：需要先清理重复数据，保留每个组合最新的一条。
 *    清理不可逆，online 环境应先在从库演练。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── 第 1 步：清理重复，每个 (user_id, course_id) 只留 id 最大的一条 ──
        //
        // 用 DELETE ... JOIN 子查询而不是「先 SELECT 再逐条删」：
        //   50000 行逐条删会产生 50000 次往返，几十分钟都跑不完；
        //   这条 SQL 在库内一次完成。
        //
        // 注意 MySQL 不允许在 DELETE 的子查询里直接引用同一张表，
        // 所以外面套一层派生表 t 来规避（这是 MySQL 的经典限制）。
        $duplicated = DB::table('progress')
            ->select('user_id', 'course_id')
            ->groupBy('user_id', 'course_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicated->isNotEmpty()) {
            DB::statement('
                DELETE p FROM progress p
                INNER JOIN (
                    SELECT user_id, course_id, MAX(id) AS keep_id
                    FROM progress
                    GROUP BY user_id, course_id
                ) t ON p.user_id = t.user_id
                   AND p.course_id = t.course_id
                   AND p.id < t.keep_id
            ');
        }

        // ── 第 2 步：加唯一约束 ──
        //
        // 先判断是否已存在，保证迁移可重复执行（本地反复调试时很常见）。
        if (! $this->indexExists('progress', 'uk_user_course')) {
            Schema::table('progress', function (Blueprint $table) {
                $table->unique(['user_id', 'course_id'], 'uk_user_course');
            });
        }

        // ── 第 3 步：清理阶段2 建的冗余索引 ──
        //
        // stage2 的 idx_user_course_id (user_id, course_id, id) 是为了
        // 「ORDER BY id DESC LIMIT 1」服务的。现在唯一键已保证只有一行，
        // 不再需要排序取最新，这条索引变成纯写负担（每次 INSERT 多维护一棵树）。
        //
        // 唯一索引 uk_user_course 同样能服务 WHERE user_id=? AND course_id=?，
        // 所以查询性能不受影响。
        if ($this->indexExists('progress', 'idx_user_course_id')) {
            Schema::table('progress', function (Blueprint $table) {
                $table->dropIndex('idx_user_course_id');
            });
        }
    }

    public function down(): void
    {
        // 回滚只还原结构，不还原已删除的重复数据 —— 那些数据是噪音，
        // 没有必要保留。若真需要，应从备份恢复。
        if (! $this->indexExists('progress', 'idx_user_course_id')) {
            Schema::table('progress', function (Blueprint $table) {
                $table->index(['user_id', 'course_id', 'id'], 'idx_user_course_id');
            });
        }

        if ($this->indexExists('progress', 'uk_user_course')) {
            Schema::table('progress', function (Blueprint $table) {
                $table->dropUnique('uk_user_course');
            });
        }
    }

    /**
     * 按索引名判断「这张表上」是否存在该索引，跨 MySQL / sqlite 实现。
     *
     * 与阶段2 索引迁移保持同一套口径：information_schema 是 MySQL 专有，
     * sqlite 上会抛 no such table，必须分流。
     *
     * ⚠️ sqlite 分支必须带 tbl_name 限定。enrollments 迁移也会建同名索引
     * uk_user_course，只按 name 查会误判为「已存在」而跳过。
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
