<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\resilience\tests\support;

/**
 * 捕获一次调用结果的辅助对象，仅用于测试.
 *
 * 与 {@see \Throwable} 无关的返回值类型无法静态确定，因此结果使用 mixed。
 */
final class TryCall
{
    /**
     * @param mixed           $result    调用返回值
     * @param \Exception|null $exception 调用抛出的异常
     */
    private function __construct(private readonly mixed $result, private readonly ?\Exception $exception)
    {
    }

    /**
     * 执行一次调用并捕获异常.
     *
     * @param callable $call    待执行的调用
     * @param mixed    ...$args 调用参数
     *
     * @return TryCall 调用结果
     */
    public static function call(callable $call, ...$args): TryCall
    {
        $result = null;
        $exception = null;
        try {
            $result = call_user_func_array($call, $args);
        } catch (\Exception $e) {
            $exception = $e;
        }

        return new self($result, $exception);
    }

    /**
     * 本次调用是否抛出异常.
     */
    public function isFailure(): bool
    {
        return isset($this->exception);
    }

    /**
     * 返回调用返回值.
     *
     * @return mixed 调用返回值
     */
    public function getResult(): mixed
    {
        return $this->result;
    }

    /**
     * 返回调用抛出的异常.
     *
     * @return \Exception|null 异常，没有则返回 null
     */
    public function getException(): ?\Exception
    {
        return $this->exception;
    }
}
