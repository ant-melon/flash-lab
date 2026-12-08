<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\BarrageSent;
use App\Exceptions\BusinessException;
use App\Exceptions\ErrorCode;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\LiveRoom;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * 直播弹幕发送（阶段3 · ③ 实时消息）
 *
 * ── 整体链路 ──
 *
 *   客户端 POST /api/v1/live-rooms/{id}/barrages
 *     → 校验 + 权限判断
 *     → dispatch BarrageSent（入队，ShouldBroadcast）
 *     → 立刻返回 202
 *   queue worker 消费
 *     → 向 Reverb 推 /apps/{id}/events（HTTP，走容器网络 reverb:8080）
 *   Reverb 扇出
 *     → 推给订阅了 private-live-room.{id} 的所有 WebSocket 连接
 *
 * ── 为什么接口是 202 而不是 201 ──
 *
 * 201 的语义是「资源已创建」。但这里真正的结果 —— 消息送达所有客户端 ——
 * 在返回时还没发生（广播是异步的）。202 Accepted 才是准确语义：
 * 「已受理，后续异步完成」。
 *
 * 这不是纯粹的理论洁癖：前端拿到 202 就该知道「不能立刻期待自己收到」，
 * 从而不去做「发完立刻比对消息列表」这类会误报的逻辑。
 * 实际弹幕场景前端本来也是等广播回来才渲染，所以体验上无差别。
 *
 * ── 为什么用 message_id 而不依赖前端生成 ──
 *
 * 前端自己生成 id 的话，必须先拿到 id 再发请求，一旦请求失败就产生
 * 幽灵 id；而且多个客户端可能撞 id。服务端生成（UUID）保证全局唯一，
 * 也让「延迟测量」有了一个可靠的锚点：同一个 id 在发送响应和广播
 * 消息里都出现，前端可以据此配对。
 */
class BarrageController extends Controller
{
    /**
     * 单用户发送频率上限（次 / 窗口秒）。
     *
     * 30 次/10 秒 ≈ 每 333ms 一条，远高于正常人手打字速度，
     * 但足以拦住脚本刷屏。取这个值的考虑：
     *   - 太松（如 100/10s）拦不住刷屏，弹幕会淹没有效信息；
     *   - 太紧（如 5/10s）会误伤正常活跃用户，尤其在答题、抽奖环节。
     *
     * 弹幕的刷屏成本极低（一个循环就能打爆），限流不是可选优化而是必需。
     */
    private const RATE_LIMIT = 30;

    private const RATE_WINDOW = 10;

    /**
     * 弹幕内容长度上限（字符数，不是字节）。
     *
     * 用 mb_strlen 而非 strlen：中文一个字 3 字节，按字节限制会让
     * 中文用户只能发 1/3 的内容量，是典型的「只测英文」导致的缺陷。
     * 100 字符对弹幕（本来就是短句）足够。
     */
    private const MAX_CONTENT_LENGTH = 100;

