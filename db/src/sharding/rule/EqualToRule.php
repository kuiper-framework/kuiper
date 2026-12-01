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

namespace kuiper\db\sharding\rule;

class EqualToRule extends AbstractRule
{
    /**
     * {@inheritDoc}
     *
     * @param int|string $value AbstractRule::getPartition() 已校验为 int|string
     */
    protected function getPartitionFor(mixed $value): int|string
    {
        return $value;
    }
}
