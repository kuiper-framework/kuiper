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
        // timeout 与 connect_timeout 各自独立处理：配了就用配的（非法值回落到默认值），
        // 没配的取各自默认值。
        // 这里不能用「两个参数一起判断」的条件来赋值：isset($a, $b) 要求全部参数
        // 都不为 null 才返回 true，「只配一个」时条件不成立，已配置的值会被默认值覆盖。
        if (!isset($options['timeout'], $options['connect_timeout'])
            || !is_numeric($options['timeout'] ?? null)
            || !is_numeric($options['connect_timeout'] ?? null)
        ) {
            // set default timeout
            $options['timeout'] = $this->timeoutValue($options['timeout'] ?? null, self::DEFAULT_TIMEOUT);
            $options['connect_timeout'] = $this->timeoutValue($options['connect_timeout'] ?? null, $options['timeout']);
        }
        if (!isset($options['handler'])) {
            $options['handler'] = HandlerStack::create();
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
            $options['handler']->push($middleware);
        }
        if (!empty($options['retry'])) {
            if (is_callable($options['retry'])) {
                $options['handler']->push($options['retry']);
            } else {
                $options['handler']->push(Middleware::retry($this->createRetryCallback((int) $options['retry'])));
            }
        }
        if (!empty($options['middleware'])) {
            foreach ($options['middleware'] as $middleware) {
                $options['handler']->push($middleware);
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
        return static function ($retries, RequestInterface $req, ?ResponseInterface $resp = null, ?\Exception $e = null) use ($maxRetries): bool {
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
