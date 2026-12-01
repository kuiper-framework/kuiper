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

namespace kuiper\reflection\resolution;

use PhpParser\Node\UseItem;

/**
 * 把 use/group use 语句展开为 alias => 全限定名映射.
 *
 * ClassNodeVisitor（analysis）与 UseStatementVisitor（resolution）此前
 * 各自实现同一套 alias/前缀拼接规则，改一处另一处不同步。统一到本类。
 *
 * @internal
 */
final class UseStatementCollector
{
    /**
     * @param array<UseItem> $uses
     * @param string|null    $prefix group use 的公共前缀，普通 use 传 null
     *
     * @return array<string, string> alias => 全限定名
     */
    public static function collect(array $uses, ?string $prefix = null): array
    {
        $map = [];
        foreach ($uses as $use) {
            $name = $use->name->toString();
            if (null !== $prefix) {
                $name = $prefix.'\\'.$name;
            }
            // 组内子命名空间导入（use Foo\{Bar\Baz}）的别名是最后一节
            $alias = $use->alias ? $use->alias->toString() : $use->name->getLast();
            $map[$alias] = $name;
        }

        return $map;
    }
}
