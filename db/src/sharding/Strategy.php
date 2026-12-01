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
    /**
     * @var string
     */
    private $tableFormat;

    /**
     * @var RuleInterface
     */
    private $dbRule;

    /**
     * @var RuleInterface
     */
    private $tableRule;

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
    public function getTable(array $fields, $table): string
    {
        return sprintf($this->tableFormat, $table, $this->tableRule->getPartition($fields));
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $fields
     */
    public function getDb(array $fields): int
    {
        $partition = $this->dbRule->getPartition($fields);

        return is_int($partition) ? $partition : (int) $partition;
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
}
