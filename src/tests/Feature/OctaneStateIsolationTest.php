<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LiveRoom;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Octane 无状态隔离测试（阶段4 验收项：无状态污染）
 *
 * ── 这个测试在测什么 ──
 * 静态扫描只能发现「明显的」污染源（static 属性、单例等）。
 * 真正的杀手是框架内部的隐式缓存 —— 它不在我们的 app/ 代码里，
 * 静态扫描完全看不见，但同样会在常驻进程里跨请求泄漏。
 *
 * 本项目已确认存在一个这样的隐患：
 *   Illuminate\Auth\RequestGuard 把解析出的 user 存在 $this->user，
 *   而 setRequest()（vendor/.../RequestGuard.php:80）只替换 request，
 *   【不清空 $this->user】。
 *
 * php-fpm 下无影响：每个请求都是新容器，guard 实例也是新的。
 * Octane 下 worker 常驻，容器与 guard 实例都被复用 ——
 * 若没有框架的清理逻辑，请求 B（用户 2）会拿到请求 A（用户 1）的身份。
 *
 * ── 为什么用 forgetGuards() 而不是「什么都不做」──
 * 这里有个容易被误解的点：测试里显式调用 auth->forgetGuards()，
 * 不是在「帮框架擦屁股」，而是在模拟 Octane 的 FlushAuthenticationState
 * 监听器所做的事。Octane 在每次 RequestReceived 时都会触发它
 * （见 config/octane.php 的 Octane::prepareApplicationForNextRequest()）。
 *
 * 所以本测试的断言逻辑是：
 *   1. 不调 forgetGuards 时，同一个 guard 实例会复用旧 user
 *      → 证明「这个隐患真实存在」，不是理论担忧；
 *   2. 调了 forgetGuards 后，身份正确切换
 *      → 证明「框架的清理逻辑足以解决它」，不需要我们自己写 listener。
 *
 * 这两条一起构成完整论证：隐患是真的，但已有防御是有效的。
 *
 * ── 为什么不启真正的 Octane 进程来测 ──
 * 在单测里拉一个 FrankenPHP 子进程代价太大（要真实端口、要等启动、
 * 还不好断言内部状态）。这里用「模拟常驻进程的容器复用」来等价验证：
 * 关键点在于 guard 实例是否被复用，而这一点在单进程内完全可以重现。
 * 端到端的真实进程验证放在压测与手工验证里做（见阶段4 文档）。
 */
class OctaneStateIsolationTest extends TestCase
{
    private User $alice;
    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        // 不用 RefreshDatabase 的完整迁移，只需要最小的表结构。
        // 复用 ProgressAsyncTest 等已有测试的建表方式太啰嗦，
        // 这里直接用 migrate 跑全部迁移（sqlite::memory: 下很快）。
        $this->artisan('migrate');

        $this->alice = User::create([
            'name' => 'Alice',
            'email' => 'alice@octane.test',
            'password' => bcrypt('password'),
        ]);

