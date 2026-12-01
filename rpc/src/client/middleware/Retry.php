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

namespace kuiper\rpc\client\middleware;

use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\exception\RequestException;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * @todo implement with kuiper/resilience RetryFactory
 *
 * @see https://github.com/kuiper-framework/resilience
 */
class Retry implements MiddlewareInterface
{
    /**
     * @param int                          $maxAttempts        Maximum retry attempts
     * @param int                          $waitMs             Base wait time in milliseconds (exponential backoff: waitMs * attempt)
     * @param array<mixed>                 $idempotentPatterns Method name patterns to retry. Use ['*'] for all, or specific
     *                                                         names/wildcards e.g. ['get*', 'find'].
     *                                                         默认空数组：只有显式声明为幂等的方法才重试，
     *                                                         「重试所有方法」会让非幂等写操作重复下单/扣款
     * @param (\Closure(float): void)|null $sleep              等待函数（参数为秒），null 时自动选择：
     *                                                         Swoole 协程内用协程 sleep（不阻塞 worker），否则 usleep
     */
    public function __construct(
        private readonly int $maxAttempts = 3,
        private readonly int $waitMs = 100,
        private readonly array $idempotentPatterns = [],
        private readonly ?\Closure $sleep = null,
    ) {
    }

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        if (!$this->isRetryable($request)) {
            return $handler->handle($request);
        }

        $lastException = null;
        for ($attempt = 1; $attempt <= $this->maxAttempts; ++$attempt) {
            try {
                return $handler->handle($request);
            } catch (ConnectionException|RequestException $e) {
                $lastException = $e;
                if ($attempt < $this->maxAttempts) {
                    $this->sleep($this->waitMs * $attempt / 1000);
                    continue;
                }
            }
        }
        throw $lastException ?? new \RuntimeException('Retry exhausted');
    }

    /**
     * 等待指定秒数：协程环境用 \Swoole\Coroutine::sleep 避免阻塞整个 worker 线程.
     */
    private function sleep(float $seconds): void
    {
        if (null !== $this->sleep) {
            ($this->sleep)($seconds);

            return;
        }
        if (extension_loaded('swoole') && \Swoole\Coroutine::getCid() >= 0) {
            \Swoole\Coroutine::sleep($seconds);

            return;
        }
        usleep((int) ($seconds * 1000000));
    }

    private function isRetryable(RpcRequestInterface $request): bool
    {
        $method = $request->getRpcMethod();
        $methodName = $method->getMethodName();

        foreach ($this->idempotentPatterns as $pattern) {
            if (!is_string($pattern)) {
                continue;
            }
            if ('*' === $pattern || $pattern === $methodName) {
                return true;
            }
            if (false !== strpos($pattern, '*')) {
                $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/';
                if (preg_match($regex, $methodName)) {
                    return true;
                }
            }
        }

        return false;
    }
}
