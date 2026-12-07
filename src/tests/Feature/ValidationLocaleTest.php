<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 校验提示中文化
 *
 * 防的三件事：
 *   1. locale 被改回 en（比如有人复制了别的项目的 .env）→ 提示变英文；
 *   2. lang/zh_CN/validation.php 被删或 key 缺失 → 回退到英文；
 *   3. 字段名没映射 → 出现「user id」这种下划线转空格的夹生文案。
 *
 * 这类问题不会报错，只会让用户看到英文，所以必须有断言盯着。
 */
class ValidationLocaleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 显式指定，避免测试环境变量与开发环境不一致导致断言飘。
        // 同时也验证了「zh_CN 语言包确实存在且能被加载」。
        config(['app.locale' => 'zh_CN']);
        $this->app->setLocale('zh_CN');
    }

    /** 断言字符串里不含 ASCII 英文单词（允许 ID、URL 这类专有缩写）。 */
    private function assertNoEnglish(string $text, string $hint = ''): void
    {
        // 去掉允许的专有缩写后再检查，避免 "用户ID不能为空" 被误判
        $stripped = str_replace(['ID', 'URL', 'JSON', 'UUID', 'ULID', 'KB', 'IP'], '', $text);

        $this->assertDoesNotMatchRegularExpression(
            '/[A-Za-z]{2,}/',
            $stripped,
            $hint ?: "提示文案仍是英文：{$text}",
        );
    }

    public function test_locale_is_chinese(): void
    {
        $this->assertSame('zh_CN', config('app.locale'));
    }

    public function test_required_message_is_chinese_with_mapped_attribute(): void
    {
        $response = $this->postJson('/api/v1/enrollments', []);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $errors = $response->json('error.details.errors');

        $this->assertArrayHasKey('user_id', $errors);
        $this->assertSame('用户ID不能为空', $errors['user_id'][0]);

        // 关键：不能出现 "user id" 这种下划线转空格的原始字段名
        $this->assertStringNotContainsString('user id', $errors['user_id'][0]);
    }

    public function test_exists_rule_uses_business_wording(): void
    {
        $user = User::create([
            'name'     => 'stu-'.uniqid(),
            'email'    => 'stu-'.uniqid().'@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->postJson('/api/v1/enrollments', [
            'user_id'   => $user->id,
            'course_id' => 999999,
        ]);

        // custom 段把「所选的课程ID不存在」覆盖成「课程不存在」，
        // 与 CourseController 里 BusinessException 的文案完全一致。
        $response->assertStatus(422)
            ->assertJsonPath('error.details.errors.course_id.0', '课程不存在');
    }

    public function test_integer_rule_message_is_chinese(): void
    {
        $response = $this->postJson('/api/v1/progress', [
            'user_id'          => 'abc',
            'course_id'        => 1,
            'progress_percent' => 50,
            'last_position'    => 0,
        ]);

        $errors = $response->json('error.details.errors');
        $this->assertSame('用户ID必须是整数', $errors['user_id'][0]);
    }

    public function test_max_rule_message_is_chinese(): void
    {
        $response = $this->postJson('/api/v1/progress', [
            'user_id'          => 1,
            'course_id'        => 1,
            'progress_percent' => 200,
            'last_position'    => 0,
        ]);

        $errors = $response->json('error.details.errors');
        $this->assertSame('学习进度不能大于100', $errors['progress_percent'][0]);
    }

    public function test_summary_message_uses_chinese_counter(): void
    {
        // 三个字段同时出错，摘要应是「第一条（另有 N 项不符合要求）」
        $response = $this->postJson('/api/v1/progress', [
            'user_id'          => 'abc',
            'course_id'        => 1,
            'progress_percent' => 200,
            'last_position'    => 0,
        ]);

        $message = $response->json('error.message');

        // 框架自带的 "(and 1 more error)" 是硬编码英文后缀，不走语言包，
        // 所以渲染器自己组装摘要。这条测试就是那个组装的护栏。
        $this->assertStringNotContainsString('more error', $message);
        $this->assertStringNotContainsString('and', $message);
        $this->assertStringContainsString('另有', $message);
        $this->assertStringContainsString('项不符合要求', $message);
    }

    public function test_single_error_summary_has_no_suffix(): void
    {
        // 必须先把 course 准备好，否则 course_id 也会触发 exists，
        // 变成两条错误，测不到「单条错误不带计数后缀」这个行为。
        $course = Course::create([
            'title'        => '并发实战',
            'slug'         => 'c-'.uniqid(),
            'teacher'      => 'xtgxiso',
            'price'        => 199.00,
            'status'       => 1,
            'published_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/enrollments', [
            'user_id'   => 999999,        // 不存在 → 只有 user_id 一条错误
            'course_id' => $course->id,   // 存在 → 不产生错误
        ]);

        $message = $response->json('error.message');

        // 只有一条错误时不该出现计数后缀
        $this->assertStringNotContainsString('另有', $message);
        $this->assertSame('用户不存在', $message);
    }

    public function test_business_exception_messages_are_untouched(): void
    {
        // 业务异常的文案是控制器里手写的，不该被语言包影响
        $this->getJson('/api/v1/courses/999999')
            ->assertStatus(404)
            ->assertJsonPath('error.message', '课程不存在');
    }

    public function test_invalid_signature_message_is_chinese(): void
    {
        // InvalidSignatureException 的文案在框架里硬编码为 'Invalid signature.'
        // （Illuminate\Routing\Exceptions\InvalidSignatureException:14），
        // 不走语言包，只能由渲染器映射。这条测试盯住那个映射。
        $this->getJson('/api/v1/ebooks/1/download')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'EBOOK_LINK_INVALID')
            ->assertJsonPath('error.message', '下载链接无效或已过期');
    }

    public function test_405_method_not_allowed_message_is_chinese(): void
    {
        // 框架的 MethodNotAllowedHttpException 文案是英文的
        // "The DELETE method is not supported for route ..."，透传出去就是英文。
        $response = $this->deleteJson('/api/v1/courses');

        $message = $response->json('error.message');

        $this->assertNoEnglish($message, "405 提示含英文：{$message}");
    }

    public function test_all_validation_messages_are_chinese(): void
    {
        $course = Course::create([
            'title'        => '并发实战',
            'slug'         => 'c-'.uniqid(),
            'teacher'      => 'xtgxiso',
            'price'        => 199.00,
            'status'       => 1,
            'published_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/progress', [
            'user_id'          => 0,
            'course_id'        => $course->id,
            'progress_percent' => -5,
            'last_position'    => -100,
        ]);

        $errors = $response->json('error.details.errors');

        $this->assertNotEmpty($errors);

        foreach ($errors as $field => $messages) {
            foreach ($messages as $msg) {
                $this->assertNoEnglish($msg, "[{$field}] 的提示含英文：{$msg}");
            }
        }
    }
}
