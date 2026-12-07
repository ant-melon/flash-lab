<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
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
