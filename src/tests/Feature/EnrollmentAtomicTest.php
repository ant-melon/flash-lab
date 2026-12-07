<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 阶段3 · 抢课原子性
 *
 * 这里测试的核心是「同一个 (user_id, course_id) 永远只有一行」这条不变式。
 * 它由三层防护共同保证，测试必须分别覆盖：
 *   - 正常选课 / 重复选课的 HTTP 语义（① 快速失败）
 *   - 唯一索引兜底（③ 最后一道防线，绕过应用层直接验证）
 *
 * 真正的并发（20 请求同时打）在 HTTP 层用 curl 验证过（1 成功 / 19 个 409），
 * 单进程测试无法复现真实并发，所以这里改为直接验证「硬约束存在」，
 * 那才是并发安全的根基 —— 锁可能失效，索引不会。
 */
class EnrollmentAtomicTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::store('array')->flush();
    }

    private function makeUser(): User
    {
        return User::create([
            'name'     => 'student-'.uniqid(),
            'email'    => 'student-'.uniqid().'@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);
    }

    private function makeCourse(): Course
    {
        return Course::create([
            'title'        => '并发实战',
            'slug'         => 'concurrency-'.uniqid(),
            'teacher'      => 'xtgxiso',
            'price'        => 199.00,
            'status'       => 1,
            'published_at' => now(),
        ]);
    }

    public function test_first_enrollment_succeeds_with_201(): void
    {
        $user   = $this->makeUser();
        $course = $this->makeCourse();

        $response = $this->postJson('/api/v1/enrollments', [
            'user_id'   => $user->id,
            'course_id' => $course->id,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('data.course_id', $course->id);

        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_duplicate_enrollment_returns_409_not_500(): void
    {
        $user   = $this->makeUser();
        $course = $this->makeCourse();

        $payload = ['user_id' => $user->id, 'course_id' => $course->id];

        $this->postJson('/api/v1/enrollments', $payload)->assertStatus(201);

        // 第二次必须是 409 且带业务错误码。
        // 「已选过」是明确的业务结果，不能退化为 500 —— 否则前端只能
        // 把它当系统故障弹「服务异常」，用户体验完全错误。
        $this->postJson('/api/v1/enrollments', $payload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ENROLLMENT_ALREADY_EXISTS');

        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_unique_index_rejects_duplicate_at_database_level(): void
    {
        $user   = $this->makeUser();
        $course = $this->makeCourse();

        // 绕过控制器，直接写两行 —— 模拟「锁完全失效」的极端情况。
        Enrollment::create([
            'user_id'     => $user->id,
            'course_id'   => $course->id,
            'status'      => 1,
            'enrolled_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        Enrollment::create([
            'user_id'     => $user->id,
            'course_id'   => $course->id,
            'status'      => 1,
            'enrolled_at' => now(),
        ]);
    }

    public function test_unique_index_exists_in_schema(): void
    {
        // 这条测试防的是「迁移被改坏」：唯一索引一旦丢失，
        // 并发安全就只剩应用层的锁，redis 一抖就会出现重复选课。
        $indexes = $this->listIndexes('enrollments');

        $this->assertArrayHasKey('uk_enrollments_user_course', $indexes, 'enrollments 必须有 uk_enrollments_user_course 唯一索引');
        $this->assertTrue($indexes['uk_enrollments_user_course'], 'uk_enrollments_user_course 必须是唯一索引');
    }

    public function test_same_user_can_enroll_different_courses(): void
    {
        $user    = $this->makeUser();
        $course1 = $this->makeCourse();
        $course2 = $this->makeCourse();

        // 锁的粒度是 (user, course) 而不是 user，所以同一用户选不同课
        // 必须都能成功。如果锁粒度写错成 user，这条会失败。
        $this->postJson('/api/v1/enrollments', [
            'user_id' => $user->id, 'course_id' => $course1->id,
        ])->assertStatus(201);

        $this->postJson('/api/v1/enrollments', [
            'user_id' => $user->id, 'course_id' => $course2->id,
        ])->assertStatus(201);

        $this->assertDatabaseCount('enrollments', 2);
    }

    public function test_different_users_can_enroll_same_course(): void
    {
        $user1  = $this->makeUser();
        $user2  = $this->makeUser();
        $course = $this->makeCourse();

        $this->postJson('/api/v1/enrollments', [
            'user_id' => $user1->id, 'course_id' => $course->id,
        ])->assertStatus(201);

        $this->postJson('/api/v1/enrollments', [
            'user_id' => $user2->id, 'course_id' => $course->id,
        ])->assertStatus(201);

        $this->assertDatabaseCount('enrollments', 2);
    }

    public function test_nonexistent_course_is_rejected_by_validation(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/enrollments', [
            'user_id'   => $user->id,
            'course_id' => 999999,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_nonexistent_user_is_rejected_by_validation(): void
    {
        $course = $this->makeCourse();

        $this->postJson('/api/v1/enrollments', [
            'user_id'   => 999999,
            'course_id' => $course->id,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    /**
     * 列出某张表的索引，返回 [索引名 => 是否唯一]，按驱动分流。
     *
     * @return array<string, bool>
     */
    private function listIndexes(string $table): array
    {
        $result = [];

        if (DB::getDriverName() === 'sqlite') {
            foreach (DB::select("PRAGMA index_list('{$table}')") as $row) {
                $result[$row->name] = (bool) $row->unique;
            }

            return $result;
        }

        $rows = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->get(['INDEX_NAME', 'NON_UNIQUE']);

        foreach ($rows as $row) {
            // NON_UNIQUE=0 表示唯一索引（这个字段名是反着的，容易写错断言）
            $result[$row->INDEX_NAME] = (int) $row->NON_UNIQUE === 0;
        }

        return $result;
    }
}
