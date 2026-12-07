<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Exceptions\ErrorCode;
use App\Http\Controllers\Controller;
use App\Models\Ebook;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EbookController extends Controller
{
    /**
     * 电子书详情：返回元数据 + 带签名的临时下载地址。
     *
     * 安全模型（重要，别混淆两件事）：
     *   1. 【本方法解决】链接不可伪造：签名覆盖 "路由 + id + 过期时间"，
     *      改写 id 或改 signature 任意字符都会验签失败（403）。
     *   2. 【本方法不解决】"这个用户有权看这本书吗"：那需要 auth 中间件
     *      + Policy 校验购买记录。当前项目无用户体系，留给阶段 3/4。
     *
     * 对比阶段 1 的缺陷实现：
     *   'download_url' => '/storage/' . $ebook->file_key
     *   攻击者把 ebooks/1.pdf 改成 ebooks/2.pdf 即可遍历全站电子书（IDOR）。
     */
    public function show(int $id): JsonResponse
    {
        $ebook = Ebook::find($id);

        if ($ebook === null) {
            throw new BusinessException(
                ErrorCode::EBOOK_NOT_FOUND,
                '电子书不存在',
                404,
                ['ebook_id' => $id],
            );
        }

        // 通过配置开关保留「阶段 1 行为」，便于对照实验与回滚。
        // 注意：走 config() 而非 env()，因为 config:cache 后 env() 返回 null。
        if (! config('features.ebook_signed_url_enabled')) {
            return response()->json([
                'data' => array_merge($ebook->toArray(), [
                    'download_url'      => '/storage/'.$ebook->file_key,
                    'download_expires'  => null,
                ]),
            ]);
        }

        $ttl = (int) config('features.ebook_url_ttl', 300);

        // temporarySignedRoute 生成形如：
        //   http://localhost:8081/api/v1/ebooks/1/download?expires=...&signature=...
        // 签名内容是「完整 URL」，所以：
        //   - 改 id         → 路径变了 → 验签失败
        //   - 改 expires    → 参数变了 → 验签失败
        //   - 超过 expires  → signed 中间件判定 403
        $signedUrl = URL::temporarySignedRoute(
            'ebooks.download',
            now()->addSeconds($ttl),
            ['id' => $ebook->id],
        );

        return response()->json([
            'data' => array_merge($ebook->toArray(), [
                'download_url'     => $signedUrl,
                // 把过期时间也返回，方便前端提前刷新链接，而不是等用户点到 403。
                'download_expires' => now()->addSeconds($ttl)->toIso8601String(),
            ]),
        ]);
    }

    /**
     * 电子书下载：只接受通过签名校验的请求。
     *
     * 校验分两层，缺一不可：
     *   1. 路由上的 'signed' 中间件 —— 校验 HMAC 与 expires，失败返回 403。
     *      这一层在进入本方法之前就拦下了，所以方法体能假设「URL 是可信的」。
     *   2. 本方法内的 file_key 只从数据库取，绝对不从请求参数取。
     *      若允许 ?path= 之类的入参，签名就形同虚设（签名只覆盖 URL，
     *      不覆盖你在方法体里拿来做业务决策的其他变量）。
     */
    public function download(int $id): StreamedResponse
    {
        $ebook = Ebook::find($id);

        if ($ebook === null) {
            throw new BusinessException(
                ErrorCode::EBOOK_NOT_FOUND,
                '电子书不存在',
                404,
                ['ebook_id' => $id],
            );
        }

        $disk = Storage::disk('local');

        // 文件不存在时给明确的 404，而不是让 download() 抛底层的异常。
        // 注意：本地种子数据只有元数据没有真实文件，直接用 id=1 测试会走到这里。
        if (! $disk->exists($ebook->file_key)) {
            throw new BusinessException(
                ErrorCode::EBOOK_FILE_MISSING,
                '电子书文件缺失',
                404,
                ['ebook_id' => $id, 'file_key' => $ebook->file_key],
            );
        }

        // 用 response()->download 的流式版本，避免大文件整体读进内存。
        // 文件名用「书名.pdf」，中文名由 Symfony 自动做 RFC 5987 编码。
        return $disk->download($ebook->file_key, $this->downloadName($ebook));
    }

    /**
     * 生成下载时展示的文件名。
     *
     * 为什么不直接用 file_key 的 basename：
     *   给用户看到 "1.pdf" 毫无意义，"PHP 高性能实战.pdf" 才是人想看到的。
     */
    private function downloadName(Ebook $ebook): string
    {
        $safe = preg_replace('/[\/\\\\:*?"<>|]/u', '_', $ebook->title) ?? 'ebook';

        return $safe.'.pdf';
    }
}
