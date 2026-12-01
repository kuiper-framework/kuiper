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

use kuiper\helper\Text;

class PoolConfig
{
    /**
     * Min connections of pool.
     * This means the pool will create $minConnections connections when
     * pool initialization.
     *
     * @var int
     */
    private int $minConnections = 1;

    /**
     * Max connections of pool.
     *
     * @var int
     */
    private int $maxConnections = 10;

    /**
     * The timeout of connect the connection.
     * Default value is 10 seconds.
     *
     * @var float
     */
    private float $connectTimeout = 10.0;

    /**
     * The timeout of pop a connection.
     * Default value is 3 seconds.
     *
     * @var float
     */
    private float $waitTimeout = 3.0;

    /**
     * Heartbeat of connection.
     * If the value is 10, then means 10 seconds.
     * If the value is -1, then means does not need the heartbeat.
     * Default value is -1.
     *
     * @var float
     */
    private float $heartbeat = -1;

    /**
     * The max idle time for connection.
     *
     * @var float
     */
    private float $maxIdleTime = -1;

    /**
     * Specifies the interval in seconds before a physical connection is discarded.
     *
     * 默认 300s：长驻 worker 下避免复用被数据库/网关断开的连接
     * （-1 表示永不过期）。
     *
     * @var float
     */
    private float $agedTimeout = 300;

    /**
     * Health check callback for connections.
     *
     * @var ConnectionHealthCheckInterface|null
     */
    private ?ConnectionHealthCheckInterface $healthCheck = null;

    /**
     * Connection warmup handler.
     *
     * @var ConnectionWarmupInterface|null
     */
    private ?ConnectionWarmupInterface $warmup = null;

    /**
     * PoolConfig constructor.
     * options:
     *  - min_connections: int (default: 1)
     *  - max_connections: int (default: 10)
     *  - connect_timeout: float (default: 10.0)
     *  - wait_timeout: float (default: 3.0)
     *  - heartbeat: float (default: -1)
     *  - max_idle_time: float (default: -1)
     *  - aged_timeout: float (default: -1).
     *
     * @param array<mixed> $options
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(array $options = [])
    {
        foreach ($options as $key => $value) {
            $key = lcfirst(Text::camelCase($key, '_-'));
            if ('maxConnections' === $key) {
                $this->maxConnections = self::toInt($value, $this->maxConnections);
            } elseif ('waitTimeout' === $key) {
                $this->waitTimeout = self::toFloat($value, $this->waitTimeout);
            } elseif ('agedTimeout' === $key) {
                $this->agedTimeout = self::toFloat($value, $this->agedTimeout);
            } elseif ('minConnections' === $key) {
                $this->minConnections = self::toInt($value, $this->minConnections);
            } elseif ('connectTimeout' === $key) {
                $this->connectTimeout = self::toFloat($value, $this->connectTimeout);
            } elseif ('heartbeat' === $key) {
                $this->heartbeat = self::toFloat($value, $this->heartbeat);
            } elseif ('maxIdleTime' === $key) {
                $this->maxIdleTime = self::toFloat($value, $this->maxIdleTime);
            } elseif ('healthCheck' === $key) {
                if (!$value instanceof ConnectionHealthCheckInterface) {
                    throw new \InvalidArgumentException(sprintf('healthCheck must implement %s, got %s', ConnectionHealthCheckInterface::class, get_debug_type($value)));
                }
                $this->healthCheck = $value;
            } elseif ('warmup' === $key) {
                if (!$value instanceof ConnectionWarmupInterface) {
                    throw new \InvalidArgumentException(sprintf('warmup must implement %s, got %s', ConnectionWarmupInterface::class, get_debug_type($value)));
                }
                $this->warmup = $value;
            } else {
                // 配置错误必须显式暴露，静默忽略会让用户误以为配置已生效
                throw new \InvalidArgumentException(sprintf('Unknown pool option: "%s"', $key));
            }
        }

        $this->validate();
    }

    private function validate(): void
    {
        $validators = [
            'minConnections' => [
                'value' => $this->minConnections,
                'validator' => fn ($v) => $v >= 0 && $v <= 1000,
                'message' => 'minConnections must be between 0 and 1000',
            ],
            'maxConnections' => [
                'value' => $this->maxConnections,
                'validator' => fn ($v) => $v > 0 && $v <= 10000,
                'message' => 'maxConnections must be between 1 and 10000',
            ],
            'connectTimeout' => [
                'value' => $this->connectTimeout,
                'validator' => fn ($v) => $v > 0.0 && $v <= 300.0,
                'message' => 'connectTimeout must be between 0 and 300 seconds',
            ],
            'waitTimeout' => [
                'value' => $this->waitTimeout,
                'validator' => fn ($v) => $v > 0.0 && $v <= 300.0,
                'message' => 'waitTimeout must be between 0 and 300 seconds',
            ],
            'heartbeat' => [
                'value' => $this->heartbeat,
                'validator' => fn ($v) => -1 == $v || ($v > 0 && $v <= 86400),
                'message' => 'heartbeat must be -1 or between 0 and 86400 seconds',
            ],
            'maxIdleTime' => [
                'value' => $this->maxIdleTime,
                'validator' => fn ($v) => -1 == $v || ($v > 0 && $v <= 86400),
                'message' => 'maxIdleTime must be -1 or between 0 and 86400 seconds',
            ],
            'agedTimeout' => [
                'value' => $this->agedTimeout,
                'validator' => fn ($v) => -1 == $v || ($v > 0 && $v <= 86400),
                'message' => 'agedTimeout must be -1 or between 0 and 86400 seconds',
            ],
        ];

        foreach ($validators as $key => $config) {
            if (!($config['validator'])($config['value'])) {
                throw new \InvalidArgumentException(sprintf('Invalid value for %s: %s. %s', $key, $config['value'], $config['message']));
            }
        }

        // 验证逻辑关系
        if ($this->minConnections > $this->maxConnections) {
            throw new \InvalidArgumentException(sprintf('minConnections (%d) cannot be greater than maxConnections (%d)', $this->minConnections, $this->maxConnections));
        }
    }

    public function getMaxConnections(): int
    {
        return $this->maxConnections;
    }

    public function getMinConnections(): int
    {
        return $this->minConnections;
    }

    public function getConnectTimeout(): float
    {
        return $this->connectTimeout;
    }

    public function getWaitTimeout(): float
    {
        return $this->waitTimeout;
    }

    public function getHeartbeat(): float
    {
        return $this->heartbeat;
    }

    public function getMaxIdleTime(): float
    {
        return $this->maxIdleTime;
    }

    /**
     * @return float
     */
    public function getAgedTimeout(): float
    {
        return $this->agedTimeout;
    }

    public function getHealthCheck(): ?ConnectionHealthCheckInterface
    {
        return $this->healthCheck;
    }

    public function setHealthCheck(?ConnectionHealthCheckInterface $healthCheck): void
    {
        $this->healthCheck = $healthCheck;
    }

    public function getWarmup(): ?ConnectionWarmupInterface
    {
        return $this->warmup;
    }

    public function setWarmup(?ConnectionWarmupInterface $warmup): void
    {
        $this->warmup = $warmup;
    }

    private static function toInt(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    private static function toFloat(mixed $value, float $default): float
    {
        return is_numeric($value) ? (float) $value : $default;
    }
}
