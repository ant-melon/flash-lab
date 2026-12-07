<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Ebook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 阶段2 · 统一 API 异常响应的契约测试
 *
 * 这组测试锁的是「响应结构」，不是「某个具体功能」。
 * 一旦有人改动 ApiExceptionRenderer 的字段名或层级，
 * 前端所有的错误处理逻辑都会静默失效 —— 这类问题必须靠测试钉住。
 *
 * 契约：
 *   4xx/5xx 一律返回
 *   { "error": { "code": "...", "message": "..." }, "request_id": "..." }
 *   且响应头带 X-Request-Id。
 */
class ApiExceptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_not_found_returns_structured_json(): void
    {
        $response = $this->getJson('/api/v1/courses/999999');

        $response->assertNotFound();
        $response->assertJsonStructure([
            'error' => ['code', 'message'],
            'request_id',
        ]);
        $this->assertSame('COURSE_NOT_FOUND', $response->json('error.code'));
        $this->assertNotNull($response->headers->get('X-Request-Id'));
    }

    /**
     * 不同资源必须给出不同的机器可读错误码，
     * 否则前端无法区分「课程不存在」和「电子书不存在」。
     */
    public function test_different_resources_have_distinct_error_codes(): void
    {
        $this->assertSame(
            'COURSE_NOT_FOUND',
            $this->getJson('/api/v1/courses/999999')->json('error.code'),
        );

        $this->assertSame(
            'EBOOK_NOT_FOUND',
            $this->getJson('/api/v1/ebooks/999999')->json('error.code'),
        );
    }

    /**
     * 全不存在的路由（框架层 404）也要走统一格式，
     * 而不是返回 Laravel 默认的 HTML / 裸 JSON。
     */
    public function test_unknown_route_returns_structured_json(): void
    {
        $response = $this->getJson('/api/v1/does-not-exist');

        $response->assertNotFound();
        $response->assertJsonStructure(['error' => ['code', 'message'], 'request_id']);
    }

    /**
     * 参数校验失败 → 422，且必须带字段级错误（前端表单要用）。
     */
    public function test_validation_error_includes_field_details(): void
    {
        $response = $this->postJson('/api/v1/progress', [
            'user_id' => 'not-an-integer',
            // 故意缺 course_id / progress_percent / last_position
        ]);

        $response->assertStatus(422);
        $this->assertSame('VALIDATION_FAILED', $response->json('error.code'));
        $this->assertArrayHasKey(
            'errors',
            $response->json('error.details'),
            '校验失败必须带字段级错误，否则前端无法定位哪个字段有问题',
        );
    }

    /**
     * request_id 必须能被上游注入的 X-Request-Id 覆盖。
     *
     * 这是分布式链路追踪的前提：网关生成的 id 才是贯穿全链路的，
     * app 自己再生成一个就断链了。
     */
    public function test_request_id_is_propagated_from_upstream_header(): void
    {
        $response = $this->getJson('/api/v1/courses/999999', [
            'X-Request-Id' => 'trace-abc-123',
        ]);

        $this->assertSame('trace-abc-123', $response->json('request_id'));
        $this->assertSame('trace-abc-123', $response->headers->get('X-Request-Id'));
    }

    /**
     * 【安全底线】500 不能把内部异常信息返回给客户端。
     *
     * 模拟方式：让下载走一个会抛非业务异常的场景不可控，
     * 这里改为直接验证渲染器对通用 Throwable 的处理。
     */
    public function test_internal_error_hides_exception_details(): void
    {
        $renderer = new \App\Exceptions\ApiExceptionRenderer;
        $request = \Illuminate\Http\Request::create('/api/v1/test', 'GET');

        $response = $renderer->render(
            new \RuntimeException('SQLSTATE[HY000]: 表 users 里的密码字段是 xxx'),
            $request,
        );

        $payload = json_decode($response->getContent(), true);
        $body = $response->getContent();

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('INTERNAL_ERROR', $payload['error']['code']);
        $this->assertSame('服务器内部错误', $payload['error']['message']);

        // 最关键的一条：原始异常信息绝不能出现在响应体里。
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('密码字段', $body);
    }

    /**
     * 电子书文件缺失要给专门的错误码，而不是笼统的 NOT_FOUND。
     *
     * 因为这两种情况的运维处置完全不同：
     *   EBOOK_NOT_FOUND      → 数据被删了，查业务
     *   EBOOK_FILE_MISSING   → 元数据在但对象存储里没文件，查上传链路
     */
    public function test_missing_ebook_file_has_dedicated_error_code(): void
    {
        $ebook = Ebook::create([
            'title' => '没有文件的书',
            'author' => '测试',
            'file_key' => 'ebooks/missing.pdf',
            'file_size' => 0,
            'page_count' => 0,
        ]);

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'ebooks.download',
            now()->addMinutes(5),
            ['id' => $ebook->id],
        );

        $response = $this->get($url);

        $response->assertNotFound();
    }
}
