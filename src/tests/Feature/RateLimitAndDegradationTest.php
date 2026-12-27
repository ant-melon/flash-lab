<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ErrorCode;
use App\Http\Middleware\ApiRateLimit;
use App\Models\Course;
use App\Services\CourseCacheService;
use App\Services\RateLimiter\RedisCircuitBreaker;
use App\Services\RateLimiter\RedisUnavailableException;
use App\Services\RateLimiter\TokenBucketLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 入口限流与降级熔断契约。
 *
 * 覆盖两层：
 *   1. 令牌桶 HTTP 行为：突发放行、超限 429 + Retry-After、读写分层隔离；
 *   2. Redis 故障降级：fail-open / fail-closed、熔断三态、课程缓存降级到 DB。
 *
 * 限流测试依赖真实 Redis 执行 Lua 脚本；无 Redis 时仅跳过那几条，
 * 故障注入用例用 mock，任何环境都运行。
 */
class RateLimitAndDegradationTest extends TestCase
{
    use RefreshDatabase;

    private array $rateLimitKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        // 每个用例独立配置，避免受 phpunit.xml 的 API_RATE_LIMIT_ENABLED=false 影响
        $this->app['config']->set('ratelimit.enabled', true);
        $this->app['config']->set('ratelimit.circuit.enabled', true);
        $this->app['config']->set('ratelimit.circuit.failure_threshold', 5);
        $this->app['config']->set('ratelimit.circuit.cooldown_seconds', 10);
        $this->app['config']->set('ratelimit.fail_open', true);
    }

    protected function tearDown(): void
    {
        foreach ($this->rateLimitKeys as $key) {
            try {
                Redis::del($key);
            } catch (\Throwable) {
                // 忽略
            }
        }

        // 清理进程内 array cache 里的熔断状态，避免跨用例污染
        app(RedisCircuitBreaker::class)->reset('redis');

        parent::tearDown();
    }

    // ═══════════════ 一、令牌桶 HTTP 行为 ═══════════════

    public function test_token_bucket_allows_burst_then_returns_429_with_retry_after(): void
    {
        $this->requireRedis();

        // 桶容量 3、补充速率极慢（0.001/s），保证测试窗口内不再补充令牌
        $this->app['config']->set('ratelimit.tiers.read', [
            'capacity'       => 3,
            'refill_per_sec' => 0.001,
        ]);

        $subject = 'ip:'.str_replace(':', '_', '127.0.0.1');
        $this->rateLimitKeys[] = config('ratelimit.prefix').'read:'.$subject;

        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/v1/courses')->assertOk();
        }

        $response = $this->getJson('/api/v1/courses')
            ->assertStatus(429)
            ->assertJsonPath('error.code', ErrorCode::RATE_LIMITED);

        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function test_write_tier_and_read_tier_have_independent_buckets(): void
    {
        $this->requireRedis();

        $this->app['config']->set('ratelimit.tiers.read', [
            'capacity'       => 50,
            'refill_per_sec' => 0.001,
        ]);
        $this->app['config']->set('ratelimit.tiers.write', [
            'capacity'       => 2,
            'refill_per_sec' => 0.001,
        ]);

        $subject = 'ip:'.str_replace(':', '_', '127.0.0.1');
        $this->rateLimitKeys[] = config('ratelimit.prefix').'read:'.$subject;
        $this->rateLimitKeys[] = config('ratelimit.prefix').'write:'.$subject;

        // 写接口前两次进入控制器校验（422），第三次被入口限流拦住（429）
        $this->postJson('/api/v1/enrollments', [])->assertStatus(422);
        $this->postJson('/api/v1/enrollments', [])->assertStatus(422);
        $this->postJson('/api/v1/enrollments', [])->assertStatus(429)
            ->assertJsonPath('error.code', ErrorCode::RATE_LIMITED);

        // 写桶耗尽不影响读桶
        $this->getJson('/api/v1/courses')->assertOk();
    }

    // ═══════════════ 二、Redis 故障时的降级语义 ═══════════════

    public function test_fail_open_allows_request_when_rate_limiter_redis_is_unavailable(): void
    {
        $this->app['config']->set('ratelimit.fail_open', true);
        $this->openRedisCircuit();

        $this->getJson('/api/v1/courses')->assertOk();
    }

    public function test_fail_closed_returns_503_service_degraded(): void
    {
        $this->app['config']->set('ratelimit.fail_open', false);
        $this->openRedisCircuit();

        $this->getJson('/api/v1/courses')
            ->assertStatus(503)
            ->assertJsonPath('error.code', ErrorCode::SERVICE_DEGRADED);
    }

    // ═══════════════ 三、熔断三态 ═══════════════

    public function test_circuit_breaker_transitions_closed_open_half_open_closed(): void
    {
        $this->app['config']->set('ratelimit.circuit.failure_threshold', 2);
        $this->app['config']->set('ratelimit.circuit.cooldown_seconds', 1);

        $breaker = app(RedisCircuitBreaker::class);
        $this->assertFalse($breaker->isOpen('redis'));

        $breaker->recordFailure('redis');
        $this->assertFalse($breaker->isOpen('redis'), '未达阈值不应打开');

        $breaker->recordFailure('redis');
        $this->assertTrue($breaker->isOpen('redis'), '达到阈值后必须打开');
        $this->assertSame('open', $breaker->state('redis')['status']);

        // 冷却结束 → 进入 half_open，放行一次探测
        sleep(2);
        $this->assertFalse($breaker->isOpen('redis'));
        $this->assertSame('half_open', $breaker->state('redis')['status']);

        $breaker->recordSuccess('redis');
        $this->assertSame('closed', $breaker->state('redis')['status']);
        $this->assertFalse($breaker->isOpen('redis'));
    }

    public function test_half_open_probe_failure_reopens_circuit_immediately(): void
    {
        $this->app['config']->set('ratelimit.circuit.failure_threshold', 1);
        $this->app['config']->set('ratelimit.circuit.cooldown_seconds', 1);

        $breaker = app(RedisCircuitBreaker::class);
        $breaker->recordFailure('redis');
        $this->assertTrue($breaker->isOpen('redis'));

        sleep(2);
        $this->assertFalse($breaker->isOpen('redis'), '冷却后应放行探测');
        $breaker->recordFailure('redis');

        $this->assertSame('open', $breaker->state('redis')['status']);
        $this->assertTrue($breaker->isOpen('redis'), '探测失败必须立刻重新打开');
    }

    // ═══════════════ 四、课程详情缓存降级 ═══════════════

    public function test_course_detail_degrades_to_database_when_redis_circuit_is_open(): void
    {
        $course = Course::create([
            'title'        => '熔断降级测试课程',
            'slug'         => 'cb-degrade-'.uniqid(),
            'teacher'      => 'xtgxiso',
            'price'        => 0,
            'status'       => 1,
            'published_at' => now(),
        ]);

        $this->app['config']->set('ratelimit.circuit.failure_threshold', 1);
        $breaker = app(RedisCircuitBreaker::class);
        $breaker->recordFailure('redis');
        $this->assertTrue($breaker->isOpen('redis'));

        // 熔断打开时不应碰 Redis，直接走 loadFromDb 降级
        Redis::shouldReceive('get')->never();
        Redis::shouldReceive('getbit')->never();

        $detail = app(CourseCacheService::class)->getCourseDetail($course->id);

        $this->assertIsArray($detail);
        $this->assertSame('熔断降级测试课程', $detail['title']);
    }

    // ═══════════════ 辅助 ═══════════════

    /** 用真实熔断状态触发 RedisUnavailableException，避免 mock final 类 */
    private function openRedisCircuit(): void
    {
        $this->app['config']->set('ratelimit.circuit.failure_threshold', 1);
        app(RedisCircuitBreaker::class)->recordFailure('redis');
        $this->assertTrue(app(RedisCircuitBreaker::class)->isOpen('redis'));
    }

    private function requireRedis(): void
    {
        try {
            Redis::connection()->ping();
        } catch (\Throwable) {
            $this->markTestSkipped('需要可连接的 Redis 才能验证真实令牌桶 Lua');
        }
    }
}