    public function store(Request $request, int $roomId): JsonResponse
    {
        // ── ① 认证 ──
        //
        // 用 guard('header-token') 显式取，而不是 $request->user()。
        // 原因：默认 guard 是 web（session），本项目此时没有 session 登录，
        // $request->user() 恒为 null。显式指定避免依赖默认值。
        // 阶段4 换认证方式时只需改这一处的 guard 名。
        $user = $request->user('header-token');

        if ($user === null) {
            // 401 而不是 403：语义是「你不知道自己是谁」，先认证再说。
            // 403 是「知道你是谁，但你没权限」—— 混用会让前端无法
            // 决定是「引导登录」还是「提示无权限」。
            throw new BusinessException(
                ErrorCode::UNAUTHENTICATED,
                '请先登录后再发送弹幕',
                401,
            );
        }

        // ── ② 参数校验 ──
        //
        // 这里是「格式」校验，不含权限。权限要在拿到房间信息后才能判断，
        // 放在下一段，避免为了校验权限而先做一轮格式校验（顺序反了会让
        // 非法输入也触发数据库查询）。
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:'.self::MAX_CONTENT_LENGTH],
        ]);

        // ── ③ 权限：房间存在 + 用户已选课 ──
        //
        // 这里的判断和 routes/channels.php 里的订阅鉴权是**同一套规则**，
        // 但必须独立实现一遍。原因：
        //   订阅鉴权拦的是「收消息」，发送接口拦的是「发消息」。
        //   只做前者的话，一个没选课的用户虽然订阅不了频道（收不到），
        //   但仍然可以直接 POST 这个接口往房间里灌弹幕 ——
        //   而且他看不到别人的反应，刷屏更难被发现。
        //   两处都是必需的安全边界，不是重复代码。
        $room = LiveRoom::query()->find($roomId);

        if ($room === null) {
            throw new BusinessException(
                ErrorCode::LIVE_ROOM_NOT_FOUND,
                '直播间不存在',
                404,
                ['room_id' => $roomId],
            );
        }

        $enrolled = Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $room->course_id)
            ->exists();

        if (! $enrolled) {
            throw new BusinessException(
                ErrorCode::FORBIDDEN,
                '你还没有选这门课，无法参与讨论',
                403,
                ['room_id' => $roomId, 'course_id' => $room->course_id],
            );
        }

        // ── ④ 限流 ──
        //
        // 放在权限之后：没权限的请求直接 403，不消耗限流额度。
        // 如果放在权限之前，攻击者可以无成本地把别人的额度耗尽 ——
        // 虽然这里按 user_id 分键，影响有限，但顺序上「先授权后计费」
        // 是更稳妥的通用原则。
        $throttleKey = 'barrage:'.$user->id;

        if (RateLimiter::tooManyAttempts($throttleKey, self::RATE_LIMIT)) {
            $retryAfter = RateLimiter::availableIn($throttleKey);

            throw new BusinessException(
                ErrorCode::RATE_LIMITED,
                "发送太快了，请 {$retryAfter} 秒后再试",
                429,
                ['user_id' => $user->id, 'retry_after' => $retryAfter],
            );
        }

        RateLimiter::hit($throttleKey, self::RATE_WINDOW);

        // ── ⑤ 内容清洗 ──
        //
        // 去首尾空白，并把连续空白压成一个空格。
        // 不在这里做 HTML 转义：转义是**渲染时**的职责，存进数据库的
        // 应该是原始文本。在这里转义会导致「<」被存成「&lt;」，
        // 将来做搜索或导出时全是乱码实体。
        // 前端渲染时必须用 textContent 而不是 innerHTML（测试页里有说明）。
        $content = trim(preg_replace('/\s+/u', ' ', $validated['content']) ?? '');

        if ($content === '') {
            throw new BusinessException(
                ErrorCode::VALIDATION_FAILED,
                '弹幕内容不能为空',
                422,
            );
        }

        // ── ⑥ 广播 ──
        $messageId = (string) Str::uuid();
        $sentAtMs  = (int) (microtime(true) * 1000);

        // event() 而非 Event::dispatch()：等价，但 event() 更短。
        //
        // 这里是**同步调用**，但 BarrageSent 实现了 ShouldBroadcast，
        // 所以框架在调用时会把它塞进队列并立刻返回（不会等 Reverb）。
        // 队列驱动是 redis，本次调用只做一次 redis LPUSH，亚毫秒级。
        //
        // 注意一个容易误解的点：ShouldBroadcast 的事件如果 dispatch 时
        // 队列配置成了 sync，就会变成同步推送到 Reverb —— 那样这个接口
        // 的响应时间就绑在 Reverb 上了。生产环境务必确认 QUEUE_CONNECTION
        // 不是 sync（本项目是 redis，见 .env）。
        event(new BarrageSent(
            roomId:    $roomId,
            userId:    (int) $user->id,
            userName:  (string) $user->name,
            content:   $content,
            messageId: $messageId,
            sentAtMs:  $sentAtMs,
        ));

        Log::info('barrage.sent', [
            'message_id' => $messageId,
            'room_id'    => $roomId,
            'user_id'    => $user->id,
        ]);

        return response()->json([
            'data' => [
                'message_id' => $messageId,
                // 把服务端受理时刻回给客户端。测试页用它算延迟，
                // 真实前端也可以用它做「本地乐观渲染」的时间基准。
                'sent_at_ms' => $sentAtMs,
                'accepted'   => true,
            ],
        ], 202);
    }
}
