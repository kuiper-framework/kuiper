<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\message;

use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

class ServiceLocatorTest extends TestCase
{
    public function testEqualsReturnsTrueForSameValues(): void
    {
        $locator1 = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $locator2 = new ServiceLocatorImpl('UserService', 'App', '1.0');

        $this->assertTrue($locator1->equals($locator2));
    }

    public function testEqualsReturnsFalseForDifferentValues(): void
    {
        $locator1 = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $locator2 = new ServiceLocatorImpl('UserService', 'App', '2.0');

        $this->assertFalse($locator1->equals($locator2));
    }

    public function testEqualsReturnsFalseForDifferentName(): void
    {
        $locator1 = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $locator2 = new ServiceLocatorImpl('OrderService', 'App', '1.0');

        $this->assertFalse($locator1->equals($locator2));
    }

    public function testToString(): void
    {
        $locator = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $this->assertEquals('App:UserService:1.0', (string) $locator);
    }
}
