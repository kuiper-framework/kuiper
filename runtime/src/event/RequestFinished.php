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

namespace kuiper\runtime\event;

use kuiper\event\TelemetryFlushable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 请求结束事件：应用处理完请求之后分发（成功或异常都会分发）.
 *
 * 常驻进程里这是"请求边界"的位置——PHP 没有常驻定时线程，OpenTelemetry 的
 * span 与指标在这里冲刷最合适（见 `kuiper\otel\event\FlushTelemetryOnRequest`）。
 */
final class RequestFinished implements TelemetryFlushable
{
    /**
     * @param ServerRequestInterface $request   请求
     * @param ResponseInterface|null $response  响应；抛出异常时为 null
     * @param \Throwable|null        $exception 处理过程中的异常；正常完成时为 null
     * @param float                  $duration  处理耗时（秒）
     * @param string                 $runtime   运行模式：php / swoole / frankenphp
     */
    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly ?ResponseInterface $response,
        private readonly ?\Throwable $exception,
        private readonly float $duration,
        private readonly string $runtime,
    ) {
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getResponse(): ?ResponseInterface
    {
        return $this->response;
    }

    public function getException(): ?\Throwable
    {
        return $this->exception;
    }

    /**
     * 处理耗时（秒）.
     */
    public function getDuration(): float
    {
        return $this->duration;
    }

    public function getRuntime(): string
    {
        return $this->runtime;
    }

    /**
     * 是否以异常结束.
     */
    public function isFailed(): bool
    {
        return null !== $this->exception;
    }
}
