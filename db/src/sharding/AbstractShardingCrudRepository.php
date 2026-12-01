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

use kuiper\db\AbstractCrudRepository;
use kuiper\db\attribute\ShardKey;
use kuiper\db\Criteria;
use kuiper\db\DateTimeFactoryInterface;
use kuiper\db\exception\MetaModelException;
use kuiper\db\metadata\MetaModelFactoryInterface;
use kuiper\helper\Arrays;
use Webmozart\Assert\Assert;

/**
 * 分片仓储基类.
 *
 * API 语义（重要）：
 * - 跨分片（按分片键分组 fan-out 后聚合）：batchInsert()、batchUpdate()、
 *   findByNaturalId()、findAllByNaturalId()、saveAll()
 * - 仅作用单分区（沿用父类实现，只路由到当前连接/分区，不跨分片）：
 *   findAllBy()、findFirstBy()、count()、query()、deleteAllBy()、updateBy() 等
 *   ——例如 count() 返回的是被路由分区的行数，不是全表行数
 *
 * 未含全部分片键的条件查询无法安全 fan-out，需要按分区逐个查询的调用方
 * 请自行 fan-out 或改用 Cluster::from() 明确指定分片字段。
 */
abstract class AbstractShardingCrudRepository extends AbstractCrudRepository
{
    protected ClusterInterface $cluster;

    /**
     * @var array<int, string>
     */
    protected array $shardKeys;

