<?php

declare(strict_types=1);

namespace App\Redis;

use Illuminate\Redis\Connectors\PhpRedisConnector;
use RedisSentinel;
use RuntimeException;
use Throwable;

/**
 * 支持 Redis Sentinel 主节点自动发现的 phpredis 连接器。
 *
 * ── 为什么需要这个类 ──
 * Laravel 12 自带的 PhpRedisConnector 只支持「直连固定 host:port」和
 * 「RedisCluster」，没有 Sentinel 支持。而 Sentinel 模式下主节点会在
 * 故障转移后漂移，Docker 网络别名（redis-master）不会跟着漂移 ——
 * 客户端如果继续直连固定地址，就会连到已降级的旧主，报
 * "READONLY You can't write against a read only replica"。
 *
 * ── 实现思路 ──
 * 继承 PhpRedisConnector，只覆盖 establishConnection()：
 *   1. 遍历配置的 Sentinel 地址，用 phpredis 6.x 的 RedisSentinel::getMasterAddrByName()
 *      查询当前主节点的真实 host:port；
 *   2. 把结果覆盖到 config 的 host/port，再把剩余工作交回父类
 *      （超时、重试、认证、select DB、prefix、backoff 全部原样复用）。
 *
 * 关键点：PhpRedisConnector::connect() 把创建客户端的逻辑包成闭包传给
 * PhpRedisConnection，连接断开时 reconnect() 会重新执行这个闭包。
 * 因为闭包最终调的是我们覆盖后的 establishConnection()，所以【重连时
 * 会重新向 Sentinel 询问新主】—— 这正是故障转移后应用能自动恢复的原因，
 * 业务代码一行都不用改。
 *
 * ⚠️ 边界：已经建立且一直健康的 TCP 连接不会被主动断开，Sentinel 发来的
 * +switch-master 事件不会推送到应用侧。故障转移瞬间，正在使用的长连接
 * （如 Octane / queue:work 的持久连接）可能还会打向旧主，直到下一次
 * 命令报错触发重连。详见 docs/专题-Redis高可用.md §6。
 *
 * 依赖：phpredis >= 6.0（提供 \RedisSentinel 类）；本项目 Dockerfile
 * `pecl install redis` 实测为 6.3.0。
 */
class SentinelPhpRedisConnector extends PhpRedisConnector
{
    /**
     * 解析 REDIS_SENTINELS 环境变量（host:port,host:port,...）。
     *
     * 放在连接器里而不是 config/database.php 里写死闭包，是为了让
     * config:cache 能正常序列化纯数组，同时这段解析逻辑可以被单元测试覆盖。
     *
     * @return array<int, array{host: string, port: int}>
     */
    public static function parseSentinelAddresses(string $raw): array
    {
        $servers = [];

        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            [$host, $port] = array_pad(explode(':', $entry, 2), 2, '26379');
            $host = trim($host);

            if ($host === '') {
                continue;
            }

            $servers[] = ['host' => $host, 'port' => (int) $port];
        }

        return $servers;
    }

    /**
     * 建立到当前主节点的连接。
     *
     * @param  \Redis  $client
     * @param  array<string, mixed>  $config
     */
    protected function establishConnection($client, array $config): void
    {
        $master = $this->discoverMaster($config);

        parent::establishConnection($client, array_merge($config, [
            'host' => $master['host'],
            'port' => $master['port'],
        ]));
    }

    /**
     * 向一组 Sentinel 询问指定服务名的当前主节点地址。
     *
     * 逐个尝试而不是只连第一个：Sentinel 自身也可能宕机，
     * 只要还有一个 Sentinel 在线且达成法定人数，就能拿到主节点地址。
     * 全部失败时抛出带每个节点错误详情的异常，便于排障。
     *
     * @param  array<string, mixed>  $config
     * @return array{host: string, port: int}
     *
     * @throws RuntimeException 所有 Sentinel 都不可达或未形成有效主节点时
     */
    public function discoverMaster(array $config): array
    {
        $service  = (string) ($config['service'] ?: 'mymaster');
        $password = $config['sentinel_password'] ?? null;
        $errors   = [];

        // phpredis 6.3.0 的 \RedisSentinel 只接受 host / port / persistent，
        // 不支持 timeout 与 password 选项（传了会触发 "Skip unknown option" 警告
        // 并静默忽略）。若有认证需求，绝不能假装生效，直接显式报错。
        if (is_string($password) && $password !== '') {
            throw new RuntimeException(
                '当前 phpredis 的 RedisSentinel 不支持 Sentinel 密码认证；'
                .'请为 Sentinel 配置无密码内网访问，或改用支持认证的代理/云托管实例'
            );
        }

        foreach ($config['sentinels'] ?? [] as $sentinel) {
            $host = is_array($sentinel) ? ($sentinel['host'] ?? null) : $sentinel;
            $port = (int) (is_array($sentinel) ? ($sentinel['port'] ?? 26379) : 26379);

            if (! is_string($host) || $host === '') {
                continue;
            }

            try {
                $addr = (new RedisSentinel([
                    'host' => $host,
                    'port' => $port,
                ]))->getMasterAddrByName($service);

                if (is_array($addr) && count($addr) >= 2 && is_string($addr[0]) && $addr[0] !== '') {
                    return ['host' => $addr[0], 'port' => (int) $addr[1]];
                }

                $errors[] = sprintf('%s:%d 未返回服务 %s 的主节点', $host, $port, $service);
            } catch (Throwable $e) {
                $errors[] = sprintf('%s:%d → %s', $host, $port, $e->getMessage());
            }
        }

        throw new RuntimeException(
            '无法从任何 Sentinel 解析 Redis 主节点 [service='.$service.']：'
            .($errors === [] ? '未配置 sentinels' : implode('; ', $errors))
        );
    }
}