        $this->bob = User::create([
            'name' => 'Bob',
            'email' => 'bob@octane.test',
            'password' => bcrypt('password'),
        ]);
    }

    /**
     * 核心测试：同一个 guard 实例在两次请求之间，
     * 若不做 forgetGuards，会复用第一个用户。
     *
     * 这条断言的作用是【证明隐患真实存在】——
     * 如果哪天 Laravel 改了 RequestGuard 的行为（setRequest 会清 user），
     * 这个测试会失败，提醒我们「前提变了，Octane 的依赖假设要重新评估」。
     */
    public function test_request_guard_caches_user_across_requests_without_forget(): void
    {
        // ── 请求 A：用户 Alice ──
        $requestA = $this->makeRequestWithUserId($this->alice->id);
        $this->app->instance('request', $requestA);

        $userA = Auth::guard('header-token')->user();
        $this->assertNotNull($userA, '第一次请求应解析出用户');
        $this->assertSame($this->alice->id, $userA->id);

        // ── 请求 B：用户 Bob ──
        // 关键：不调用 forgetGuards，直接换 request。
        // 这模拟了「Octane 没有清理逻辑」时会发生什么。
        $requestB = $this->makeRequestWithUserId($this->bob->id);
        $this->app->instance('request', $requestB);

        $userB = Auth::guard('header-token')->user();

        // 隐患在此显形：拿到的仍是 Alice，不是 Bob。
        // 这不是 bug —— 这是 RequestGuard 的缓存行为，也是为什么
        // Octane 必须有 FlushAuthenticationState。
        $this->assertNotNull($userB);
        $this->assertSame(
            $this->alice->id,
            $userB->id,
            'RequestGuard 会缓存 user；若不 forgetGuards，第二次请求仍拿到第一个用户。'
            .' 这说明跨请求身份泄漏的隐患真实存在。',
        );
    }

    /**
     * 验证框架的清理逻辑（Octane 的 FlushAuthenticationState 所做之事）
     * 足以解决上面的隐患。
     *
     * 这是「审计通过」的真正依据：不是我们代码里没问题，
     * 而是框架的清理机制在场且有效。
     */
    public function test_forget_guards_isolates_identity_between_requests(): void
    {
        // ── 请求 A：Alice ──
        $this->app->instance('request', $this->makeRequestWithUserId($this->alice->id));
        $this->assertSame($this->alice->id, Auth::guard('header-token')->user()?->id);

        // ── 模拟 Octane 的 RequestReceived 监听器 ──
        // 这正是 Laravel\Octane\Listeners\FlushAuthenticationState 内部做的事。
        Auth::forgetGuards();

        // ── 请求 B：Bob ──
        $this->app->instance('request', $this->makeRequestWithUserId($this->bob->id));

        $this->assertSame(
            $this->bob->id,
            Auth::guard('header-token')->user()?->id,
            'forgetGuards 后应正确切换到第二个用户，身份不得泄漏。',
        );
    }

    /**
     * 验证 config 在请求间不被污染。
     *
     * Octane 下 config 是 worker 启动时的快照（尤其执行 config:cache 后）。
     * 若某处代码在请求内写了 config(['x' => ...])，后续所有请求都会读到
     * 被改过的值 —— 这是最隐蔽的一类污染，因为它「看起来能工作」。
     *
     * 本测试确认运行时写入确实会影响后续读取（证明风险机制真实存在），
     * 同时确认我们没有在 app 代码里这么干（静态审计第 3 项已覆盖）。
     */
    public function test_config_changes_leak_between_requests_unless_reverted(): void
    {
        $original = config('features.progress_async_enabled');

        // 模拟「某个请求在运行时改了配置」
        config(['features.progress_async_enabled' => ! $original]);

        // 下一个请求会读到被改过的值 —— 这就是泄漏
        $this->assertNotSame(
            $original,
            config('features.progress_async_enabled'),
            'config 运行时修改会持续生效；Octane 下这会污染后续请求。',
        );

        // 还原，避免影响同进程内后续测试
        config(['features.progress_async_enabled' => $original]);
    }

    /**
     * 验证弹幕频道鉴权在身份切换后不会误判。
     *
     * 这个场景最贴近真实风险：频道鉴权回调拿到的是 $user，
     * 若 $user 来自缓存的旧请求，用户 B 可能被当作已选课的用户 A
     * 而成功订阅别人的直播间。
     */
    public function test_channel_auth_uses_current_request_user_not_cached(): void
    {
        $course = Course::create([
            'title' => '测试课程',
            'slug' => 'octane-test-course',
            'teacher' => '测试讲师',
            'description' => '用于无状态测试',
            'price' => 0,
            'status' => 1,
        ]);

        $room = LiveRoom::create([
            'course_id' => $course->id,
            'title' => '测试直播间',
            'online_count' => 0,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
            'status' => 1,
        ]);

        // 只有 Alice 选了这门课，Bob 没选
        Enrollment::create([
            'user_id' => $this->alice->id,
            'course_id' => $course->id,
            'status' => 1,
            'enrolled_at' => now(),
        ]);

        // ── 请求 A：Alice 订阅（她有权限）──
        $this->app->instance('request', $this->makeRequestWithUserId($this->alice->id));
        Auth::forgetGuards();

        $channelCallback = $this->getChannelCallback('live-room.'.$room->id);
        $this->assertNotFalse(
            $channelCallback(Auth::guard('header-token')->user(), $room->id),
            'Alice 已选课，应允许订阅。',
        );

        // ── 请求 B：Bob 订阅（他没选课，必须被拒）──
        Auth::forgetGuards();
        $this->app->instance('request', $this->makeRequestWithUserId($this->bob->id));

        $this->assertFalse(
            $channelCallback(Auth::guard('header-token')->user(), $room->id),
            'Bob 未选课，必须拒绝。若身份泄漏成 Alice，这里会错误放行。',
        );
    }

    /**
     * 构造一个只带 X-User-Id 头的请求。
     *
     * 不用 $this->getJson() 是因为那会走完整 HTTP 栈、
     * 每次新建容器，反而掩盖了「容器复用」这个要测的点。
     * 这里直接构造 Request 对象并注入容器，精确控制复用边界。
     */
    private function makeRequestWithUserId(int $userId): \Illuminate\Http\Request
    {
        $request = \Illuminate\Http\Request::create(
            '/api/v1/courses',
            'GET',
            [],
            [],
            [],
            ['HTTP_X_USER_ID' => (string) $userId, 'HTTP_ACCEPT' => 'application/json'],
        );

        return $request;
    }

    /**
     * 从 Broadcast 注册表里取出【真实】的频道鉴权回调。
     *
     * ── 这里曾经是重复实现（2026-12-08 修正）──
     *
     * 原实现的注释说「运行时无法反射拿到，所以重新定义一个与
     * channels.php 逻辑等价的判定函数」，并自我辩解为「独立表达同一份契约」。
     * 这个说法站不住脚：
     *
     *   1. BroadcastManager 的 driver()->getChannels() 是 public，
     *      能直接拿到 channels.php 里注册的原始闭包（已实测确认）；
     *   2. 重写的那份**只验证了它自己**。channels.php 就算被改成
     *      `return true;`（任何登录用户都能进任何直播间），这测试依然全绿。
     *      也就是说它对这个安全边界提供零保护 —— 而它存在的唯一目的
     *      恰恰就是保护这个边界。
     *
     * 现在直接从注册表取，channels.php 一改，测试立刻跟着变。
     */
    private function getChannelCallback(string $channelName): \Closure
    {
        $broadcaster = $this->app->make(\Illuminate\Contracts\Broadcasting\Factory::class);

        // channels.php 里注册的键是带占位符的模式（live-room.{roomId}），
        // 而调用方传的是具体频道名（live-room.7），需要自己匹配一次。
        foreach ($broadcaster->driver()->getChannels() as $pattern => $callback) {
            if ($this->channelMatches($pattern, $channelName)) {
                return $callback;
            }
        }

        $this->fail("未在 Broadcast 注册表中找到频道 {$channelName} 的鉴权回调。".
            '检查 routes/channels.php 是否还注册了这个频道。');
    }

    /**
     * 频道模式匹配：把 `live-room.{roomId}` 转成 `live-room.[^.]+`。
     *
     * 只处理本项目用到的单层占位符，不做完整实现 ——
     * 宁可简单到一眼看懂，也不引入一个自己都可能写错的正则引擎。
     */
    private function channelMatches(string $pattern, string $channelName): bool
    {
        $regex = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^.]+', preg_quote($pattern, '#')).'$#';

        return (bool) preg_match($regex, $channelName);
    }
}
