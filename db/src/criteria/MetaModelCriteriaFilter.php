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

namespace kuiper\db\criteria;

use kuiper\db\Criteria;
use kuiper\db\metadata\ColumnInterface;
use kuiper\db\metadata\MetaModelInterface;
use kuiper\db\metadata\MetaModelProperty;

class MetaModelCriteriaFilter implements CriteriaFilterInterface
{
    public function __construct(private readonly MetaModelInterface $metaModel)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function filter(CriteriaClauseInterface $clause): CriteriaClauseInterface
    {
        if ($clause instanceof ExpressionClause) {
            return $this->filterExpressionClause($clause);
        }

        return $clause;
    }

    private function filterExpressionClause(ExpressionClause $clause): CriteriaClauseInterface
    {
        $property = $this->metaModel->getProperty($clause->getColumn());
        if (!isset($property)) {
            return $clause;
        }

        /** @var MetaModelProperty $property */
        $columns = $property->getColumns();
        if (count($columns) > 1) {
            if ($clause->isEqualClause()) {
                $equalClause = Criteria::create($property->getColumnValues($clause->getValue()))->getClause();

                return $equalClause ?? $clause;
            }
            if ($clause->isInClause()) {
                // 非数组或空数组会生成引用不存在列的原始子句或 `IN ()` 非法 SQL，
                // 都要到数据库执行期才报错，必须入口显式拒绝
                if (!is_array($clause->getValue()) || [] === $clause->getValue()) {
                    throw new \InvalidArgumentException('IN clause expects a non-empty array value for '.$property->getEntityClass()->getName().'.'.$property->getPath());
                }
                $fields = array_map(static function (ColumnInterface $column): string {
                    return $column->getName();
                }, $columns);
                $values = array_map(static function (mixed $item) use ($property): array {
                    return $property->getColumnValues($item);
                }, $clause->getValue());

                return Criteria::create()
                    ->matches($values, $fields)
                    ->getClause() ?? $clause;
            }
            throw new \InvalidArgumentException('only = or in can apply to '.$property->getEntityClass()->getName().'.'.$property->getPath());
        }

        $column = current($columns);
        if (false === $column) {
            throw new \InvalidArgumentException('Column not found');
        }

        $value = $clause->getValue();
        if ($clause->isInClause()) {
            // 非数组或空数组会生成 `column IN ()` 非法 SQL，必须入口显式拒绝
            if (!is_array($value) || [] === $value) {
                throw new \InvalidArgumentException('IN clause expects a non-empty array value for '.$property->getEntityClass()->getName().'.'.$property->getPath());
            }
            $value = array_map(static function (mixed $item) use ($property): mixed {
                $columnValues = $property->getColumnValues($item);

                return current($columnValues);
            }, $value);
        } elseif (!$clause->isLikeClause()) {
            $columnValues = $property->getColumnValues($value);
            $value = current($columnValues);
        }

        return new ExpressionClause($column->getName(), $clause->getOperator(), $value);
    }
}
