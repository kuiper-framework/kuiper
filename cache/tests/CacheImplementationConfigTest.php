<?php

declare(strict_types=1);

namespace kuiper\cache;

use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;

/**
 * CACHE_IMPLEMENTATION 简写：除了环境变量，也必须能通过应用配置指定。
 */
class CacheImplementationConfigTest extends TestCase
{
    public function testImplementationFromConfigEnablesFileDriver(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'implementation' => 'file',
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertTrue($config->getBool('application.cache.file.enabled'));
    }

    public function testImplementationFromConfigSupportsMultipleDrivers(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'implementation' => 'memory,file',
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertTrue($config->getBool('application.cache.memory.enabled'));
        $this->assertTrue($config->getBool('application.cache.file.enabled'));
    }

    public function testWithoutImplementationNothingIsForced(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'file' => ['enabled' => false],
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertFalse($config->getBool('application.cache.file.enabled'));
    }
}
