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

namespace kuiper\rpc\server\middleware;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\AccessLogField;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * RPC 服务端访问日志中间件.
 *
 * 记录服务名、方法名、耗时和处理结果；处理过程中抛出异常时同样记录日志，然后继续向上抛出。
 *
 * 与客户端的 kuiper\rpc\client\middleware\AccessLog 保持一致的写法：
 * 直接使用 PSR-3 Logger，不依赖 web 组件的日志上下文（rpc 组件不应反向依赖 web 组件）。
 * Logger 由容器的 LoggerAwareInterface 注入机制提供（见 LoggerConfiguration），
 * 未注入时使用 null，调用点统一使用 `?->`。
 *
 * @see \kuiper\rpc\client\middleware\AccessLog
 */
class AccessLog implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * 日志过滤回调，签名 function (RpcRequestInterface $request, RpcResponseInterface $response): bool，
     * 返回 false 表示本次请求不记录日志.
     *
     * @var callable|null
     */
    private $requestFilter;

    /**
     * @param callable|null $requestFilter 日志过滤回调，null 表示不过滤
     * @param float         $sampleRate    采样率，取值 (0, 1]，1 表示全部记录
     */
    public function __construct(
        ?callable $requestFilter = null,
        private readonly float $sampleRate = 1.0,
    ) {
        $this->requestFilter = $requestFilter;
    }

    /**
     * {@inheritDoc}
     */
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $rpcMethod = $request->getRpcMethod();
        $serviceLocator = $rpcMethod->getServiceLocator();
        $startTime = microtime(true);

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $error) {
            $this->logger?->error('rpc server request failed', [
                AccessLogField::SERVICE => $serviceLocator->getName(),
                AccessLogField::METHOD => $rpcMethod->getMethodName(),
                AccessLogField::TOTAL_DURATION_MS => round((microtime(true) - $startTime) * 1000, 2),
                'error' => $error->getMessage(),
            ]);

            throw $error;
        }

        if (!$this->shouldLog($request, $response)) {
            return $response;
        }

        $this->logger?->info('rpc server request', [
            AccessLogField::SERVICE => $serviceLocator->getName(),
            AccessLogField::METHOD => $rpcMethod->getMethodName(),
            AccessLogField::TOTAL_DURATION_MS => round((microtime(true) - $startTime) * 1000, 2),
            AccessLogField::SUCCESS => null === $response->getError(),
        ]);

        return $response;
    }

    /**
     * 判断本次请求是否需要记录日志.
     */
    private function shouldLog(RpcRequestInterface $request, RpcResponseInterface $response): bool
    {
        if (null !== $this->requestFilter && !($this->requestFilter)($request, $response)) {
            return false;
        }

        if ($this->sampleRate >= 1.0) {
            return true;
        }

        if ($this->sampleRate <= 0.0) {
            return false;
        }

        return random_int(0, PHP_INT_MAX) / PHP_INT_MAX <= $this->sampleRate;
    }
}
