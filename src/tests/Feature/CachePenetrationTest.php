<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Services\CourseBloomFilter;
use App\Services\CourseCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 缓存穿透治理专题测试。
 *
 * 背景：CourseCacheService::putCache() 原本对「课程不存在」直接 return，
 * 不写缓存，于是不存在的 id 每次都穿透到 DB。治理用两层防护：
 *   ① bitmap 布隆过滤器：BF 说不存在 → 直接 404，零 SQL；
 *   ② 空值缓存：BF 假阳性漏过的，查库一次后写哨兵，后续不再落库。
 *
 * Redis facade 全程 mock（内存数组模拟），不依赖容器。
 */
class CachePenetrationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,string> 模拟 Redis 字符串存储 */
    private array $store = [];

    /** @var array<string,array<int,int>> 模拟 Redis bitmap：key => [bit位置 => 1] */
    private array $bitmap = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = [];
        $this->bitmap = [];
        $this->mockRedis();
        config(['features.course_penetration_guard_enabled' => true]);
    }

    /**
     * 基线对照：关闭治理后，不存在的 id 每次都穿透到 DB。
     *
     * 保留这个用例是为了证明「缺陷真实存在」—— 不是凭空假设要治理。
     */
    public function test_baseline_without_guard_penetrates_every_time(): void
    {
        config(['features.course_penetration_guard_enabled' => false]);

        $service = app(CourseCacheService::class);

        DB::enableQueryLog();
        $service->getCourseDetail(999999);
        $service->getCourseDetail(999999);
        $service->getCourseDetail(999999);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(3, $this->countCourseQueries($queries));
    }

    /**
     * 第一层：BF 说「不存在」→ 零 SQL。
     *
     * BF 只加了 id=1，查询 id=999999（随机无效 id）应被当场挡下。
     */
    public function test_bloom_filter_blocks_random_id_without_any_query(): void
    {
        $this->buildBloom([1]);

        $service = app(CourseCacheService::class);

        DB::enableQueryLog();
        $result = $service->getCourseDetail(999999);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNull($result);
        $this->assertCount(0, $this->countCourseQueries($queries),
            'BF 判定不存在时不应有任何 courses 查询');
    }

    /**
     * 第二层：BF 假阳性漏过的 id，空值缓存兜底 —— 第二次不再查库。
     *
     * 构造假阳性：手动把 id=999999 的 3 个 bit 全置 1（模拟哈希碰撞），
     * 让 BF 误判为「可能存在」。第一次查库确认不存在 → 写哨兵；
     * 第二次请求命中哨兵 → 不再查库。
     */
    public function test_null_sentinel_catches_bloom_false_positive(): void
    {
        $this->forceBloomFalsePositive(999999);

        $service = app(CourseCacheService::class);

        DB::enableQueryLog();
        $service->getCourseDetail(999999);
        $firstCount = count($this->countCourseQueries(DB::getQueryLog()));
        $service->getCourseDetail(999999);
        $secondQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(1, $firstCount, '第一次应查库一次确认不存在');
        $this->assertCount(1, $this->countCourseQueries($secondQueries),
            '第二次应命中空值缓存，累计仍是 1 次查询');

        // 空值缓存里确实是哨兵值
        $this->assertSame('__NULL__', $this->store['flash_lab:course:detail:999999'] ?? null);
    }

    /**
     * 正常课程不受影响：BF 放行 + 真实数据缓存。
     */
    public function test_existing_course_still_works(): void
    {
        $course = Course::create([
            'title' => '测试课程', 'slug' => 'test-cache-'.uniqid(),
            'description' => 'desc', 'teacher' => 'teacher',
            'price' => 0, 'cover_url' => 'c.jpg', 'status' => 1,
            'published_at' => now(),
        ]);
        $this->buildBloom([$course->id]);

        $service = app(CourseCacheService::class);
        $data = $service->getCourseDetail($course->id);

        $this->assertNotNull($data);
        $this->assertSame($course->id, $data['id']);
        $this->assertArrayHasKey('data', json_decode(
            $this->store['flash_lab:course:detail:'.$course->id] ?? '{}', true
        ));
    }

    /**
     * BF 零假阴性：加入集合的 id，mightExist 必须返回 true。
     */
    public function test_bloom_filter_has_no_false_negative(): void
    {
        $ids = [1, 2, 50, 200];
        $this->buildBloom($ids);

        $bf = app(CourseBloomFilter::class);
        foreach ($ids as $id) {
            $this->assertTrue($bf->mightExist($id), "id=$id 已加入，BF 不应误判不存在");
        }
    }

    // ───────────────────────── 辅助 ─────────────────────────

    /** 统计针对 courses 表的查询数 */
    private function countCourseQueries(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            fn ($q) => str_contains($q['query'], 'from "courses"')
        ));
    }

    /** 构建 BF：用 mock 的 bitmap 具体实现 add */
    private function buildBloom(array $ids): void
    {
        app(CourseBloomFilter::class)->rebuild($ids);
    }

    /** 强制制造假阳性：把某 id 的三个 bit 位置全置 1 */
    private function forceBloomFalsePositive(int $id): void
    {
        $multipliers = [2654435761, 2246822519, 3266489917];
        foreach ($multipliers as $m) {
            $pos = abs($id * $m) % 2048;
            $this->bitmap[CourseBloomFilter::BITMAP_KEY][$pos] = 1;
        }
    }

    /**
     * mock Redis facade：字符串用 $store，bitmap 用 $bitmap。
     */
    private function mockRedis(): void
    {
        Redis::shouldReceive('get')->andReturnUsing(
            fn ($key) => $this->store[$key] ?? null
        );
        Redis::shouldReceive('set')->andReturnUsing(
            function ($key, $value, ...$args) {
                if (in_array('NX', $args, true) && isset($this->store[$key])) {
                    return null;
                }
                $this->store[$key] = (string) $value;
                return true;
            }
        );
        Redis::shouldReceive('setex')->andReturnUsing(
            function ($key, $ttl, $value) {
                $this->store[$key] = (string) $value;
                return true;
            }
        );
        Redis::shouldReceive('del')->andReturnUsing(
            function ($key) {
                unset($this->store[$key], $this->bitmap[$key]);
                return 1;
            }
        );
        Redis::shouldReceive('getbit')->andReturnUsing(
            fn ($key, $pos) => $this->bitmap[$key][$pos] ?? 0
        );
        Redis::shouldReceive('setbit')->andReturnUsing(
            function ($key, $pos, $value) {
                $this->bitmap[$key][$pos] = $value;
                return 0;
            }
        );
    }
}
