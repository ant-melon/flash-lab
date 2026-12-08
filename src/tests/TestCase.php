<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * 测试基类。
 *
 * ⚠️ 这里有一道极其重要的护栏，不要删 ⚠️
 *
 * 事故记录（2026-12-07）：
 *   执行 php artisan config:cache 之后，Laravel 会把 database.default
 *   固化成 mysql/edu_lab 写进 bootstrap/cache/config.php。
 *   此时再跑 phpunit，phpunit.xml 里的 <env name="DB_CONNECTION" value="sqlite"/>
 *   被完全忽略（config() 直接读缓存，不看环境变量），于是
 *   RefreshDatabase 连接到「真实开发库」，执行 migrate:fresh 把
 *   6 张业务表连同 5 万条种子数据全部清空。
 *
 *   恢复花了 140 秒重播种子，期间还踩到 seeder 内存溢出（128M 不够）。
 *
 * 为什么护栏放在这里而不是文档里：
 *   文档靠人记得看；这个检查每次跑测试都会执行，忘了也拦得住。
 */
abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // 顺序很重要：先只检查配置文件存在性（不需要容器），
        // 再启动应用，最后用真实的 config() 做二次确认。
        // 配置文件检查必须最先执行 —— 它是唯一能在容器启动前拦住的时机，
        // 而且是最危险的那种情况。
        $this->guardAgainstCachedConfig();

        parent::setUp();

        $this->guardAgainstNonMemoryDatabase();
    }

    /**
     * 第三道护栏：拦住「测试在执行过程中把连接切到真实库」。
     *
     * ── 为什么前两道护栏不够（2026-12-08 事故）──
     * 前两道都只在 setUp() 时执行一次。但本项目的
     * Stage2IndexesMigrationTest 会在【测试方法体内】调用
     * Artisan::call('migrate') 和 Artisan::call('migrate:rollback')。
     *
     * Artisan::call 会通过 Console Kernel 重新 bootstrap 一次应用。
     * 如果那一刻容器环境变量（docker-compose 注入的 DB_CONNECTION=mysql
     * 优先级高于 phpunit.xml 的 <env>）赢了，这条命令就会在
     * 真实的 edu_lab 库上跑 migrate —— 一次就把 6 万行种子数据清空。
     *
     * ── 这道护栏怎么工作 ──
     * 提供 runMigrateSafely() 包装：执行前断言当前连接仍是 sqlite:memory，
     * 执行后再断言一次。任一时刻发现不是，立刻终止测试并报出明确原因，
     * 而不是让 migrate 静默跑完。
     *
     * 迁移类测试必须通过它来调用 migrate，不得直接 Artisan::call。
     */
    protected function assertStillOnMemoryDatabase(string $stage): void
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database", '');

        if ($connection !== 'sqlite' || ! str_contains($database, ':memory:')) {
            throw new RuntimeException(
                "【危险】{$stage} 时数据库连接已不是 sqlite::memory:，".
                "当前为 {$connection}/{$database}。\n".
                "继续执行会在真实库上做破坏性操作（migrate:fresh / rollback）。\n".
                '已中止。请检查：'."\n".
                '  1. phpunit.xml 的 <env name="DB_CONNECTION"> 是否还在；'."\n".
                '  2. 运行测试时是否漏了 -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory:；'."\n".
                '  3. 是否有人执行过 config:cache（先 php artisan config:clear）。'
            );
        }
    }

    /**
     * 安全执行迁移类 Artisan 命令。
     *
     * 前后各校验一次连接，中间才真正执行 —— 这样即使 Artisan::call
     * 内部重新 bootstrap 导致配置漂移，也会在命令结束后立刻被抓住，
     * 而不是等到下一个测试或人工发现数据没了。
     *
     * @param  array<string,mixed>  $parameters
     */
    protected function runMigrateSafely(string $command, array $parameters = []): void
    {
        $this->assertStillOnMemoryDatabase("执行 {$command} 之前");

        Artisan::call($command, $parameters + ['--force' => true]);

        $this->assertStillOnMemoryDatabase("执行 {$command} 之后");
    }

    /**
     * 第一道护栏：存在配置缓存就立刻终止。
     *
     * 这一步不依赖服务容器，因为此时容器还没启动。
     * 必须最先跑：配置缓存存在时，连 parent::setUp() 都可能已经
     * 按 mysql 连接初始化了数据库连接对象。
     */
    private function guardAgainstCachedConfig(): void
    {
        $configPath = dirname(__DIR__).'/bootstrap/cache/config.php';

        if (is_file($configPath)) {
            throw new RuntimeException(
                "检测到配置缓存 bootstrap/cache/config.php。\n".
                "此时 phpunit.xml 里的 DB_CONNECTION=sqlite 会被忽略，\n".
                "RefreshDatabase 将连接到真实数据库并执行 migrate:fresh（清库！）。\n\n".
                "请先执行：php artisan config:clear\n".
                '再重新运行测试。'
            );
        }
    }

    /**
     * 第二道护栏：容器启动后，用实际生效的配置做二次确认。
     *
     * 覆盖「没有配置缓存，但 .env 或环境变量把连接指向了 mysql」的情况。
     */
    private function guardAgainstNonMemoryDatabase(): void
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database", '');

        if ($connection !== 'sqlite' || ! str_contains($database, ':memory:')) {
            throw new RuntimeException(
                '测试必须运行在 sqlite::memory: 上，当前为 '.
                "{$connection}/{$database}。\n".
                '请检查 phpunit.xml 的 DB_CONNECTION 与 DB_DATABASE。'
            );
        }
    }
}
