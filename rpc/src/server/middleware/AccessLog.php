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

use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\message\RpcMethodInterface;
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
 * 与传输层访问日志（web 的 AccessLog）的分工：
 *
 * - 传输层记「请求到达 + HTTP 状态」——JSON-RPC 业务错误在 HTTP 层仍是 200，
 *   传输层看不出成败；
 * - 这里记「这次调用业务上成没成」——成功、业务失败（响应带 error）、异常三类可辨识，
 *   失败时附带失败原因类型（error_type）与原因描述（error）。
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
     * @param float         $sampleRate    采样率，取值 [0, 1]，1 表示全部记录；
     *                                     失败请求（错误响应/异常）不参与采样，始终记录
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
        $startTime = microtime(true);

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $error) {
            $this->logger?->error(
                'rpc server request failed',
                $this->buildContext($rpcMethod, $startTime, false, $error)
            );

            throw $error;
        }

        $error = $response->getError();
        $success = null === $error;
        if (!$this->shouldLog($request, $response, $success)) {
            return $response;
        }

        $this->logger?->info(
            'rpc server request',
            $this->buildContext($rpcMethod, $startTime, $success, $error)
        );

        return $response;
    }

    /**
     * 组装日志上下文：成功、失败、异常三类共用同一套字段，便于日志侧统一解析.
     *
     * 失败原因取根因：服务端会把业务异常包成 JsonRpcServerException
     * （error message 透传，previous 指向原始异常），运维关心的是根因类型.
     *
     * @return array<string, mixed>
     */
    private function buildContext(
        RpcMethodInterface $rpcMethod,
        float $startTime,
        bool $success,
        ?\Throwable $error,
    ): array {
        $context = [
            AccessLogField::SERVICE => $rpcMethod->getServiceLocator()->getName(),
            AccessLogField::METHOD => $rpcMethod->getMethodName(),
            AccessLogField::TOTAL_DURATION_MS => round((microtime(true) - $startTime) * 1000, 2),
            AccessLogField::SUCCESS => $success,
        ];
        if (null !== $error) {
            $rootError = $error;
            while (null !== $rootError->getPrevious()) {
                $rootError = $rootError->getPrevious();
            }
            $context[AccessLogField::ERROR_TYPE] = self::errorType($rootError);
            $context[AccessLogField::ERROR] = $rootError->getMessage();
            if ($error instanceof JsonRpcServerException) {
                $context[AccessLogField::ERROR_CODE] = $error->getErrorCode()->value;
            }
        }

        return $context;
    }

    /**
     * 失败原因类型：异常类的短名（不含命名空间）.
     *
     * 日志面向人读与看板聚合，完整命名空间噪音大；定位到具体类还需要
     * 结合 error message 与调用栈。
     */
    private static function errorType(\Throwable $error): string
    {
        $class = get_debug_type($error);
        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }

    /**
     * 判断本次请求是否需要记录日志.
     */
    private function shouldLog(RpcRequestInterface $request, RpcResponseInterface $response, bool $success): bool
    {
        if (null !== $this->requestFilter && !($this->requestFilter)($request, $response)) {
            return false;
        }

        // 失败不参与采样：语义层访问日志的价值就是业务成败可见，
        // 采样把失败一起丢掉等于丢掉了告警信号（采样只作用于成功请求）
        if (!$success) {
            return true;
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
