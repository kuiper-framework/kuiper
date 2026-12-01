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

/**
 * 携带 SQL 文本的连接事件基类.
 */
abstract class AbstractSqlEvent extends AbstractEvent
{
    public function __construct(ConnectionInterface $connection, private readonly string $sql)
    {
        parent::__construct($connection);
    }

    public function getSql(): string
    {
        return $this->sql;
    }
}
