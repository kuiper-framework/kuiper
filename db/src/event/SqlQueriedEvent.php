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

namespace kuiper\db\event;

use kuiper\db\ConnectionInterface;

class SqlQueriedEvent extends AbstractEvent
{
    /**
     * @param array<mixed> $args query() 的实参列表：[string $sql, int|string $fetchMode, mixed ...$fetchArgs]，
     *                           PDO::query 不做参数绑定，列表中没有绑定参数
     */
    public function __construct(
        ConnectionInterface $connection,
        private readonly string $sql,
        private readonly array $args,
    ) {
        parent::__construct($connection);
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * 获取 query() 的实参列表（首个元素是 SQL 本身，其余是 fetch mode 等参数）.
     *
     * @return array<mixed>
     */
    public function getArgs(): array
    {
        return $this->args;
    }

    /**
     * @return array<mixed>
     *
     * @deprecated 该方法名为 params 但实际是 query() 的实参（首元素是 SQL），
     *             监听方按「绑定参数」解读会拿到错数据，请改用 {@see getArgs()}
     */
    public function getParams(): array
    {
        return $this->args;
    }
}
