<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| 入口限流与降级熔断配置（限流专题）
|--------------------------------------------------------------------------
| 四大核心手段里「限流保命」的最后一块：
|   - 缓存抗读、队列抗写、常驻内存提上限都已完成；
|   - 入口令牌桶负责在洪峰/Redis 故障时保护下游 MySQL 与 PHP worker。
|
| 为什么 dev 默认关闭（API_RATE_LIMIT_ENABLED=false 写在 .env.example）：
|   项目已有的压测基线（阶段1~5）是 100 并发、30 秒的持续洪峰，
|   任何有限额的入口限流都会让那些历史数据失去可比性。
|   生产环境应显式设为 true；A/B 实验脚本会临时打开并量化效果。
*/
return [

    'enabled' => env('API_RATE_LIMIT_ENABLED', true),

    /*
     * Redis 不可用时的降级策略：
     *   true  = fail-open（放行请求，宁可让下游承压也不全站 503）
     *   false = fail-closed（返回 503 SERVICE_DEGRADED，严格保护下游）
     * 默认 true：限流是保护装置，装置自身故障不应该变成新的单点故障。
     */
    'fail_open' => env('API_RATE_LIMIT_FAIL_OPEN', true),

    /** Redis key 命名空间，与课程缓存 / 布隆过滤器隔离 */
    'prefix' => 'flash_lab:ratelimit:',

    /*
     * 分层令牌桶参数：
     *   capacity       = 桶容量，决定瞬时突发容忍度
     *   refill_per_sec = 每秒补充令牌数，决定长期稳定速率
     *
     * 读接口更宽松（课程详情/列表/电子书是持续读压力）；
     * 写接口更严格（进度上报/选课/弹幕会落到 MySQL 与队列）。
     * 注意令牌桶不同于固定窗口：不会在整分钟边界出现「双倍突发」。
     */
    'tiers' => [
        'read' => [
            'capacity'       => (int) env('API_RATE_LIMIT_READ_CAPACITY', 120),
            'refill_per_sec' => (float) env('API_RATE_LIMIT_READ_REFILL', 2.0),
        ],
        'write' => [
            'capacity'       => (int) env('API_RATE_LIMIT_WRITE_CAPACITY', 30),
            'refill_per_sec' => (float) env('API_RATE_LIMIT_WRITE_REFILL', 0.5),
        ],
    ],

    /*
     * Redis 电路熔断（三态：closed → open → half_open → closed）
     *
     * 状态刻意存在进程内 array cache：Redis 宕机时不能再依赖 Redis
     * 保存「Redis 挂了」这个事实。代价是状态按 worker 进程独立，
     * 不跨容器共享 —— 对「快速跳过已知故障的 Redis」这个目标足够。
     */
    'circuit' => [
        'enabled'           => env('REDIS_CIRCUIT_BREAKER_ENABLED', true),
        'failure_threshold' => (int) env('REDIS_CB_FAILURE_THRESHOLD', 5),
        'cooldown_seconds'  => (int) env('REDIS_CB_COOLDOWN_SECONDS', 10),
    ],

];
