<?php

declare(strict_types=1);

namespace kuiper\cache\stash\driver;

use PHPUnit\Framework\TestCase;

class EphemeralAllowedClassesFixture
{
    public string $name = 'foo';
}

/**
 * allowed_classes 白名单必须真正生效（此前配置键被 mapKeys 改名后静默失效）。
 */
class EphemeralAllowedClassesTest extends TestCase
{
    public function testWhitelistedClassIsRestored(): void
    {
        $driver = new Ephemeral(['allowed_classes' => [EphemeralAllowedClassesFixture::class]]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    public function testClassOutsideWhitelistBecomesIncomplete(): void
    {
        $driver = new Ephemeral(['allowed_classes' => []]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $data['data']['obj'] ?? null);
    }

    public function testCamelCaseKeyIsAlsoAccepted(): void
    {
        $driver = new Ephemeral(['allowedClasses' => [EphemeralAllowedClassesFixture::class]]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    public function testDefaultAllowsEverything(): void
    {
        $driver = new Ephemeral();
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }
}
