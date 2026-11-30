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

namespace kuiper\db\tests\metadata;

use kuiper\db\metadata\NullValue;
use PHPUnit\Framework\TestCase;

/**
 * NullValue 是单例哨兵值，用来区分"显式置空"和"未赋值".
 */
class NullValueTest extends TestCase
{
    public function testInstanceIsAlwaysTheSameObject(): void
    {
        $this->assertSame(NullValue::instance(), NullValue::instance());
    }

    public function testInstanceIsOfNullValueType(): void
    {
        $this->assertInstanceOf(NullValue::class, NullValue::instance());
    }
}
