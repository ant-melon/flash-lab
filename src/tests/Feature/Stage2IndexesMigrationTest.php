<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 阶段2 · 索引迁移的幂等性与可回滚性
 *
 * 为什么单独测这个迁移：
 *   这份迁移的意义就是「让 clone 下来的人能复现 v2 的索引状态」。
 *   如果 up() 在已有索引时报 1061，或者 down() 在 sqlite 上崩掉，
 *   它就退化成一个装饰品 —— 而这类问题恰恰不会在
 *   「本机已经手工跑过 SQL」的环境里暴露。
 *
 * 本测试不依赖 RefreshDatabase 的自动回滚，而是显式调用 migrate /
 * rollback，覆盖两条真实代码路径。
 */
class Stage2IndexesMigrationTest extends TestCase
{
    /**
     * up() 必须是幂等的：跑两次不报错，索引数量不变。
     *
     * 注意这里不用 RefreshDatabase —— 我们需要控制迁移的执行时机，
     * 由测试自己决定什么时候跑 up / down。
     *
     * ⚠️ 不能用「全库索引数 >= 6」来断言。阶段3 的两份迁移会改写阶段2
     * 的成果（删掉 progress.idx_user_course_id、把 enrollments.idx_user_course
     * 换成唯一索引），因此跑完全部迁移后阶段2 的六条只剩四条。
     * 正确做法是只看「阶段2 的 down() 能否清理干净、up() 能否补齐」，
     * 而不是数全库总共几条。
     */
    public function test_migration_is_idempotent(): void
    {
        // ⚠️ 必须用 runMigrateSafely 而不是裸 Artisan::call('migrate')。
        // 原因见 tests/TestCase.php 的第三道护栏注释：
        // Artisan::call 会重新 bootstrap 应用，若此刻连接被容器环境变量
        // 指到 mysql，这条命令就会在真实库上跑 migrate 并清空数据
        // （2026-12-08 已发生一次，6 万行种子数据丢失）。
        $this->runMigrateSafely('migrate');

        // 先回滚掉阶段2 这份迁移，回到「索引未建」的干净状态。
        $this->rollbackStage2Indexes();

        // 阶段3 会把 enrollments 的 (user_id, course_id) 换成唯一索引，
        // 列组合不变、名字变了，因此它「接管」了阶段2 的这一条。
        // 回滚阶段2 不会（也不该）删掉它 —— 那是阶段3 的资产。
        $this->assertSame(
            1,
            $this->indexCount(),
            '回滚阶段2 后只应剩下阶段3 接管的 enrollments 唯一索引',
        );

        // 只重跑阶段2 这一份 —— 不跑阶段3。
        // 阶段3 会删掉 progress.idx_user_course_id（唯一键上线后它成了纯写负担），
        // 如果连带跑了阶段3，「六条索引」这个断言就必然失败，但那不是回归。
        $this->runMigrateSafely('migrate', [
            '--path' => 'database/migrations/2026_12_03_000010_add_stage2_indexes.php',
        ]);

        $countAfterFirst = $this->indexCount();
        $this->assertSame(6, $countAfterFirst, '首次迁移后应建出六条索引');

        // 再跑一次：应当识别出索引已存在并跳过，而不是报 Duplicate key name。
        $this->runMigrateSafely('migrate', [
            '--path' => 'database/migrations/2026_12_03_000010_add_stage2_indexes.php',
        ]);

        $this->assertSame(
            $countAfterFirst,
            $this->indexCount(),
            '重复执行迁移后索引数量发生变化，幂等性被破坏',
        );
    }

