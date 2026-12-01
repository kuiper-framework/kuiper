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

namespace kuiper\runtime;

use function kuiper\helper\describe_error;

use kuiper\runtime\event\RequestFinished;
use kuiper\runtime\event\RequestStarted;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 请求生命周期事件的分发辅助.
 *
 * 三种 runtime（php 内置 web server / Swoole / FrankenPHP）共用，
 * 保证事件语义一致：请求开始分发 {@see RequestStarted}，请求结束
 * （无论成功还是抛异常）分发 {@see RequestFinished}。
 *
 * 事件分发失败不影响业务响应，只记录日志。
 */
trait RequestLifecycleTrait
{
    /**
     * 分发请求开始事件.
     */
    protected function dispatchRequestStarted(
        ?EventDispatcherInterface $dispatcher,
        ServerRequestInterface $request,
        string $runtime,
    ): void {
        if (null === $dispatcher) {
            return;
        }

        try {
            $dispatcher->dispatch(new RequestStarted($request, $runtime));
        } catch (\Throwable $e) {
            error_log('[kuiper\runtime] dispatch RequestStarted failed: '.describe_error($e));
        }
    }

    /**
     * 分发请求结束事件.
     */
    protected function dispatchRequestFinished(
        ?EventDispatcherInterface $dispatcher,
        ServerRequestInterface $request,
        ?ResponseInterface $response,
        ?\Throwable $exception,
        float $duration,
        string $runtime,
    ): void {
        if (null === $dispatcher) {
            return;
        }

        try {
            $dispatcher->dispatch(new RequestFinished($request, $response, $exception, $duration, $runtime));
        } catch (\Throwable $e) {
            error_log('[kuiper\runtime] dispatch RequestFinished failed: '.describe_error($e));
        }
    }

    /**
     * 计算耗时（秒）.
     */
    protected function elapsedSeconds(float $startNanos): float
    {
        return (hrtime(true) - $startNanos) / 1_000_000_000;
    }

    /**
     * 输出 PSR-7 响应（状态码 + 逐个 header + body）.
     *
     * 供 PHP 内置 server / FrankenPHP worker 两个 runner 共用，
     * 避免 emit 逻辑两份实现互相漂移.
     */
    protected function emitResponse(ResponseInterface $response): void
    {
        $statusCode = $response->getStatusCode();
        http_response_code($statusCode);
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                header(sprintf('%s: %s', $name, $value), false, $statusCode);
            }
        }
        echo (string) $response->getBody();
    }
}
