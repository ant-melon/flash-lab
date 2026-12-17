<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Redis;

/**
 * 课程 id 布隆过滤器（基于 Redis 原生 bitmap）。
 *
 * ── 为什么不用 RedisBloom 模块 ──
 * 官方 redis:7.4-alpine 镜像不含 RedisBloom，要换 BFCAST/REDisJSON 那种
 * 定制镜像。为了 200 个 id 引入一个新镜像 + 新模块依赖，运维成本远超收益。
 * Redis 原生 GETBIT/SETBIT 就是现成的 bitmap，几十行代码足够。
 *
 * ── 布隆过滤器的核心性质 ──
 * - 判定「不存在」→ 100% 准确（零假阴性）：任一哈希位是 0 就一定不在集合里；
 * - 判定「可能存在」→ 有假阳性：位全 1 也可能是哈希碰撞，不是真在集合里。
 *
 * 这两条决定了它在穿透治理里的位置：BF 说「不存在」就能放心直接 404、
 * 一个 SQL 都不发（挡掉随机 id 攻击的绝大多数）；BF 说「可能存在」时
 * 不能全信，还要走后面的空值缓存 / DB 确认。假阳性那部分请求会漏到
 * 空值缓存层，被第二层挡住。
 *
 * ── 参数选择（m=2048 bit, k=3 哈希）──
 * 集合规模 n=200（课程数），位数组 m=2048，哈希个数 k=3：
 *   假阳性率 ≈ (1 - e^(-kn/m))^k = (1 - e^(-0.293))^3 ≈ 1.2%
 * 即随机一个不存在的 id，约 1.2% 会被误判为「可能存在」漏到下一层 ——
 * 而这 1.2% 正好由空值缓存兜底。2048 bit = 256 字节，内存可忽略。
 *
 * ── 哈希函数的选择 ──
 * 不用 md5/sha（对 200 个整数 id 是杀鸡用牛刀，且要转字符串再 hash）。
 * 用三个不同乘子的整数哈希，配合不同的位偏移，确定性足够、零依赖：
 *   h1 = (id * 2654435761) % m
 *   h2 = (id * 2246822519) % m
 *   h3 = (id * 3266489917) % m
 * 乘子取 Knuth 乘法哈希常用的浮点数转整数（与 2^32 互质性好），
 * 分布均匀性对本场景绰绰有余。
 */
final class CourseBloomFilter
{
    /** bitmap 的 key，与课程详情 key 命名空间隔离 */
    public const BITMAP_KEY = 'flash_lab:bf:course:ids';

    /** 位数组大小（bit）。2048 = 256 字节 */
    private const M = 2048;

    /** 哈希函数个数 */
    private const K = 3;

    /** 三个哈希乘子（互质、分布均匀） */
    private const MULTIPLIERS = [2654435761, 2246822519, 3266489917];

    /**
     * 判断 id 是否「可能存在」。
     *
     * @return bool false = 一定不存在（可安全返回 404）；true = 可能存在（需进一步确认）
     */
    public function mightExist(int $id): bool
    {
        foreach ($this->bitPositions($id) as $pos) {
            // GETBIT 返回 0/1。任一位是 0 → 一定不在集合里。
            if (Redis::getbit(self::BITMAP_KEY, $pos) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * 把 id 加入过滤器（置位三个哈希位）。
     */
    public function add(int $id): void
    {
        foreach ($this->bitPositions($id) as $pos) {
            Redis::setbit(self::BITMAP_KEY, $pos, 1);
        }
    }

    /**
     * 重建整个过滤器：删掉旧 bitmap，把给定 id 全部加进去。
     *
     * 为什么先删再加而不是增量：课程若被删除，增量方式无法清除旧 id 的位，
     * BF 不支持删除是这个数据结构的固有性质。全量重建是唯一可靠方式。
     *
     * @param int[] $ids 所有合法课程 id
     */
    public function rebuild(array $ids): void
    {
        Redis::del(self::BITMAP_KEY);

        foreach ($ids as $id) {
            $this->add((int) $id);
        }
    }

    /**
     * 计算 id 对应的 k 个 bit 位置。
     *
     * 用 intdiv 而不是 / 再取整：PHP 的 / 返回 float，
     * 大整数 id 下浮点精度可能让不同 id 算出相同位置。
     *
     * @return int[]
     */
    private function bitPositions(int $id): array
    {
        $positions = [];

        foreach (self::MULTIPLIERS as $multiplier) {
            // id 最大 200、乘子约 3e9，乘积 ~6e11 远在 64 位 int 范围内，不会溢出。
            // abs 是防御性的：即使传来负数 id 也不会得到负的 bit 位置。
            $positions[] = abs($id * $multiplier) % self::M;
        }

        return $positions;
    }
}