    /**
     * down() 必须能在当前数据库驱动上跑通，并删掉自己建的索引。
     *
     * 这条是专门为「sqlite 不支持 information_schema」这个坑设的护栏：
     * 一旦有人把跨驱动分支改回裸 information_schema 查询，
     * 这个测试会立刻失败，而不是等到 CI 的 rollback 步骤才炸。
     */
    public function test_migration_can_be_rolled_back(): void
    {
        $this->runMigrateSafely('migrate');

        $this->rollbackStage2Indexes();

        // 同上：enrollments 的唯一索引由阶段3 接管，回滚阶段2 后它仍在。
        $this->assertSame(
            1,
            $this->indexCount(),
            '回滚阶段2 后应只剩阶段3 接管的 enrollments 唯一索引，不得有其它残留',
        );
    }

    /**
     * 只回滚阶段2 的索引迁移，不影响其它迁移。
     *
     * 用直接在迁移表里定位的方式而不是 --step=1：后者假定阶段2 就是
     * 最后一个迁移，一旦后面新增迁移，这里就会回滚错对象。
     */
    private function rollbackStage2Indexes(): void
    {
        $migration = '2026_12_03_000010_add_stage2_indexes';

        if (! DB::table('migrations')->where('migration', $migration)->exists()) {
            return;
        }

        // rollback 同样是破坏性操作，必须走安全包装（原因见 TestCase 第三道护栏）。
        $this->runMigrateSafely('migrate:rollback', [
            '--path' => 'database/migrations/'.$migration.'.php',
        ]);
    }

    /**
     * 统计阶段2 六条索引在当前库里实际存在的数量。
     *
     * 按「表 → 列组合」匹配而不是按索引名：阶段3 会把 enrollments 的
     * idx_user_course 换成唯一索引（名字也变了），但「这条索引位」依然存在。
     * 按名字数会把改名当成「索引消失」，制造假失败。
     *
     * 列顺序敏感：(user_id, course_id) 与 (course_id, user_id) 是不同的索引。
     */
    private function indexCount(): int
    {
        $expected = [
            ['chapters',    ['course_id', 'sort_order']],
            ['progress',    ['user_id', 'course_id', 'id']],
            ['enrollments', ['user_id', 'course_id']],
            ['courses',     ['slug']],
            ['courses',     ['status', 'id']],
            ['live_rooms',  ['course_id', 'status']],
        ];

        // 表 => 已有的列组合集合
        $actual = $this->indexedColumnSets();

        $found = 0;
        foreach ($expected as [$table, $columns]) {
            if (isset($actual[$table]) && in_array(implode(',', $columns), $actual[$table], true)) {
                $found++;
            }
        }

        return $found;
    }

    /**
     * 收集当前库所有索引的 (表 => [列组合字符串, ...])。
     *
     * @return array<string, list<string>>
     */
    private function indexedColumnSets(): array
    {
        $sets = [];

        if (DB::getDriverName() === 'sqlite') {
            foreach (DB::select("SELECT name, tbl_name FROM sqlite_master WHERE type='index'") as $idx) {
                // sqlite 的列顺序要从 PRAGMA 里按 seqno 取，
                // 直接读 sqlite_master.sql 会因为 DDL 格式差异而脆弱。
                $cols = [];
                foreach (DB::select('PRAGMA index_info('.DB::getPdo()->quote($idx->name).')') as $info) {
                    $cols[(int) $info->seqno] = $info->name;
                }
                ksort($cols);
                $sets[$idx->tbl_name][] = implode(',', $cols);
            }

            return $sets;
        }

        // MySQL：按 INDEX_NAME 分组、按 SEQ_IN_INDEX 排序才能还原列顺序。
        $rows = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->orderBy('TABLE_NAME')
            ->orderBy('INDEX_NAME')
            ->orderBy('SEQ_IN_INDEX')
            ->get(['TABLE_NAME', 'INDEX_NAME', 'COLUMN_NAME']);

        foreach ($rows as $row) {
            $sets[$row->TABLE_NAME][$row->INDEX_NAME][] = $row->COLUMN_NAME;
        }

        return array_map(
            fn (array $byIndex) => array_values(array_map(
                fn (array $cols) => implode(',', $cols),
                $byIndex,
            )),
            $sets,
        );
    }
}
