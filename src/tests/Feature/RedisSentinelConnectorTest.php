<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Redis\SentinelPhpRedisConnector;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

/**
 * Redis 高可用专题 · Sentinel 客户端连接器契约
 *
 * 本文件锁定的是「客户端主节点发现」这一层的行为，而不是真实的
 * 故障转移（后者由 scripts/verify-redis-ha.sh 在 Docker 编排里做因果验证）：
 *   - Sentinel 地址串解析
 *   - 全不可达时抛明确异常，而不是静默连到旧主
 *   - 显式拒绝 Sentinel 密码（phpredis 6.3 的 RedisSentinel 不支持，
 *     不能让认证配置被静默忽略造成「以为安全其实裸奔」）
 *   - 自定义驱动已注册到 RedisManager，单节点默认驱动不受影响
 *
 * 注意：这里不连真实 Sentinel，因此无需 markTestSkipped，
 * 在任何环境都能稳定跑。
 */
class RedisSentinelConnectorTest extends TestCase
{
    // ═══════════════ 一、地址解析 ═══════════════

    public function test_parses_sentinel_host_port_pairs_with_default_port(): void
    {
        $parsed = SentinelPhpRedisConnector::parseSentinelAddresses(
            'redis-sentinel-1:26379, redis-sentinel-2 , ,redis-sentinel-3:26382'
        );

        $this->assertSame([
            ['host' => 'redis-sentinel-1', 'port' => 26379],
            ['host' => 'redis-sentinel-2', 'port' => 26379],
            ['host' => 'redis-sentinel-3', 'port' => 26382],
        ], $parsed);
    }

    public function test_empty_env_yields_empty_sentinel_list_for_single_node_mode(): void
    {
        $this->assertSame([], SentinelPhpRedisConnector::parseSentinelAddresses(''));
        $this->assertSame([], SentinelPhpRedisConnector::parseSentinelAddresses(' , , '));
    }

    // ═══════════════ 二、主节点发现的失败语义 ═══════════════

    public function test_discover_master_throws_when_no_sentinels_configured(): void
    {
        $connector = new SentinelPhpRedisConnector;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('未配置 sentinels');

        $connector->discoverMaster(['service' => 'mymaster']);
    }

    public function test_discover_master_reports_every_unreachable_sentinel(): void
    {
        $connector = new SentinelPhpRedisConnector;

        try {
            $connector->discoverMaster([
                'service'   => 'mymaster',
                'sentinels' => [
                    ['host' => '127.0.0.1', 'port' => 1],
                    ['host' => '127.0.0.1', 'port' => 2],
                ],
            ]);
            $this->fail('所有 Sentinel 都不可达时必须抛异常，不能静默返回空地址');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('127.0.0.1:1', $e->getMessage());
            $this->assertStringContainsString('127.0.0.1:2', $e->getMessage());
            $this->assertStringContainsString('[service=mymaster]', $e->getMessage());
        }
    }

    public function test_discover_master_refuses_silently_ignoring_sentinel_password(): void
    {
        $connector = new SentinelPhpRedisConnector;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('不支持 Sentinel 密码认证');

        $connector->discoverMaster([
            'service'           => 'mymaster',
            'sentinel_password' => 'secret',
            'sentinels'         => [['host' => '127.0.0.1', 'port' => 26379]],
        ]);
    }

    // ═══════════════ 三、驱动注册 ═══════════════

    public function test_sentinel_driver_is_registered_without_changing_default_driver(): void
    {
        $manager = $this->app->make('redis');
        $this->assertInstanceOf(RedisManager::class, $manager);

        $creators = new \ReflectionProperty(RedisManager::class, 'customCreators');
        $creators->setAccessible(true);
        $registered = $creators->getValue($manager);

        $this->assertSame(['phpredis-sentinel'], array_keys($registered));
        $this->assertInstanceOf(SentinelPhpRedisConnector::class, $registered['phpredis-sentinel']());

        // 框架自带的 phpredis / predis 驱动未被自定义 creator 覆盖
        $this->assertArrayNotHasKey('phpredis', $registered);
        $this->assertArrayNotHasKey('predis', $registered);
    }

    public function test_config_exposes_sentinel_keys_for_both_redis_connections(): void
    {
        foreach (['default', 'cache'] as $connection) {
            $this->assertArrayHasKey('sentinels', config("database.redis.{$connection}"));
            $this->assertSame('mymaster', config("database.redis.{$connection}.service"));
        }
    }
}
