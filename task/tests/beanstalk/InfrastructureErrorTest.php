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

namespace kuiper\task\beanstalk;

use Pheanstalk\Exception\ServerException;
use PHPUnit\Framework\TestCase;

class InfrastructureErrorTest extends TestCase
{
    public function testRecognizesIoErrorAsInfrastructure(): void
    {
        self::assertTrue(InfrastructureError::isInfrastructure(new ServerException('ioerror: binlog write failed')));
    }

    public function testRecognizesOutOfMemoryAsInfrastructure(): void
    {
        self::assertTrue(InfrastructureError::isInfrastructure(new ServerException('Server cannot allocate memory: out_of_memory')));
    }

    public function testMatchingIsCaseInsensitive(): void
    {
        self::assertTrue(InfrastructureError::isInfrastructure(new ServerException('IOERROR on wal write')));
    }

    public function testDeterministicErrorsAreNotInfrastructure(): void
    {
        // JOB_TOO_BIG / FORMATTING 等确定性错误与实例健康无关
        self::assertFalse(InfrastructureError::isInfrastructure(new ServerException('JOB_TOO_BIG')));
        self::assertFalse(InfrastructureError::isInfrastructure(new ServerException('FORMATTING_ERROR')));
        self::assertFalse(InfrastructureError::isInfrastructure(new ServerException('NOT_FOUND')));
    }
}
