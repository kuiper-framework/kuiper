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

namespace kuiper\db\tests\exception;

use kuiper\db\exception\ConfigurationException;
use kuiper\db\exception\DataAccessException;
use kuiper\db\exception\DataIntegrityViolationException;
use kuiper\db\exception\Exception;
use kuiper\db\exception\ExecutionFailException;
use kuiper\db\exception\MetaModelException;
use kuiper\db\exception\NonTransientDataAccessException;
use kuiper\db\exception\TransientDataAccessException;
use PHPUnit\Framework\TestCase;

/**
 * 异常体系：数据访问异常按"瞬时/非瞬时"分层，配置与元模型异常单独标记.
 */
class DbExceptionTest extends TestCase
{
    public function testConfigurationExceptionIsRuntimeExceptionAndDbException(): void
    {
        $exception = new ConfigurationException('bad config');

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertInstanceOf(Exception::class, $exception);
        $this->assertSame('bad config', $exception->getMessage());
    }

    public function testMetaModelExceptionIsExceptionAndDbException(): void
    {
        $exception = new MetaModelException('bad model');

        // 原实现直接 extends \Exception，catch (\RuntimeException) 捕不到元模型错误
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertInstanceOf(Exception::class, $exception);
        $this->assertSame('bad model', $exception->getMessage());
    }

    public function testDataIntegrityViolationIsNonTransientDataAccessException(): void
    {
        $exception = new DataIntegrityViolationException('dup key');

        $this->assertInstanceOf(NonTransientDataAccessException::class, $exception);
        $this->assertInstanceOf(DataAccessException::class, $exception);
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame('dup key', $exception->getMessage());
    }

    public function testExecutionFailIsNonTransientDataAccessException(): void
    {
        $exception = new ExecutionFailException('syntax error');

        $this->assertInstanceOf(NonTransientDataAccessException::class, $exception);
        $this->assertInstanceOf(DataAccessException::class, $exception);
    }

    public function testTransientAndNonTransientBranchesAreDistinct(): void
    {
        $this->assertNotInstanceOf(
            NonTransientDataAccessException::class,
            $this->createMock(TransientDataAccessException::class)
        );
        $this->assertNotInstanceOf(
            TransientDataAccessException::class,
            new DataIntegrityViolationException('x')
        );
    }

    public function testDataAccessExceptionIsAbstract(): void
    {
        $this->assertTrue((new \ReflectionClass(DataAccessException::class))->isAbstract());
        $this->assertTrue((new \ReflectionClass(TransientDataAccessException::class))->isAbstract());
        $this->assertTrue((new \ReflectionClass(NonTransientDataAccessException::class))->isAbstract());
    }
}
