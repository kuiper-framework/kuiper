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

namespace kuiper\db\sharding;

use Aura\SqlQuery\QueryInterface;
use kuiper\db\constants\SqlState;
use kuiper\db\event\ShardTableNotExistEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

class Statement extends \kuiper\db\Statement implements StatementInterface
{
    /**
     * @var array<mixed>
     */
    private array $shardBy = [];

    /**
     * @var ClusterConnectionPool
     */
    private ClusterConnectionPool $cluster;

    public function __construct(
        ClusterConnectionPool $cluster,
        QueryInterface $query,
        private readonly string $baseTable,
        private readonly StrategyInterface $strategy,
        EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct($cluster, $query, $eventDispatcher);
        $this->cluster = $cluster;
    }

    public function getBaseTable(): string
    {
        return $this->baseTable;
    }

    public function getTableStrategy(): StrategyInterface
    {
        return $this->strategy;
    }

    /**
     * {@inheritdoc}
     */
    public function shardBy(array $fields): void
    {
        $this->shardBy = $fields;
        $this->setTable();
    }

    protected function setTable(): void
    {
        if (empty($this->shardBy)) {
            throw new \InvalidArgumentException('Sharding fields are empty');
        }
        $connectionId = $this->strategy->getDb($this->shardBy);
        if ($this->cluster->hasConnection() && $connectionId !== $this->cluster->getConnectionId()) {
            throw new \InvalidArgumentException(sprintf('Connection id %d is not consistent with the previous shardBy() call', $connectionId));
        }
        $this->cluster->setConnectionId($connectionId);
        if (method_exists($this->getQuery(), 'resetTables')) {
            $this->getQuery()->resetTables();
        }
        $this->table($this->getTableName());
    }

    public function tableAlias(string $alias): static
    {
        if ($this->cluster->hasConnection()) {
            throw new \InvalidArgumentException('table alias must be set before shardBy');
        }
        $this->setTableAlias($alias);

        return $this;
    }

    public function getShardBy(): array
    {
        return $this->shardBy;
    }

    /**
     * {@inheritDoc}
     *
     * @param array<mixed> $values
     */
    public function cols(array $values): static
    {
        $this->mergeShardValues($values);

        return parent::cols($values);
    }

    /**
     * {@inheritDoc}
     *
     * @param array<mixed> $values
     */
    public function addRow(array $values = []): static
    {
        if (!empty($values)) {
            $this->mergeShardValues($values);
        }

        return parent::addRow($values);
    }

    /**
     * {@inheritdoc}
     *
     * @param mixed $condition
     * @param mixed ...$args
     */
    public function where($condition, ...$args): static
    {
        if (is_array($condition)) {
            $this->mergeShardValues($condition);
        }

        return parent::where($condition, ...$args);
    }

    /**
     * 把列值或查询条件并入分片路由字段.
     *
     * 分片键的值必须是标量：数组值（如 user_id IN (1, 2)）需要跨分片
     * fan-out，单分区路由无法表达，静默取首元素会让其它分片的行被漏查。
     * 非分片键的数组条件不参与路由。
     *
     * @param array<mixed> $values
     */
    private function mergeShardValues(array $values): void
    {
        $shardFields = $this->strategy->getFields();
        $cols = [];
        foreach ($values as $key => $val) {
            if (is_array($val)) {
                if (in_array($key, $shardFields, true)) {
                    throw new \InvalidArgumentException(sprintf('Sharding field "%s" has multiple values, query must be fanned out per partition', $key));
                }
                continue;
            }
            $cols[$key] = $val;
        }
        $this->shardBy = array_merge($this->shardBy, $cols);
    }

    protected function getTableName(): string
    {
        if (empty($this->shardBy)) {
            throw new \InvalidArgumentException('Sharding fields are empty');
        }

        return $this->strategy->getTable($this->shardBy, $this->baseTable);
    }

    protected function doQuery(): bool
    {
        if (!$this->cluster->hasConnection()) {
            $this->setTable();
        }
        try {
            return parent::doQuery();
        } catch (\PDOException $e) {
            if (SqlState::BAD_TABLE === $e->getCode()) {
                /** @var ShardTableNotExistEvent $event */
                $event = $this->getEventDispatcher()->dispatch(new ShardTableNotExistEvent($this, $this->getTableName()));
                if ($event->isTableCreated()) {
                    return parent::doQuery();
                }
            }
            throw $e;
        }
    }
}
