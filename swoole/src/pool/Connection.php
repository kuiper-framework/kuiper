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

        $closed = false;
        $errors = [];

        // Check for callable properties (e.g., closures stored as properties)
        if (property_exists($this->resource, 'close') && is_callable($this->resource->close)) {
            try {
                ($this->resource->close)();
                $closed = true;

                $this->logger?->debug('Connection closed successfully via callable property', [
                    'connection_id' => $this->id,
                    'resource_class' => \get_class($this->resource),
                ]);

                return;
            } catch (\Exception $e) {
                $errors[] = [
                    'method' => 'close (property)',
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ];

                $this->logger?->warning('Failed to close connection using callable property', [
                    'connection_id' => $this->id,
                    'resource_class' => \get_class($this->resource),
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        // Check for methods
        foreach (['close', 'disconnect'] as $method) {
            if (method_exists($this->resource, $method)) {
                try {
                    $this->resource->$method();
                    $closed = true;

                    // 记录成功关闭
                    $this->logger?->debug('Connection closed successfully', [
                        'connection_id' => $this->id,
                        'resource_class' => \get_class($this->resource),
                        'method' => $method,
                    ]);

                    break;
                } catch (\Exception $e) {
                    $errors[] = [
                        'method' => $method,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ];

                    // 记录失败
                    $this->logger?->warning('Failed to close connection using method', [
                        'connection_id' => $this->id,
                        'resource_class' => \get_class($this->resource),
                        'method' => $method,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                }
            }
        }

        // 如果所有方法都失败,抛出包含详细信息的异常
        if (!$closed && !empty($errors)) {
            throw ConnectionException::closeFailed($this->resource, $errors[0]['method'], new \Exception(implode('; ', \array_column($errors, 'error'))));
        }
    }
}
