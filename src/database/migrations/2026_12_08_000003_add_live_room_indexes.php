<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [阶段3] 补 live_rooms 的「正在直播」查询索引
     *
     * ── 已经有的，别再建 ──
     *
     * 阶段2 的 2026_12_03_000010 已经建了 idx_course_status (course_id, status)。
     * 它的最左前缀是 course_id，所以「按 course_id 查」完全能命中它 ——
     * 不需要再单独建一个 (course_id) 单列索引。
     *
     * 冗余索引不是「多一层保险」，而是实实在在的成本：
     *   1. 每次 INSERT/UPDATE/DELETE 都要多维护一棵 B+ 树；
     *   2. 优化器要在多个候选索引间做代价比较，多一个选择反而可能选错；
     *   3. 占用 buffer pool，挤掉真正有用的页缓存；
     *   4. 让 EXPLAIN 结果变复杂，排查时容易误判。
     *
     * （初版这里建过 idx_live_rooms_course，实测 show index 发现与
     *   idx_course_status 前缀重复，已删除。留此注释避免后人再犯。）
     *
     * ── 为什么还需要新索引 ──
     *
     * 阶段2 的 (course_id, status) 服务的是「某门课有哪些直播场次」，
     * 首列是 course_id。而弹幕场景的查询是「所有正在直播的房间，按开播
     * 时间排序」：
     *
     *     WHERE status = 1 ORDER BY starts_at
     *
     * 这个查询用不上 idx_course_status（首列 course_id 不在条件里），
     * 只能走全表扫描 + filesort。直播间数量增长后（每门课每周一场），
     * 这个列表接口会成为房间列表页的瓶颈。
     *
     * (status, starts_at) 复合索引同时解决两件事：
     *   - status 等值过滤，直接定位到「直播中」的那一小段；
     *   - starts_at 在索引内天然有序，ORDER BY 不再需要 filesort。
     *
     * 注意 status 只有 0/1/2 三个取值，单列索引选择性很差（区分度低），
     * 这也是必须把 starts_at 一起放进复合索引的原因 ——
     * 光靠 status 定位到「三分之一的行」，优化器很可能直接放弃索引
     * 去全表扫。加上排序字段后，索引才有「避免排序」这个额外收益。
     */
    public function up(): void
    {
        Schema::table('live_rooms', function (Blueprint $table) {
            // 先确认不重复：显式判断比「靠命名不同蒙混过关」安全。
            // 迁移可能在任何环境重跑（比如本地开发库被重置），
            // 与其让它在 MySQL 上抛 Duplicate key name，不如自己跳过。
            if (! $this->indexExists('live_rooms', 'idx_live_rooms_status_start')) {
                $table->index(['status', 'starts_at'], 'idx_live_rooms_status_start');
            }
        });
    }

    public function down(): void
    {
        Schema::table('live_rooms', function (Blueprint $table) {
            if ($this->indexExists('live_rooms', 'idx_live_rooms_status_start')) {
                $table->dropIndex('idx_live_rooms_status_start');
            }
        });
    }

    /**
     * 判断索引是否已存在。
     *
     * 不用 Schema::hasIndex()：那个方法在新版 Laravel 里才有，
     * 而且不同驱动（sqlite / mysql）行为不一致。
     * 直接查 information_schema 虽然笨，但在 MySQL 上是确定的。
     *
     * 注意 sqlite 没有 information_schema。测试环境用的是 sqlite 内存库，
     * 所以这里要按驱动分支 —— 否则跑测试会直接崩在 SQL 语法上。
     */
    private function indexExists(string $table, string $index): bool
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $result = $connection->select(
                "SELECT name FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=?",
                [$table, $index],
            );

            return $result !== [];
        }

        $result = $connection->select(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
             LIMIT 1',
            [$table, $index],
        );

        return $result !== [];
    }
};
