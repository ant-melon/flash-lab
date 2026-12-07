<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * 业务异常基类。
 *
 * 为什么需要它，而不是直接 abort(404)：
 *   abort() 只带 HTTP 状态码，无法携带「机器可读的业务错误码」和
 *   「额外的上下文」。前端做错误分支处理时，只能靠匹配中文 message，
 *   一旦文案改动就全线崩。业务异常把这两层信息显式化：
 *
 *     throw new BusinessException('COURSE_NOT_FOUND', '课程不存在', 404);
 *
 *   响应体固定为：
 *     {
 *       "error": { "code": "COURSE_NOT_FOUND", "message": "课程不存在" },
 *       "request_id": "..."
 *     }
 *
 * 设计约束：
 *   1. code 用大写下划线常量式字符串，与前端共享一份枚举，
 *      不随文案调整而变化。
 *   2. message 是给人看的，可以国际化；code 是给程序看的，永不翻译。
 *   3. HTTP 状态码由具体异常决定，基类只持有。
 */
class BusinessException extends RuntimeException
{
    /**
     * @param string          $errorCode 机器可读错误码，如 COURSE_NOT_FOUND
     * @param string          $message   面向用户的提示文案
     * @param int             $statusCode HTTP 状态码
     * @param array<string,mixed> $context 附加上下文，仅进日志，不进响应体
     *                                     （避免把内部细节泄漏给客户端）
     * @param Throwable|null  $previous  原始异常，便于保留堆栈
     */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $statusCode = 400,
        private readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string,mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}
