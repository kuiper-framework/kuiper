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
     * 选项规格表：键名（camelCase，与属性名一致）=> [type, 校验器, 提示语] 或 [class].
     *
     * 构造函数解析与 validate() 共用同一张表，新增选项只改一处。
     * type 为 int/float 的标量选项在构造时做类型转换；
     * 带 class 的对象选项要求实现指定接口。
     *
     * @return array<string, array<string, mixed>>
     */
    private static function optionSpecs(): array
    {
        return [
            'minConnections' => [
                'type' => 'int',
                'validator' => static fn ($v) => $v >= 0 && $v <= 1000,
                'message' => 'minConnections must be between 0 and 1000',
            ],
            'maxConnections' => [
                'type' => 'int',
                'validator' => static fn ($v) => $v > 0 && $v <= 10000,
                'message' => 'maxConnections must be between 1 and 10000',
            ],
            'connectTimeout' => [
                'type' => 'float',
                'validator' => static fn ($v) => $v > 0.0 && $v <= 300.0,
                'message' => 'connectTimeout must be greater than 0 and at most 300 seconds',
            ],
            'waitTimeout' => [
                'type' => 'float',
                'validator' => static fn ($v) => $v > 0.0 && $v <= 300.0,
                'message' => 'waitTimeout must be greater than 0 and at most 300 seconds',
            ],
            'heartbeat' => [
                'type' => 'float',
                'validator' => static fn ($v) => -1 == $v || ($v > 0 && $v <= 86400),
                'message' => 'heartbeat must be -1 or between 1 and 86400 seconds',
            ],
            'maxIdleTime' => [
                'type' => 'float',
                'validator' => static fn ($v) => -1 == $v || ($v > 0 && $v <= 86400),
                'message' => 'maxIdleTime must be -1 or between 1 and 86400 seconds',
            ],
            'agedTimeout' => [
                'type' => 'float',
                'validator' => static fn ($v) => -1 == $v || ($v > 0 && $v <= 86400),
                'message' => 'agedTimeout must be -1 or between 1 and 86400 seconds',
            ],
            'healthCheck' => [
                'class' => ConnectionHealthCheckInterface::class,
            ],
            'warmup' => [
                'class' => ConnectionWarmupInterface::class,
            ],
        ];
    }

    /**
     * PoolConfig constructor.
     * options:
     *  - min_connections: int (default: 1)
     *  - max_connections: int (default: 10)
     *  - connect_timeout: float (default: 10.0，预留：当前池实现未消费)
     *  - wait_timeout: float (default: 3.0)
     *  - heartbeat: float (default: -1，预留：当前池实现未消费)
     *  - max_idle_time: float (default: -1，预留：当前池实现未消费)
     *  - aged_timeout: float (default: 300)
     *  - health_check: ConnectionHealthCheckInterface
     *  - warmup: ConnectionWarmupInterface.
     *
     * @param array<mixed> $options
     *
     * @throws \InvalidArgumentException unknown option / type mismatch / invalid value
     */
    public function __construct(array $options = [])
    {
        $specs = self::optionSpecs();
        foreach ($options as $key => $value) {
            $key = lcfirst(Text::camelCase($key, '_-'));
            if (!isset($specs[$key])) {
                // 配置错误必须显式暴露，静默忽略会让用户误以为配置已生效
                throw new \InvalidArgumentException(sprintf('Unknown pool option: "%s"', $key));
            }

            $spec = $specs[$key];
            $class = $spec['class'] ?? null;
            if (is_string($class)) {
                if (!is_object($value) || !is_a($value, $class)) {
                    throw new \InvalidArgumentException(sprintf('%s must implement %s, got %s', $key, $class, get_debug_type($value)));
                }
                $this->{$key} = $value;

                continue;
            }

            $this->{$key} = 'int' === $spec['type']
                ? self::toInt($value, $this->{$key})
                : self::toFloat($value, $this->{$key});
        }

        $this->validate();
    }

    private function validate(): void
    {
        foreach (self::optionSpecs() as $key => $spec) {
            $validator = $spec['validator'] ?? null;
            $message = $spec['message'] ?? '';
            if (!is_callable($validator) || !is_string($message)) {
                continue;
            }
            $value = $this->{$key};
            if (!$validator($value)) {
                throw new \InvalidArgumentException(sprintf('Invalid value for %s: %s. %s', $key, is_scalar($value) ? (string) $value : get_debug_type($value), $message));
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
