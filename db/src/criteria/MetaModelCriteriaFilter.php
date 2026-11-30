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
use kuiper\db\metadata\Column;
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
            return $this->filterExpressClause($clause);
        }

        return $clause;
    }

    private function filterExpressClause(ExpressionClause $clause): CriteriaClauseInterface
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
                $fields = array_map(static function (Column $column): string {
                    return $column->getName();
                }, $columns);
                $rawValues = $clause->getValue();
                $values = is_array($rawValues)
                    ? array_map(static function (mixed $item) use ($property): array {
                        return $property->getColumnValues($item);
                    }, $rawValues)
                    : [];

                $inClause = Criteria::create()
                    ->matches($values, $fields)
                    ->getClause();

                return $inClause ?? $clause;
            }
            throw new \InvalidArgumentException('only = or in can apply to '.$property->getEntityClass()->getName().'.'.$property->getPath());
        }

        $column = current($columns);
        if (false === $column) {
            throw new \InvalidArgumentException('Column not found');
        }

        $value = $clause->getValue();
        if ($clause->isInClause()) {
            $value = is_array($value)
                ? array_map(static function (mixed $item) use ($property): mixed {
                    $columnValues = $property->getColumnValues($item);

                    return current($columnValues);
                }, $value)
                : [];
        } elseif (!$clause->isLikeClause()) {
            $columnValues = $property->getColumnValues($value);
            $value = current($columnValues);
        }

        return new ExpressionClause($column->getName(), $clause->getOperator(), $value);
    }
}
