<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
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
     */
    public function test_migration_is_idempotent(): void
    {
        Artisan::call('migrate', ['--force' => true]);

        $countAfterFirst = $this->indexCount();
        $this->assertGreaterThanOrEqual(6, $countAfterFirst, '首次迁移后索引数量不足');

        // 再跑一次：应当识别出索引已存在并跳过，而不是报 Duplicate key name。
        Artisan::call('migrate', ['--force' => true]);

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
        Artisan::call('migrate', ['--force' => true]);

        $this->assertGreaterThanOrEqual(6, $this->indexCount());

        // 只回滚最后一层（就是索引迁移）。
        Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);

        $this->assertSame(
            0,
            $this->indexCount(),
            '回滚后仍有阶段2索引残留，down() 未正确清理',
        );
    }

    /**
     * 统计阶段2 六条索引在当前库里实际存在的数量。
     *
     * 按驱动分流，与迁移内部的 indexExists 保持同一套口径。
     */
    private function indexCount(): int
    {
        $names = [
            'idx_course_sort',
            'idx_user_course_id',
            'idx_user_course',
            'uk_slug',
            'idx_status_id',
            'idx_course_status',
        ];

        $driver = DB::getDriverName();
        $found = 0;

        foreach ($names as $name) {
            if ($driver === 'sqlite') {
                $exists = DB::table('sqlite_master')
                    ->where('type', 'index')
                    ->where('name', $name)
                    ->exists();
            } else {
                $exists = DB::table('information_schema.STATISTICS')
                    ->where('TABLE_SCHEMA', DB::getDatabaseName())
                    ->where('INDEX_NAME', $name)
                    ->exists();
            }

            if ($exists) {
                $found++;
            }
        }

        return $found;
    }
}
