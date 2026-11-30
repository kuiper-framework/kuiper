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

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class PoolFactory implements PoolFactoryInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @var PoolConfig[]
     */
    private array $poolConfigMap;

    /**
     * PoolFactory constructor.
     *
     * @param PoolConfig[] $poolConfigMap
     */
    public function __construct(
        private readonly bool $coroutineEnabled = true,
        array $poolConfigMap = [],
    ) {
        foreach ($poolConfigMap as $poolName => $config) {
            $this->setPoolConfig($poolName, $config);
        }
        $this->setLogger(new NullLogger());
    }

    /**
     * @param array<mixed> $poolConfig
     */
    public function setPoolConfig(string $poolName, array|PoolConfig $poolConfig): void
    {
        if (is_array($poolConfig)) {
            $poolConfig = new PoolConfig($poolConfig);
        }
        $this->poolConfigMap[$poolName] = $poolConfig;
    }

    public function create(string $poolName, callable $connectionFactory): PoolInterface
    {
        $poolConfig = $this->poolConfigMap[$poolName] ?? new PoolConfig();
        if ($this->coroutineEnabled) {
            $pool = new DefaultConnectionPool($poolName, $connectionFactory, $poolConfig);
        } else {
            $pool = new SingleConnectionPool($poolName, $connectionFactory, $poolConfig);
        }
        if ($this->logger instanceof LoggerInterface) {
            $pool->setLogger($this->logger);
        }

        return $pool;
    }
}
