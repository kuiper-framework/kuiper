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

namespace kuiper\cache\tests\stash\driver {
    /**
     * 宿主形态 fixture：类名以 "WildcardNs" 字符开头，但不落在
     * WildcardNs\ 命名空间边界内（通配前缀不应误伤它）.
     */
    class WildcardNsBoundaryProbe
    {
        public string $value = 'host';
    }
}

namespace kuiper\cache\tests\stash\driver\WildcardNs {
    use kuiper\cache\stash\driver\RedisDriver;
    use kuiper\cache\support\FakeRedis;
    use kuiper\cache\support\RecordingLogger;
    use kuiper\cache\tests\stash\driver\WildcardNsBoundaryProbe;
    use PHPUnit\Framework\Attributes\RequiresPhpExtension;
    use PHPUnit\Framework\TestCase;

    class ChildFixture
    {
        public string $name = 'child';
    }

    /**
     * 通配前缀的命名空间边界（driver 端到端）："WildcardNs\*" 只放行
     * WildcardNs\ 命名空间内的类，不误伤仅共享前缀字符的类名.
     *
     * 用例经 FakeRedis（继承 \Redis）驱动，无 redis 扩展时整类 skip（TODO #59）。
     */
    #[RequiresPhpExtension('redis')]
    class WildcardNamespaceBoundaryTest extends TestCase
    {
        public function testWildcardMatchesClassesInsideTheNamespace(): void
        {
            $driver = $this->createDriver();

            $driver->storeData('child', ['c' => new ChildFixture()], time() + 60);

            $restored = $driver->getData('child')['data']['c'] ?? null;
            $this->assertInstanceOf(ChildFixture::class, $restored);
            $this->assertSame('child', $restored->name);
        }

        public function testWildcardDoesNotMatchClassesSharingOnlyThePrefixCharacters(): void
        {
            $logger = new RecordingLogger();
            $driver = $this->createDriver();
            $driver->setLogger($logger);

            // WildcardNsBoundaryProbe 以 "WildcardNs" 开头，但不带 "\" 边界：
            // 不能被 "WildcardNs\*" 放行，按 miss + warning 兜底
            $driver->storeData('probe', ['p' => new WildcardNsBoundaryProbe()], time() + 60);

            $this->assertSame([], $driver->getData('probe'));
            $this->assertTrue($logger->hasRecord('warning', '__PHP_Incomplete_Class'));
        }

        private function createDriver(): RedisDriver
        {
            return new RedisDriver([
                'redis' => new FakeRedis(),
                'allowed_classes' => ['kuiper\cache\tests\stash\driver\WildcardNs\*'],
            ]);
        }
    }
}
