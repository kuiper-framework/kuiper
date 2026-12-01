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
        $placeholderCount = self::countPlaceholders($expression);
        // 占位符数量与绑定值不一致会在 PDO 执行期才暴露（错位绑定）
        if ($placeholderCount !== count($bindValues)) {
            throw new \InvalidArgumentException(sprintf('RawClause expects %d bind values for expression "%s", %d given', $placeholderCount, $expression, count($bindValues)));
        }
    }

    /**
     * 统计 SQL 表达式中的占位符数量.
     *
     * 单引号 / 双引号字符串字面量里的 ?（如 LIKE 模式 '%?%'）不是占位符，
     * 直接 substr_count 会误判为绑定数不匹配，合法表达式在构造期即抛。
     * 引号内支持反斜杠与双写引号（''、""）转义。
     */
    private static function countPlaceholders(string $expression): int
    {
        $count = 0;
        $length = \strlen($expression);
        $quote = null;
        for ($i = 0; $i < $length; ++$i) {
            $char = $expression[$i];
            if (null !== $quote) {
                if ('\\' === $char) {
                    ++$i; // 跳过反斜杠转义的字符（含转义引号）
                } elseif ($quote === $char) {
                    if ($i + 1 < $length && $expression[$i + 1] === $quote) {
                        ++$i; // 双写引号转义（SQL 标准 ''）
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ('\'' === $char || '"' === $char) {
                $quote = $char;
                continue;
            }
            if ('?' === $char) {
                ++$count;
            }
        }

        return $count;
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
