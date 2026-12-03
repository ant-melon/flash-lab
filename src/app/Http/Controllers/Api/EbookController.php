<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ebook;
use Illuminate\Http\JsonResponse;

class EbookController extends Controller
{
    /**
     * [阶段1缺陷] 电子书详情直接返回本地路径，没有 CDN 签名 URL。
     * 阶段2 改为 Storage::temporaryUrl() 5 分钟有效期 + CDN 分发。
     */
    public function show(int $id): JsonResponse
    {
        $ebook = Ebook::findOrFail($id);

        return response()->json([
            'data' => array_merge($ebook->toArray(), [
                'download_url' => '/storage/' . $ebook->file_key, // [阶段1缺陷] 阶段2 改签名 URL
            ]),
        ]);
    }
}
