<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 阶段2 · 补齐六条查询索引（ID: 2026_12_03_000010）
 *
 * 背景：
 *   阶段1 的迁移表刻意不带任何索引，用来暴露全表扫描的基线。阶段2 通过
 *   docker/migrations/stage2-indexes.sql 手工补了六条索引，但那份 SQL
 *   游离在 migration 之外 —— 任何人 clone 后执行标准的
 *   `php artisan migrate --seed`，拿到的仍然是无索引的 v1 状态。
 *
 * 本迁移把同一份索引定义纳回版本管理，保证环境可复现。
 * 语义与 stage2-indexes.sql 完全等价，两边不会形成两套真相。
 *
 * 幂等性：
 *   使用 hasIndex() / hasTable() 判断后再建，重复执行不会报 1061。
 *   注意 hasIndex 接收的是「列名数组」，不是索引名 —— 这是 Laravel
 *   与原生 SQL 在语义上的差异，用错会导致误判。
 *
 * 依赖：
 *   前置迁移 2026_12_03_000001 ~ 000006 必须先跑完（表已存在）。
 */
return new class extends Migration
{
    /**
     * 索引清单，集中声明便于核对与文档引用。
     *
     * 每条都对应一个具体的慢查询，不是「顺手加的」：
     *   chapters    idx_course_sort      (course_id, sort_order)
     *     → ORDER BY sort_order 免 filesort（课程详情页章节列表）
     *
     *   progress    idx_user_course_id   (user_id, course_id, id)
     *     → ORDER BY id DESC LIMIT 1 走索引反向扫（进度查询，收益最大）
     *
     *   enrollments idx_user_course      (user_id, course_id)
     *     → 判断「是否已选课」免全表扫
     *
     *   courses     uk_slug              (slug) UNIQUE
     *     → slug 查询走 const，同时用唯一约束兜住脏数据
     *
     *   courses     idx_status_id        (status, id)
     *     → 课程列表 分页 + 排序
     *
     *   live_rooms  idx_course_status    (course_id, status)
     *     → 按课程筛直播场次
     */
    private array $indexes = [
        ['chapters',    'idx_course_sort',    ['course_id', 'sort_order'],          false],
        ['progress',    'idx_user_course_id', ['user_id', 'course_id', 'id'],       false],
        ['enrollments', 'idx_user_course',    ['user_id', 'course_id'],             false],
        ['courses',     'uk_slug',            ['slug'],                             true],
        ['courses',     'idx_status_id',      ['status', 'id'],                     false],
        ['live_rooms',  'idx_course_status',  ['course_id', 'status'],              false],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $name, $columns, $unique]) {
            // 表不存在说明前置迁移没跑，直接跳过而不是让整个迁移崩掉。
            // 这种「宽松跳过」是刻意的：本迁移只负责补索引，不负责建表。
            if (! Schema::hasTable($table)) {
                continue;
            }

            // hasIndex 传列名数组，判断该组合是否已有索引（不论索引名）。
            // SQL 版本用 information_schema.STATISTICS 查 INDEX_NAME，
            // 两者判定口径略有差异：这里更宽松，只要该列组合有索引就跳过。
            if (Schema::hasIndex($table, $columns)) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($columns, $name, $unique) {
                $unique
                    ? $t->unique($columns, $name)
                    : $t->index($columns, $name);
            });
        }
    }

    /**
     * 回滚：只删本迁移建的六条索引，不动表结构与数据。
     *
     * 注意 dropIndex 需要「索引名」而不是列名 —— 与 hasIndex 的口径相反，
     * 这是 Laravel Schema Builder 的历史遗留，容易踩。
     */
    public function down(): void
    {
        foreach ($this->indexes as [$table, $name, $columns, $unique]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            // 先确认索引确实存在再删，避免回滚时因缺少索引而报错。
            if (! $this->indexExists($table, $name)) {
                continue;
            }

            // uk_slug 是唯一索引，但 dropIndex 对两者通用（底层都是 ALTER TABLE DROP INDEX）。
            Schema::table($table, function (Blueprint $t) use ($name) {
                $t->dropIndex($name);
            });
        }
    }

    /**
     * 按索引名精确判断是否存在（跨数据库实现）。
     *
     * 为什么不用 Schema::hasIndex：它按列名判定，如果别的索引碰巧覆盖
     * 相同的列组合，hasIndex 会返回 true 但索引名不同，导致 down() 漏删。
     * 回滚必须按名字精确匹配。
     *
     * 为什么不用 information_schema：那是 MySQL 专有表，测试环境用
     * sqlite :memory: 时会直接抛 "no such table"，让 rollback 崩掉。
     * 这里按驱动分流，两条分支语义一致。
     */
    private function indexExists(string $table, string $index): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            // sqlite 的索引信息在这个伪表里，name 即索引名。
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
