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

/**
 * raw SQL 逃生舱：表达式必须由调用方保证安全，不得拼接用户输入.
 */
class RawClause implements CriteriaClauseInterface
{
    /**
     * @param array<mixed> $bindValues
     */
    public function __construct(
        private readonly string $expression,
        private readonly array $bindValues,
    ) {
        // 占位符数量与绑定值不一致会在 PDO 执行期才暴露（错位绑定）
        if (substr_count($expression, '?') !== count($bindValues)) {
            throw new \InvalidArgumentException(sprintf('RawClause expects %d bind values for expression "%s", %d given', substr_count($expression, '?'), $expression, count($bindValues)));
        }
    }

    public function getExpression(): string
    {
        return $this->expression;
    }

    /**
     * @return array<mixed>
     */
    public function getBindValues(): array
    {
        return $this->bindValues;
    }
}