    public function __construct(
        ClusterInterface $cluster,
        MetaModelFactoryInterface $metaModelFactory,
        DateTimeFactoryInterface $dateTimeFactory,
    ) {
        $this->cluster = $cluster;
        parent::__construct($cluster, $metaModelFactory, $dateTimeFactory);
        foreach ($this->metaModel->getColumns() as $column) {
            if ($column->getProperty()->hasAttribute(ShardKey::class)) {
                $this->shardKeys[] = $column->getName();
            }
        }
        if (empty($this->shardKeys)) {
            throw new MetaModelException($this->metaModel->getEntityClass()->getName().' does not contain any sharding columns, please annotate property with @'.ShardKey::class);
        }
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, object> $entities
     *
     * @return array<mixed>
     */
    public function batchInsert(array $entities): array
    {
        if (empty($entities)) {
            return [];
        }
        $result = [];
        foreach (Arrays::groupBy($entities, function (object $entity): string {
            return $this->getShardingId($entity);
        }) as $partEntities) {
            $result[] = parent::batchInsert($partEntities);
        }

        return $this->flattenGroups($result);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchUpdate(array $entities): array
    {
        if (empty($entities)) {
            return [];
        }
        $result = [];
        foreach (Arrays::groupBy($entities, function (object $entity): string {
            return $this->getShardingId($entity);
        }) as $partEntities) {
            if (1 === count($partEntities)) {
                $this->update($partEntities[0]);
            } else {
                $stmt = $this->buildBatchUpdateStatement($partEntities);
                /** @var StatementInterface $stmt */
                $stmt->shardBy($this->getShardFields($partEntities[0]));
                $this->doExecute($stmt);
            }
            $result[] = $partEntities;
        }

        return $this->flattenGroups($result);
    }

    /**
     * {@inheritDoc}
     */
    public function findByNaturalId(object $example): ?object
    {
        $this->checkEntityClassMatch($example);

        $criteria = $this->metaModel->getNaturalIdValues($example);
        if (!isset($criteria)) {
            throw new \InvalidArgumentException('Cannot extract unique constraint from input');
        }
        /** @var StatementInterface $stmt */
        $stmt = $this->buildQueryStatement($criteria)->limit(1)
            ->offset(0);
        $stmt->shardBy($this->getShardFields($example));
        $row = $this->doQuery($stmt)->fetch(\PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $this->metaModel->thaw($row);
        }

        return null;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, object> $examples
     *
     * @return array<object>
     */
    public function findAllByNaturalId(array $examples): array
    {
        if (empty($examples)) {
            return [];
        }
        $result = [];
        foreach (Arrays::groupBy($examples, function (object $entity): string {
            return $this->getShardingId($entity);
        }) as $partEntities) {
            if (1 === count($partEntities)) {
                $exist = $this->findByNaturalId($partEntities[0]);
                if ($exist) {
                    $result[] = [$exist];
                }
            } else {
                $values = [];
                foreach ($partEntities as $example) {
                    $naturalIdValues = $this->metaModel->getNaturalIdValues($example);
                    if (null === $naturalIdValues) {
                        throw new \InvalidArgumentException('Cannot extract unique constraint from input');
                    }
                    $values[] = $naturalIdValues;
                }
                $shardFields = $this->getShardFields($partEntities[0]);
                // 不能直接使用 Criteria 对象，因为  criteria 对象会被 filterCriteria 进行值转换
                $result[] = $this->findAllBy(function ($stmt) use ($values, $shardFields): \kuiper\db\StatementInterface {
                    $stmt->shardBy($shardFields);
                    $naturalIdIndex = $this->metaModel->getNaturalIdIndex();
                    if (null !== $naturalIdIndex) {
                        $stmt->useIndex($naturalIdIndex);
                    }

                    return Criteria::create()
                        ->matches($values, array_keys($values[0]))
                        ->buildStatement($stmt);
                });
            }
        }

        return $this->flattenGroups($result);
    }

    public function getShardingId(object $entity): string
    {
        $strategy = $this->cluster->getTableStrategy($this->getTableName());
        $shard = $this->getShardFields($entity);

        return $strategy->getDb($shard).':'.$strategy->getTable($shard, $this->getTableName());
    }

    protected function doExecute(\kuiper\db\StatementInterface $stmt): void
    {
        Assert::isInstanceOf($stmt, StatementInterface::class);
        /** @var StatementInterface $stmt */
        $this->checkShardFields($stmt);

        parent::doExecute($stmt);
    }

    protected function doQuery(\kuiper\db\StatementInterface $stmt): \kuiper\db\StatementInterface
    {
        Assert::isInstanceOf($stmt, StatementInterface::class);
        /** @var StatementInterface $stmt */
        $this->checkShardFields($stmt);

        return parent::doQuery($stmt);
    }

    protected function buildStatementByCriteria(\kuiper\db\StatementInterface $stmt, Criteria $criteria): \kuiper\db\StatementInterface
    {
        Assert::isInstanceOf($stmt, StatementInterface::class);
        /** @var StatementInterface $stmt */
        $stmt->shardBy($criteria->getBindValues());

        return parent::buildStatementByCriteria($stmt, $criteria);
    }

    protected function checkShardFields(StatementInterface $stmt): void
    {
        $fields = $stmt->getShardBy();

        $missing = array_diff($this->shardKeys, array_keys($fields));
        if (!empty($missing)) {
            throw new \InvalidArgumentException(sprintf('Shard fields %s are required for table %s', json_encode($missing), $this->getTableName()));
        }
    }

    /**
     * @return array<mixed>
     */
    protected function getShardFields(object $entity): array
    {
        $this->checkEntityClassMatch($entity);
        $shard = [];
        foreach ($this->shardKeys as $field) {
            $value = $this->metaModel->getValue($entity, $field);
            if (!isset($value)) {
                throw new \InvalidArgumentException("sharding column $field cannot be null");
            }
            $shard[$field] = $value;
        }

        return $shard;
    }

    /**
     * 将按分片分组后的实体展开为一维数组.
     *
     * @param array<int, array<int, mixed>> $groups
     *
     * @return array<int, object>
     */
    private function flattenGroups(array $groups): array
    {
        $entities = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group as $entity) {
                if (is_object($entity)) {
                    $entities[] = $entity;
                }
            }
        }

        return $entities;
    }
}
