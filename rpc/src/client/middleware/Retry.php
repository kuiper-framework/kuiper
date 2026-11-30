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
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * @todo implement with kuiper/resilience RetryFactory
 *
 * @see https://github.com/kuiper-framework/resilience
 */
class Retry implements MiddlewareInterface
{
    /**
     * @param int          $maxAttempts        Maximum retry attempts
     * @param int          $waitMs             Base wait time in milliseconds (exponential backoff: waitMs * attempt)
     * @param array<mixed> $idempotentPatterns Method name patterns to retry. Use ['*'] for all, or specific names/wildcards e.g. ['get*', 'find']
     *                                         Empty array means no method is retried.
     */
    public function __construct(
        private readonly int $maxAttempts = 3,
        private readonly int $waitMs = 100,
        private readonly array $idempotentPatterns = ['*'],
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
                    usleep($this->waitMs * 1000 * $attempt);
                    continue;
                }
            }
        }
        throw $lastException ?? new \RuntimeException('Retry exhausted');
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
