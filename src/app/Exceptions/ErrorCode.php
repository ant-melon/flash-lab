<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * 业务错误码的单一真相源。
 *
 * 为什么集中定义而不是散落在各控制器里写字面量：
 *   1. 前端需要一份可枚举的错误码清单来做分支处理，
 *      散落的字面量没法保证「改了后端忘了改前端」；
 *   2. 重复的字符串字面量在代码里搜不干净，重构时容易漏；
 *   3. 集中声明后可以一眼看出错误码是否有冲突、是否单调。
 *
 * 命名规范：
 *   <资源>_<问题>，全大写下划线。
 *   NOT_FOUND 系列统一 404，FORBIDDEN 系列统一 403，
 *   参数问题统一 422，服务端未知问题统一 500。
 */
final class ErrorCode
{
    // ── 通用 ──
    public const VALIDATION_FAILED = 'VALIDATION_FAILED';        // 422
    public const UNAUTHENTICATED  = 'UNAUTHENTICATED';           // 401
    public const FORBIDDEN        = 'FORBIDDEN';                 // 403
    public const NOT_FOUND        = 'NOT_FOUND';                 // 404
    public const INTERNAL_ERROR   = 'INTERNAL_ERROR';            // 500
    public const SERVICE_DEGRADED = 'SERVICE_DEGRADED';          // 503（限流依赖不可用，fail-closed）

    // ── 课程 ──
    public const COURSE_NOT_FOUND = 'COURSE_NOT_FOUND';          // 404

    // ── 电子书 ──
    public const EBOOK_NOT_FOUND       = 'EBOOK_NOT_FOUND';       // 404
    public const EBOOK_FILE_MISSING    = 'EBOOK_FILE_MISSING';    // 404
    public const EBOOK_LINK_INVALID    = 'EBOOK_LINK_INVALID';    // 403（签名无效/过期）

    // ── 选课 ──
    public const ENROLLMENT_ALREADY_EXISTS = 'ENROLLMENT_ALREADY_EXISTS'; // 409
    public const ENROLLMENT_BUSY           = 'ENROLLMENT_BUSY';           // 409（抢锁失败）

    /*
     * ⚠️ 当前未被引用 —— 这是刻意的预留，不是漏实现。
     *
     * 「名额已满」需要 courses 表有 capacity 字段 + enrollments 计数校验，
     * 属于业务功能，与高并发优化无关，本项目（技术储备，弱化交易域）不做。
     * 但错误码先占位：错误码清单一旦发给前端就要保持稳定，
     * 后补一个码比后改一个码的语义代价小。
     *
     * 若将来实现，注意不要在事务外先 COUNT 再 INSERT ——
     * 那样两个并发请求会同时通过校验，必须用
     * INSERT ... SELECT WHERE (SELECT COUNT(*)) < capacity
     * 或在容量行上 SELECT ... FOR UPDATE。
     */
    public const COURSE_FULL = 'COURSE_FULL'; // 409（名额已满，未实现）

    // ── 直播 / 弹幕（阶段3 · ③）──
    public const LIVE_ROOM_NOT_FOUND = 'LIVE_ROOM_NOT_FOUND';    // 404
    public const RATE_LIMITED        = 'RATE_LIMITED';           // 429（入口令牌桶 + 弹幕刷屏保护）
}
