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

use kuiper\db\sharding\StatementInterface;
use kuiper\event\StoppableEventTrait;
use Psr\EventDispatcher\StoppableEventInterface;

class ShardTableNotExistEvent implements StoppableEventInterface
{
    use StoppableEventTrait;

    private bool $tableCreated = false;

    public function __construct(
        private readonly StatementInterface $statement,
        private readonly string $table,
    ) {
    }

    public function getStatement(): StatementInterface
    {
        return $this->statement;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function isTableCreated(): bool
    {
        return $this->tableCreated;
    }

    /**
     * 标记分片表已创建（握手协议：只能置 true）.
     */
    public function markTableCreated(): void
    {
        $this->tableCreated = true;
    }

    /**
     * @deprecated 请改用 {@see markTableCreated()}；允许置回 false 会破坏
     *             自动建表重试的握手协议，下个大版本移除
     */
    public function setTableCreated(bool $tableCreated): void
    {
        $this->tableCreated = $tableCreated;
    }
}
