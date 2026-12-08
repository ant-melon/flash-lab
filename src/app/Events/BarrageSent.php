<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * 直播弹幕（阶段3 · ③ 实时消息）
 *
 * ── 为什么实现 ShouldBroadcast 而不是 ShouldBroadcastNow ──
 *
 * ShouldBroadcast   → 事件先入队列，由 queue worker 异步推给 Reverb。
 * ShouldBroadcastNow → 在 HTTP 请求生命周期内同步推送。
 *
 * 这里选异步，理由和进度上报是同一个：弹幕的发送接口不能被下游阻塞。
 *   - 同步推送意味着 Reverb 慢/挂了，发弹幕接口跟着超时；
 *   - 一次弹幕要扇出给房间里所有连接，同步做的话 HTTP 响应时间
 *     随房间人数线性增长（1000 人房间推送一次 HTTP 就要 100ms+）。
 *
 * 代价是延迟多了一跳队列（默认 <10ms，可接受）。验收标准是 <500ms，
 * 队列这一跳完全吃得下。若将来要求 <50ms，才需要换成 Now 或直接在
 * 网关层广播。
 *
 * ── 为什么用 PrivateChannel ──
 *
 * 弹幕频道的名字里带 live_room id，如果能用公共频道，任何人都能订阅
 * 任意房间（猜 id 即可），等于把全站直播流裸奔。
 * 私有频道强制走 /broadcasting/auth 鉴权，鉴权回调里能校验
 * 「这个用户是否真的有权进这个房间」（见 routes/channels.php）。
 *
 * 注意：Reverb 的频道鉴权只解决「能不能订阅」，发弹幕是走 HTTP API 的，
 * 那边要独立做一次权限校验 —— 两处都不能省。
 */
class BarrageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * 走哪个队列。
     *
     * ── 为什么必须单独指定 realtime 而不是用 default ──
     *
     * default 队列上跑着 PersistProgress（进度落盘），它的 worker 是
     * --sleep=1 配置：队列空时每秒才轮询一次。弹幕如果混在 default 里，
     * 最坏要多等 1000ms 才被消费 —— 实测 P95 946ms，验收标准 500ms 必挂。
     *
     * 拆成独立队列后，realtime worker 用 --sleep=0.01（10ms 轮询），
     * 而 default worker 保持 1 秒轮询省资源。两者互不阻塞。
     *
     * ⚠️ 改动这里必须同步 docker/php-fpm/supervisord.conf 里的
     *    [program:realtime-worker] 的 --queue 参数，否则事件入队后
     *    没有任何 worker 消费，表现为「发送成功但永远收不到」。
     */
    public string $broadcastQueue = 'realtime';

    /**
     * @param int    $roomId     直播房间 ID
     * @param int    $userId     发送者
     * @param string $userName   发送者昵称（前端渲染用，避免每收到一条就查一次库）
     * @param string $content    弹幕内容
     * @param string $messageId  服务端生成的唯一 ID，前端用它做去重与延迟计算
     * @param int    $sentAtMs   服务端受理时刻（毫秒时间戳）。
     *                           放在 payload 里而不是让前端取本地时间，
     *                           因为延迟计算要求「发送时刻」和「到达时刻」
     *                           在同一个时钟下测量。前端本地时钟可能不
     *                           同步，差值会变成负数或虚高。
     */
    public function __construct(
        public readonly int $roomId,
        public readonly int $userId,
        public readonly string $userName,
        public readonly string $content,
        public readonly string $messageId,
        public readonly int $sentAtMs,
    ) {
    }

    /**
     * 广播到哪个频道。
     *
     * 频道名必须和 routes/channels.php 里注册的模式一致（live-room.{roomId}），
     * 也必须和前端订阅时用的名字一致 —— 这三处任何一处拼错，
     * 表现都是「发送成功但前端收不到」，且没有任何报错。
     */
    public function broadcastOn(): Channel
    {
        return new PrivateChannel('live-room.'.$this->roomId);
    }

    /**
     * 前端收到的事件名。
     *
     * 不显式指定时 Laravel 默认用类全名（App\Events\BarrageSent），
     * 前端要写一长串带反斜杠的字符串。显式指定成简洁的点分命名。
     */
    public function broadcastAs(): string
    {
        return 'barrage.sent';
    }

    /**
     * 实际发送的 payload。
     *
     * 为什么显式控制而不是靠 public 属性自动序列化：
     *   1. 构造参数里的字段有些不该给前端（本例暂时没有，但将来可能
     *      加 IP、审计信息）；
     *   2. 显式列表就是前端契约，改这里等于改 API，改 public 属性
     *      容易被无意中改动；
     *   3. 能做格式转换（下划线/驼峰）而不污染类定义。
     *
     * @return array<string,mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'message_id' => $this->messageId,
            'room_id'    => $this->roomId,
            'user_id'    => $this->userId,
            'user_name'  => $this->userName,
            'content'    => $this->content,
            'sent_at_ms' => $this->sentAtMs,
        ];
    }
}
