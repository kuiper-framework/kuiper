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

use kuiper\db\sharding\rule\FieldAwareRuleInterface;
use kuiper\db\sharding\rule\RuleInterface;

class Strategy implements StrategyInterface
{
    private string $tableFormat;

    private ?RuleInterface $dbRule = null;

    private ?RuleInterface $tableRule = null;

    public function __construct(string $tableFormat = '%s_%02d')
    {
        $this->tableFormat = $tableFormat;
    }

    public function setDbRule(RuleInterface $rule): void
    {
        $this->dbRule = $rule;
    }

    public function setTableRule(RuleInterface $rule): void
    {
        $this->tableRule = $rule;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $fields
     */
    public function getTable(array $fields, string $table): string
    {
        return sprintf($this->tableFormat, $table, $this->getTableRule()->getPartition($fields));
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $fields
     */
    public function getDb(array $fields): int
    {
        $partition = $this->getDbRule()->getPartition($fields);
        // 非数字字符串被 (int) 静默归零会误路由到 0 号库
        if (!is_int($partition) && !ctype_digit($partition)) {
            throw new \InvalidArgumentException(sprintf('Database partition must be an integer, got %s', get_debug_type($partition)));
        }

        return (int) $partition;
    }

    /**
     * {@inheritdoc}
     */
    public function getFields(): array
    {
        $fields = [];
        foreach ([$this->dbRule, $this->tableRule] as $rule) {
            if ($rule instanceof FieldAwareRuleInterface) {
                $fields[] = $rule->getField();
            }
        }

        return array_values(array_unique($fields));
    }

    private function getDbRule(): RuleInterface
    {
        if (null === $this->dbRule) {
            throw new \LogicException('Sharding db rule is not configured, call setDbRule() first');
        }

        return $this->dbRule;
    }

    private function getTableRule(): RuleInterface
    {
        if (null === $this->tableRule) {
            throw new \LogicException('Sharding table rule is not configured, call setTableRule() first');
        }

        return $this->tableRule;
    }
}
