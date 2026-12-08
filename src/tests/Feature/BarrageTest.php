<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\BarrageSent;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LiveRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * 弹幕发送接口测试（阶段3 · ③）
 *
 * 覆盖的重点不是「能发成功」，而是「不该发的发不出去」：
 *   未认证、房间不存在、未选课、超长内容、空内容、限流。
 *
 * 这类权限边界的测试比 happy path 重要得多 —— 发起成功的路径
 * 上线后一定会被真实用户踩到，而越权路径只有测试会去验证。
 */
class BarrageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Course $course;

    private LiveRoom $room;

    protected function setUp(): void
    {
        parent::setUp();

        // 关掉事件真派发：这里的断言只关心「有没有触发广播」，
        // 不关心广播真的推到 Reverb。用 Event::fake() 后
        // Event::assertDispatched 才能可靠工作，也不会尝试连 Reverb。
        Event::fake([BarrageSent::class]);

        // 限流用真实缓存（array 驱动）会跨用例残留，
        // 每个测试开始前清一次，避免用例间互相影响导致随机失败。
        RateLimiter::clear('barrage:1');

        $this->user = User::create([
            'name'     => '测试学员',
            'email'    => 'barrage-test@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);

        $this->course = Course::create([
            'title'        => '弹幕测试课程',
            'slug'         => 'barrage-test-course',
            'description'  => '用于弹幕接口测试',
            'teacher'      => '测试老师',
            'price'        => 199.00,
            'cover_url'    => 'https://example.test/cover.jpg',
            'status'       => 1,
            'published_at' => now(),
        ]);

        $this->room = LiveRoom::create([
            'course_id'    => $this->course->id,
            'title'        => '第一讲',
            'online_count' => 0,
            'starts_at'    => now(),
            'ends_at'      => now()->addHour(),
            'status'       => 1,
        ]);

        // 默认让测试用户已选课，具体用例需要未选课时再单独处理。
        Enrollment::create([
            'user_id'     => $this->user->id,
            'course_id'   => $this->course->id,
            'status'      => 1,
            'enrolled_at' => now(),
        ]);
    }

    private function sendBarrage(string $content, ?int $userId = null, ?int $roomId = null)
    {
        // ⚠️ 必须先把 header-token guard 从 AuthManager 里摘掉。
        //
        // 原因：Auth::viaRequest 注册的 RequestGuard 会把解析出的用户
        // 缓存到 $this->user，而 RequestGuard::setRequest() 只替换 request、
        // **不清空这个缓存**（见 vendor/.../Auth/RequestGuard.php:80）。
        // 于是在同一个测试进程里连发多个请求时，第二个请求会拿到
        // 第一个请求的用户 —— 表现为「换了 X-User-Id 但权限/限流判断
        // 仍按前一个用户算」。
        //
        // 生产环境不会遇到：PHP-FPM 每个请求都是全新容器，guard 也是新的。
        // 只有「一个进程内处理多个请求」的测试场景才会暴露。
        // 这里显式 forget 掉，让下一个请求重新解析身份。
        $this->app['auth']->forgetGuards();

        $headers = $userId === null ? [] : ['X-User-Id' => (string) $userId];

        return $this->withHeaders($headers)->postJson(
            '/api/v1/live-rooms/'.($roomId ?? $this->room->id).'/barrages',
            ['content' => $content],
        );
    }

    // ── 正常路径 ──

    public function test_enrolled_user_can_send_barrage(): void
    {
        $response = $this->sendBarrage('老师讲得真好', $this->user->id);

        // 202 而不是 201：广播是异步的，返回时消息还没送达所有客户端。
        $response->assertStatus(202);
        $response->assertJsonStructure([
            'data' => ['message_id', 'sent_at_ms', 'accepted'],
        ]);
        $response->assertJsonPath('data.accepted', true);

        // message_id 必须是合法的 UUID，前端要靠它做去重与延迟配对
        $messageId = $response->json('data.message_id');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $messageId,
        );
    }

    public function test_barrage_broadcasts_event_on_realtime_queue(): void
    {
        $this->sendBarrage('测试广播', $this->user->id);

        Event::assertDispatched(BarrageSent::class, function (BarrageSent $event) {
            return $event->roomId === $this->room->id
                && $event->userId === $this->user->id
                && $event->content === '测试广播'
                // 频道名必须和 routes/channels.php 注册的模式一致，
                // 否则会「发送成功但前端收不到」且服务端无报错。
                && $event->broadcastOn()->name === 'private-live-room.'.$this->room->id
                && $event->broadcastAs() === 'barrage.sent'
                // 走 realtime 队列是延迟达标的关键（default 队列 1 秒轮询
                // 会把 P95 拖到 900ms+）
                && $event->broadcastQueue === 'realtime';
        });
    }

    // ── 认证 ──

    public function test_missing_user_header_returns_401(): void
    {
        $response = $this->sendBarrage('没有身份');

        $response->assertStatus(401);
        $response->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_invalid_user_id_returns_401(): void
    {
        // 不存在的用户 ID 与「没带头」走同一个分支：
        // 都是「认不出你是谁」，401 而不是 404 ——
        // 404 会泄漏「这个 ID 是否存在」的信息。
        $response = $this->sendBarrage('无效用户', 999999);

        $response->assertStatus(401);
        $response->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_non_numeric_user_header_returns_401(): void
    {
        // 'abc' 不能被 (int) 强转成 0 后当成合法 id
        $response = $this->withHeaders(['X-User-Id' => 'abc'])
            ->postJson('/api/v1/live-rooms/'.$this->room->id.'/barrages', ['content' => 'x']);

        $response->assertStatus(401);
    }

    // ── 权限 ──

    public function test_nonexistent_room_returns_404(): void
    {
        $response = $this->sendBarrage('房间不存在', $this->user->id, 999999);

        $response->assertStatus(404);
        $response->assertJsonPath('error.code', 'LIVE_ROOM_NOT_FOUND');
    }

    public function test_user_without_enrollment_gets_403(): void
    {
        $other = User::create([
            'name'     => '没选课的人',
            'email'    => 'not-enrolled@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->sendBarrage('我没选课', $other->id);

        $response->assertStatus(403);
        $response->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_enrollment_in_other_course_does_not_grant_access(): void
    {
        // 选了 A 课不能进 B 课的直播间 —— 这是最容易被忽略的越权：
        // 只校验「用户有选课记录」而不校验「选的是这一门」，
        // 会变成任何付费用户都能进任何课程的直播间。
        $otherCourse = Course::create([
            'title'        => '另一门课',
            'slug'         => 'another-course',
            'description'  => 'x',
            'teacher'      => 't',
            'price'        => 99.00,
            'cover_url'    => 'https://example.test/c2.jpg',
            'status'       => 1,
            'published_at' => now(),
        ]);

        $other = User::create([
            'name'     => '选了别的课',
            'email'    => 'other-course@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);

        Enrollment::create([
            'user_id'     => $other->id,
            'course_id'   => $otherCourse->id,
            'status'      => 1,
            'enrolled_at' => now(),
        ]);

        $response = $this->sendBarrage('越权尝试', $other->id);

        $response->assertStatus(403);
    }

    // ── 内容校验 ──

    public function test_empty_content_is_rejected(): void
    {
        $response = $this->sendBarrage('   ', $this->user->id);

        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_content_longer_than_limit_is_rejected(): void
    {
        // 101 个字符（上限 100）
        $response = $this->sendBarrage(str_repeat('啊', 101), $this->user->id);

        $response->assertStatus(422);
    }

    public function test_chinese_content_at_limit_is_accepted(): void
    {
        // 100 个汉字 = 300 字节。如果校验用了 strlen（字节）而不是
        // mb_strlen（字符），这里会误判超长 —— 这是「只测英文」的典型缺陷。
        $response = $this->sendBarrage(str_repeat('啊', 100), $this->user->id);

        $response->assertStatus(202);
    }

    public function test_content_whitespace_is_normalized(): void
    {
        $this->sendBarrage("  多个   空格  ", $this->user->id);

        // 首尾去空白 + 连续空白压成一个空格
        Event::assertDispatched(BarrageSent::class, function (BarrageSent $event) {
            return $event->content === '多个 空格';
        });
    }

    // ── 限流 ──

    public function test_exceeding_rate_limit_returns_429(): void
    {
        // 上限 30 次 / 10 秒，连发 31 次应该被拦
        for ($i = 1; $i <= 30; $i++) {
            $this->sendBarrage('刷屏第 '.$i.' 条', $this->user->id)->assertStatus(202);
        }

        $response = $this->sendBarrage('第 31 条应该被拦', $this->user->id);

        $response->assertStatus(429);
        $response->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    public function test_rate_limit_is_per_user(): void
    {
        // 用户 A 打满额度
        for ($i = 1; $i <= 31; $i++) {
            $this->sendBarrage('A 的刷屏 '.$i, $this->user->id);
        }

        // 同一门课的另一位用户不该受影响。
        // 如果限流键写成全局（或按房间），一个刷屏的人会让整个房间
        // 所有人都发不出去 —— 这是限流设计里最常见的粒度错误。
        $other = User::create([
            'name'     => '无辜用户',
            'email'    => 'innocent@edu-lab.test',
            'password' => bcrypt('secret'),
        ]);

        Enrollment::create([
            'user_id'     => $other->id,
            'course_id'   => $this->course->id,
            'status'      => 1,
            'enrolled_at' => now(),
        ]);

        $response = $this->sendBarrage('我是无辜的', $other->id);

        $response->assertStatus(202);
    }
}
