<?php

use App\Models\Enrollment;
use App\Models\LiveRoom;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| 广播频道鉴权（阶段3 · ③ 实时弹幕）
|--------------------------------------------------------------------------
|
| 这里注册的每个回调都是一次「能做主吗？」的判断：
| 客户端订阅私有频道前，框架会先打到 /broadcasting/auth，
| 用当前请求的用户去跑匹配的回调。
|
|   返回 true   → 签发鉴权串，客户端拿它完成订阅
|   返回 false  → 403 AccessDeniedHttpException
|   返回数组    → 视为「存在频道」的附加信息（presence 频道用）
|
| ⚠️ 三个必须记住的约束：
|
|   1. 这里的鉴权只解决「能不能订阅频道」（收消息）。
|      发消息走的是 HTTP API，那边要独立校验一次权限 —— 两处都不能省，
|      否则「不能订阅的人」照样能往别人的房间里发弹幕。
|
|   2. 频道名必须和 App\Events\BarrageSent::broadcastOn() 拼出来的一致，
|      也必须和前端订阅时用的字符串一致。这三处任何一处拼错，
|      表现都是「发送成功但前端收不到」，且服务端不报任何错误 ——
|      这是实时功能最难排查的故障，改名字时务必三处一起改。
|
|   3. 回调签名里的类型提示影响参数解析。框架按频道模式里的 {xxx}
|      顺序把匹配到的字符串传给回调（全部是 string），
|      PHP 会在调用时按类型提示自动协变，所以写 int $roomId 能拿到整数。
|      但不写类型提示就是纯字符串，容易在比较时出错（'1' == 1 为 true，
|      而 '01' == 1 也为 true —— 用 === 才安全）。
|
*/

/*
 * 直播弹幕频道：live-room.{roomId}
 *
 * ── 为什么用私有频道 ──
 * 频道名里带房间 id，公共频道意味着「知道 id 就能订阅任意房间」，
 * 等于把全站直播弹幕裸奔。私有频道强制走鉴权。
 *
 * ── 鉴权规则 ──
 * 要求该用户已选过这门课（enrollments 有记录），并且直播间存在。
 *
 * 为什么要求「已选课」而不是「登录即可」：
 *   弹幕是付费课程的服务内容。只校验登录等于任何注册用户都能进任何
 *   付费课程的直播间，是明显的越权。这里用选课关系作为准入凭证，
 *   与业务语义一致 —— 选了课才能进这堂课的直播间。
 *
 * 为什么同时校验直播间存在：
 *   订阅一个不存在的房间应该直接拒绝，而不是静默通过让客户端
 *   挂着一条永远收不到消息的空连接（既浪费服务端连接数，
 *   又让前端难以判断是「没人发言」还是「订阅错了房间」）。
 *
 * ── 关于 guards ──
 * 显式指定 header-token，不走默认的 web guard。
 * 因为本项目此时没有 session 登录，默认 guard 永远取不到用户，
 * 会让所有鉴权变成「未登录 → 403」。
 * 阶段4 换成真实认证后，把这里改成 ['guards' => ['sanctum']] 即可。
 */
Broadcast::channel(
    'live-room.{roomId}',
    function ($user, $roomId) {
        // $user 为 null 表示没认证。理论上框架在 isGuardedChannel 阶段
        // 就已经拒绝了，但这里仍显式判一次 —— 防御性写法，代价是一行判断，
        // 换来的是不会因为框架行为变化而静默放开权限。
        if ($user === null) {
            return false;
        }

        // 用 === 比较：频道名里的 id 是字符串，$user->id 是整数。
        // 这里先转成 int 再比，避免 '01' 与 1 这类异常输入蒙混过关。
        $roomId = (int) $roomId;

        // 房间必须存在。用 exists 而不是 find 后判空：
        // 只需要「在不在」，不需要模型属性，exists 只走索引不回表。
        $room = LiveRoom::query()->whereKey($roomId)->first(['id', 'course_id']);

        if ($room === null) {
            return false;
        }

        // 用 exists 而不是 count / first：命中即返回，不做多余的行构造。
        // 查询走 uk_user_course 唯一索引（阶段3 已补），等值查询 O(log n)。
        return Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $room->course_id)
            ->exists();
    },
    ['guards' => ['header-token']],
);

/*
 * 框架默认的个人通知频道（vendor:publish 生成的原样保留）。
 *
 * 项目当前没用到通知功能，但删掉它等于给未来埋一个坑：将来启用
 * Notification 的 broadcast 通道时，会表现为「通知发不出去且无报错」，
 * 排查成本很高。留着一个不生效的注册，代价近乎为零。
 *
 * 注意它没有指定 guards，走默认的 web guard（session）。
 * 阶段4 做认证后这里通常也要跟着调整。
 */
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
