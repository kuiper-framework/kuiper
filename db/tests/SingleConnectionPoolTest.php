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

namespace kuiper\db;

use PHPUnit\Framework\TestCase;

class SingleConnectionPoolTest extends TestCase
{
    public function testTakeReturnsSameConnection(): void
    {
        $connection = new Connection('sqlite::memory:');
        $pool = new SingleConnectionPool($connection);

        $this->assertSame($connection, $pool->take());
        $this->assertSame($connection, $pool->take(), '单连接池始终返回同一个实例');
    }

    public function testReleaseIsNoop(): void
    {
        $connection = new Connection('sqlite::memory:');
        $pool = new SingleConnectionPool($connection);

        $pool->release($connection);

        $this->assertSame($connection, $pool->take());
    }
}
