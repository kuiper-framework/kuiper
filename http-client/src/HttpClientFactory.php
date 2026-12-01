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

namespace kuiper\http\client;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\MessageFormatter;
use GuzzleHttp\Middleware;
use kuiper\swoole\pool\ConnectionProxyGenerator;
use kuiper\swoole\pool\PoolFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class HttpClientFactory implements HttpClientFactoryInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * 未配置时的默认总超时（秒）.
     *
     * `connect_timeout` 未配置时按 `timeout` 推导，因此建连超时永远不会
     * 超过总超时——总超时本身就是所有请求耗时的上界。
     */
    public const DEFAULT_TIMEOUT = 60.0;

    public function __construct(private readonly PoolFactoryInterface $poolFactory)
    {
    }

    /**
     * @param array<mixed> $options
     */
    public function create(array $options = []): ClientInterface
    {
        // timeout 与 connect_timeout 逐键独立归一化：配了且合法就用配的，
        // 否则回落到各自默认值。不能合并成一个 isset($a, $b) 条件——它要求
        // 两个键都存在才成立，「只配一个」时会把已配置的值也覆盖成默认值。
        $options['timeout'] = $this->timeoutValue($options['timeout'] ?? null, self::DEFAULT_TIMEOUT);
        $options['connect_timeout'] = $this->timeoutValue($options['connect_timeout'] ?? null, $options['timeout']);
        // handler 归一化为 HandlerStack：Guzzle 文档允许传 callable handler，
        // 包一层 HandlerStack 才能 push 中间件；非 callable 的非法配置回落默认栈
        $handler = $options['handler'] ?? null;
        if (!$handler instanceof HandlerStack) {
            $handler = HandlerStack::create(is_callable($handler) ? $handler : null);
            $options['handler'] = $handler;
        }
        if (!empty($options['logging'])) {
            $format = $options['log_format'] ?? 'clf';
            // 命名格式（CLF/DEBUG/SHORT）大小写不敏感地映射到 Monolog 常量；
            // 自定义模板保持原样 —— MessageFormatter 的占位符大小写敏感，
            // strtoupper 会把 "{method}" 破坏成 "{METHOD}"，输出为空串
            if (is_string($format) && defined($constName = MessageFormatter::class.'::'.strtoupper($format))) {
                $format = constant($constName);
            }
            $formatter = new MessageFormatter(is_string($format) ? $format : null);
            $logLevel = $options['log_level'] ?? 'info';
            $level = match (is_string($logLevel) ? strtolower($logLevel) : 'info') {
                'alert' => 'alert',
                'critical' => 'critical',
                'debug' => 'debug',
                'emergency' => 'emergency',
                'error' => 'error',
                'notice' => 'notice',
                'warning' => 'warning',
                default => 'info',
            };
            $middleware = Middleware::log($this->logger ?? new \Psr\Log\NullLogger(), $formatter, $level);
            $handler->push($middleware);
        }
        if (!empty($options['retry'])) {
            if (is_callable($options['retry'])) {
                $handler->push($options['retry']);
            } elseif (is_numeric($options['retry'])) {
                $handler->push(Middleware::retry($this->createRetryCallback((int) $options['retry'])));
            }
        }
        $middlewares = $options['middleware'] ?? null;
        if (is_array($middlewares)) {
            foreach ($middlewares as $middleware) {
                if (is_callable($middleware)) {
                    $handler->push($middleware);
                }
            }
        }

        /** @var ClientInterface $client */
        $client = ConnectionProxyGenerator::create($this->poolFactory, ClientInterface::class, static function () use ($options) {
            return new Client($options);
        });

        return $client;
    }

    /**
     * 归一化超时值：非数值（null、空字符串、非法配置）回落到默认值.
     */
    private function timeoutValue(mixed $value, float $default): float
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return (float) $value;
    }

    public function createRetryCallback(int $maxRetries): callable
    {
        // Guzzle 传入的 retry decider 签名是 ?Throwable
        return static function ($retries, RequestInterface $req, ?ResponseInterface $resp = null, ?\Throwable $e = null) use ($maxRetries): bool {
            if ($retries >= $maxRetries) {
                return false;
            }
            if ($e instanceof ConnectException) {
                return true;
            }
            if (null !== $resp && $resp->getStatusCode() >= 500) {
                return true;
            }

            return false;
        };
    }
}
