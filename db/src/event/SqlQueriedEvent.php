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
     * @param array<mixed> $params
     */
    public function __construct(
        ConnectionInterface $connection,
        private readonly string $sql,
        private readonly array $params,
    ) {
        parent::__construct($connection);
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * @return array<mixed>
     */
    public function getParams(): array
    {
        return $this->params;
    }
}
