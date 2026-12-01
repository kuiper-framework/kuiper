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

namespace kuiper\swoole\pool;

use kuiper\swoole\exception\ConnectionException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;

class Connection implements ConnectionInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    private readonly float $createdAt;

    public function __construct(
        private readonly int $id,
        private readonly mixed $resource,
    ) {
        $this->createdAt = microtime(true);
        $this->setLogger(new NullLogger());
    }

    /**
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    public function getResource(): mixed
    {
        return $this->resource;
    }

    public function getCreatedAt(): float
    {
        return $this->createdAt;
    }

    public function close(): void
    {
        if (!\is_object($this->resource)) {
            return;
        }

        $errors = [];
        $attemptedMethods = [];

        foreach (['close', 'disconnect'] as $method) {
            if (!method_exists($this->resource, $method)) {
                continue;
            }
            $attemptedMethods[] = $method;
            try {
                $this->resource->$method();

                $this->logger?->debug('Connection closed successfully', [
                    'connection_id' => $this->id,
                    'resource_class' => \get_class($this->resource),
                    'method' => $method,
                ]);

                return;
            } catch (\Throwable $e) {
                $errors[] = sprintf('%s(): %s', $method, $e->getMessage());

                $this->logger?->warning('Failed to close connection using method', [
                    'connection_id' => $this->id,
                    'resource_class' => \get_class($this->resource),
                    'method' => $method,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        // 所有可用方法都失败时抛出聚合全部错误的异常
        // （原先只取第一条消息，其余失败原因被丢弃）
        if (!empty($errors)) {
            throw ConnectionException::closeFailed($this->resource, implode(', ', $attemptedMethods), new \Exception(implode('; ', $errors)));
        }
    }
}
