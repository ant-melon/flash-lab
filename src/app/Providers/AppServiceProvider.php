<?php

namespace App\Providers;

use App\Models\User;
use App\Redis\SentinelPhpRedisConnector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerHeaderTokenGuard();
        $this->registerRedisSentinelDriver();
    }

    /**
     * 注册 Sentinel 感知的 Redis 驱动（Redis 高可用专题）。
     *
     * 只有当 .env 里 REDIS_CLIENT=phpredis-sentinel 时才会被
     * RedisManager::connector() 选中；日常单节点仍走框架自带的
     * phpredis 驱动，零行为变化。
     *
     * 注册时机放在 boot 而不是 register：RedisServiceProvider 是延迟
     * 服务提供者，这里通过 Redis facade 触发解析后调用 extend()
     * 注册自定义 creator，等真正建立连接时即可使用。
     */
    private function registerRedisSentinelDriver(): void
    {
        Redis::extend('phpredis-sentinel', fn () => new SentinelPhpRedisConnector);
    }

    /**
     * 注册「从请求头识别用户」的认证驱动（阶段3 · 弹幕鉴权配套）
     *
     * ── 为什么需要它 ──
     *
     * 项目到阶段3 还没有登录体系（认证属于阶段4）。但 Reverb 的私有频道
     * 必须鉴权，鉴权回调依赖 $request->user()，没有登录态就是 null，
     * 结果会是「所有私有频道一律 403」，弹幕功能直接不可用。
     *
     * 为了不把阶段4 的整套认证（Sanctum 表、发 token 接口、刷新逻辑）
     * 提前搬进来淹没本节重点，这里用最小可行方案：读 X-User-Id 请求头。
     *
     * ⚠️ 安全边界（必须写明，否则会被误用到生产）：
     *    这个方案不具备任何安全性 —— 客户端伪造一个 header 就能冒充任何人。
     *    它仅适用于本地教学与压测。生产必须换成真实凭证（Sanctum token /
     *    JWT / session），届时只需替换下方回调里的身份解析逻辑，
     *    频道鉴权与业务代码一行都不用改 —— 这是刻意留的接缝。
     *
     * ── 为什么用 viaRequest 而不是自己写中间件塞 setUserResolver ──
     *
     *   1. setUserResolver 是请求级全局覆盖，会干扰其他中间件的判断；
     *      guard 作用域明确，只在指定 guard 上生效；
     *   2. 频道鉴权可以用 ['guards' => ['header-token']] 精确指定用它，
     *      不会影响 web 路由的 session 认证；
     *   3. 走 guard 后 $request->user()、Auth::id() 等框架惯用写法都正常，
     *      业务代码不需要知道身份来自 header 还是 session。
     *
     * ── 回调约定 ──
     *
     * viaRequest 的闭包由 RequestGuard 调用，返回值既可以是
     * Authenticatable 实例，也可以是 null。RequestGuard::user() 会把结果
     * 缓存到 $this->user，但注意它用 is_null 判断缓存，所以返回 null 时
     * 每次调用都会重新执行闭包 —— 单次请求内多次调 user() 会重复查库。
     * 这在弹幕场景可接受（一次请求最多查一两次），若将来要求严格，
     * 应在闭包内做请求级静态缓存。
     */
    private function registerHeaderTokenGuard(): void
    {
        Auth::viaRequest('header-token', function ($request) {
            $raw = $request->header('X-User-Id');

            // 非纯数字一律视为「认不出」，返回 null 而不是抛异常 ——
            // 未认证是正常状态，不是错误。交给 auth 中间件 / 频道鉴权去拒绝。
            //
            // 不用 (int) 强转：'abc' 会变成 0，一个看似合法的 id，
            // 把真实的无效输入隐藏掉，排查时很难发现。
            if ($raw === null || ! ctype_digit((string) $raw)) {
                return null;
            }

            return User::find((int) $raw);
        });
    }
}
