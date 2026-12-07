<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Ebook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * 阶段2 · S5 电子书签名 URL 的安全保证（回归测试）
 *
 * 为什么必须有这组测试：
 *   签名 URL 的安全性完全依赖「签名覆盖了哪些内容」这个隐式约定。
 *   如果将来有人把 temporarySignedRoute 换成普通的 url()，
 *   或者把路由上的 ->middleware('signed') 删掉，功能表面上照常返回链接，
 *   但 IDOR 漏洞会静默回归 —— 手工 curl 是抓不到这种回归的。
 *
 * 覆盖矩阵（对应 S5 手工验证的 8 项）：
 *   ✔ 签名 URL 生成，域名与路径正确
 *   ✔ 合法签名可下载（200 + application/pdf）
 *   ✔ 改 id 复用旧签名 → 403（签名覆盖路径参数，核心保证）
 *   ✔ 篡改 signature → 403
 *   ✔ 无签名直访 → 403
 *   ✔ 已过期签名 → 403
 *   ✔ 不存在的电子书 → 404
 *   ✔ 开关关闭 → 回退到 /storage/{file_key}
 */
class EbookSignedUrlTest extends TestCase
{
    use RefreshDatabase;

    private Ebook $ebook;

    protected function setUp(): void
    {
        parent::setUp();

        // 用假磁盘：既不依赖真实文件，也不会把测试产物写进项目目录。
        Storage::fake('local');

        $this->ebook = Ebook::create([
            'title'      => 'PHP 高并发实战',
            'author'     => '测试作者',
            'file_key'   => 'ebooks/1.pdf',
            'file_size'  => 1024,
            'page_count' => 100,
        ]);
    }

    /**
     * show() 返回的 URL 必须是签名 URL，包含 expires 与 signature 两个参数。
     * 这一条如果挂了，说明有人把生成方式改回了普通 url()。
     */
    public function test_show_returns_signed_url(): void
    {
        $response = $this->getJson('/api/v1/ebooks/'.$this->ebook->id);

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => ['id', 'title', 'download_url', 'download_expires'],
        ]);

        $url = $response->json('data.download_url');

        $this->assertStringContainsString('/api/v1/ebooks/'.$this->ebook->id.'/download', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);

        // 域名必须是宿主机可访问的，不能是容器内部的 app:9000。
        // 这是 S5 清单里记的坑 1，用断言钉死。
        $this->assertStringContainsString('localhost', $url);
    }

    /**
     * 合法签名 + 文件存在 → 200，且 Content-Type 是 PDF。
     */
    public function test_valid_signature_can_download(): void
    {
        Storage::disk('local')->put($this->ebook->file_key, '%PDF-1.4 test content');

        $url = URL::temporarySignedRoute(
            'ebooks.download',
            now()->addMinutes(5),
            ['id' => $this->ebook->id],
        );

        $response = $this->get($url);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    /**
     * 【核心安全保证】改 id 但复用原签名 → 403。
     *
     * 这是签名机制与「隐藏路径」的分水岭：
     *   如果签名没覆盖路径参数，换个 id 就能白拿别人的书。
     */
    public function test_changing_id_with_stale_signature_is_forbidden(): void
    {
        $other = Ebook::create([
            'title'      => '另一本书',
            'author'     => '测试作者',
            'file_key'   => 'ebooks/2.pdf',
            'file_size'  => 1024,
            'page_count' => 50,
        ]);

        // 用 id=1 生成签名，然后把路径里的 id 改成 2。
        $url = URL::temporarySignedRoute(
            'ebooks.download',
            now()->addMinutes(5),
            ['id' => $this->ebook->id],
        );

        $tampered = str_replace(
            '/ebooks/'.$this->ebook->id.'/download',
            '/ebooks/'.$other->id.'/download',
            $url,
        );

        $this->assertNotSame($url, $tampered, '构造篡改 URL 失败，测试本身有问题');
        $this->get($tampered)->assertForbidden();
    }

    /**
     * 篡改 signature 任意字符 → 403。
     */
    public function test_tampered_signature_is_forbidden(): void
    {
        $url = URL::temporarySignedRoute(
            'ebooks.download',
            now()->addMinutes(5),
            ['id' => $this->ebook->id],
        );

        // 把签名最后一个字符换掉（换成不同的字符，避免撞巧相等）。
        $tampered = substr($url, 0, -1).(str_ends_with($url, '0') ? '1' : '0');

        $this->get($tampered)->assertForbidden();
    }

    /**
     * 完全不带签名参数直访 → 403。
     */
    public function test_missing_signature_is_forbidden(): void
    {
        $this->get('/api/v1/ebooks/'.$this->ebook->id.'/download')
            ->assertForbidden();
    }

    /**
     * 已过期签名 → 403。
     *
     * 注意：signed 中间件比较的是 expires 参数与服务器当前时间，
     * 所以这里构造一个过去的时间点即可，不需要真的等。
     */
    public function test_expired_signature_is_forbidden(): void
    {
        $url = URL::temporarySignedRoute(
            'ebooks.download',
            now()->subMinute(),
            ['id' => $this->ebook->id],
        );

        $this->get($url)->assertForbidden();
    }

    /**
     * 不存在的电子书 → 404（而不是 500）。
     */
    public function test_missing_ebook_returns_404(): void
    {
        $this->getJson('/api/v1/ebooks/999999')->assertNotFound();

        // 签名合法但 id 不存在：signed 中间件通过，控制器里查不到 → 404。
        $url = URL::temporarySignedRoute(
            'ebooks.download',
            now()->addMinutes(5),
            ['id' => 999999],
        );
        $this->get($url)->assertNotFound();
    }

    /**
     * 开关关闭时必须回退到阶段 1 行为（裸路径），
     * 且不再生成签名 —— 保证对照实验与回滚路径可用。
     */
    public function test_disabled_flag_falls_back_to_plain_path(): void
    {
        config(['features.ebook_signed_url_enabled' => false]);

        $response = $this->getJson('/api/v1/ebooks/'.$this->ebook->id);

        $response->assertOk();

        $url = $response->json('data.download_url');
        $this->assertSame('/storage/'.$this->ebook->file_key, $url);
        $this->assertNull($response->json('data.download_expires'));
    }
}
