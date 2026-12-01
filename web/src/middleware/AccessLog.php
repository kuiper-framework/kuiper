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

namespace kuiper\web\middleware;

use kuiper\web\logging\LogContext;
use kuiper\web\logging\LogFormatterInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class AccessLog implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @var callable|null
     */
    private $requestFilter;

    private readonly LogContext $logContext;

    /**
     * AccessLog constructor.
     *
     * @param LogFormatterInterface $formatter     日志格式化器
     * @param callable|null         $requestFilter 请求过滤器
     * @param float                 $sampleRate    采样率,必须在 0.0 到 1.0 之间
     *
     * @throws \InvalidArgumentException 如果 sampleRate 不在有效范围内
     */
    public function __construct(
        private readonly LogFormatterInterface $formatter,
        ?callable $requestFilter = null,
        private readonly float $sampleRate = 1.0,
    ) {
        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \InvalidArgumentException('sampleRate must be between 0.0 and 1.0');
        }
        $this->requestFilter = $requestFilter;
        $this->logContext = new LogContext();
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = $this->logContext->withRequest($request);
        try {
            $response = $handler->handle($request);

            // 检查请求过滤器
            if (null !== $this->requestFilter) {
                $shouldLog = ($this->requestFilter)($request, $response);
                if (!$shouldLog) {
                    return $response;
                }
            }

            // 检查采样率
            if ($this->sampleRate < 1.0 && !$this->shouldSample()) {
                return $response;
            }

            $context->update($response);
            $this->log($context);

            return $response;
        } catch (\Throwable $error) {
            $context->update(null, $error);
            $this->log($context);
            throw $error;
        }
    }

    /**
     * 判断是否应该采样记录日志.
     *
     * 使用 cryptographically secure 的随机数生成器确保采样的随机性
     */
    private function log(LogContext $context): void
    {
        $args = array_values($this->formatter->format($context));
        $message = $args[0] ?? '';
        $args[0] = is_string($message) ? $message : (is_scalar($message) ? (string) $message : '');
        if (isset($args[1]) && is_array($args[1])) {
            $this->logger?->info($args[0], $args[1]);

            return;
        }
        $this->logger?->info($args[0]);
    }

    private function shouldSample(): bool
    {
        if ($this->sampleRate <= 0.0) {
            return false;
        }

        // 使用 random_int 提供更安全的随机性,防止预测
        // 对于高流量场景,性能影响可以忽略
        try {
            return random_int(0, PHP_INT_MAX) / PHP_INT_MAX <= $this->sampleRate;
        } catch (\Exception $e) {
            // 如果 random_int 失败,回退到 mt_rand
            return (mt_rand(0, PHP_INT_MAX) / PHP_INT_MAX) <= $this->sampleRate;
        }
    }
}
