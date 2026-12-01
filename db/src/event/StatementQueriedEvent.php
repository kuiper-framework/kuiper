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

use kuiper\db\StatementInterface;
use kuiper\event\StoppableEventTrait;
use Psr\EventDispatcher\StoppableEventInterface;

class StatementQueriedEvent implements StoppableEventInterface
{
    use StoppableEventTrait;

    public function __construct(
        private readonly StatementInterface $statement,
        private readonly ?\PDOException $exception = null,
    ) {
    }

    public function getStatement(): StatementInterface
    {
        return $this->statement;
    }

    public function getException(): ?\PDOException
    {
        return $this->exception;
    }
}
