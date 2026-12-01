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

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\AccessLogField;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * Logs RPC request start, end (duration), and outcome.
 *
 * Duration semantics:
 *   - If this middleware is the LAST in the chain (closest to transport), duration
 *     reflects transport + codec + reflection overhead.
 *   - If other middlewares are added after this one, those middlewares' processing
 *     time is included in the duration.
 *
 * For pure transport timing, place AccessLog as the last middleware.
 */
class AccessLog implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $endpoint = $request->getEndpoint();
        $method = $request->getRpcMethod();
        $serviceLocator = $method->getServiceLocator();
        $startTime = microtime(true);

        try {
            $response = $handler->handle($request);
            $duration = (microtime(true) - $startTime) * 1000;

            $this->logger?->info('rpc request', [
                'endpoint' => $endpoint ? $endpoint->getAddress() : 'unknown',
                AccessLogField::SERVICE => $serviceLocator->getName(),
                AccessLogField::METHOD => $method->getMethodName(),
                AccessLogField::TOTAL_DURATION_MS => round($duration, 2),
                AccessLogField::SUCCESS => null === $response->getError(),
            ]);

            return $response;
        } catch (\Throwable $error) {
            $duration = (microtime(true) - $startTime) * 1000;

            $this->logger?->error('rpc request failed', [
                'endpoint' => $endpoint ? $endpoint->getAddress() : 'unknown',
                AccessLogField::SERVICE => $serviceLocator->getName(),
                AccessLogField::METHOD => $method->getMethodName(),
                AccessLogField::TOTAL_DURATION_MS => round($duration, 2),
                'error' => $error->getMessage(),
            ]);

            throw $error;
        }
    }
}
