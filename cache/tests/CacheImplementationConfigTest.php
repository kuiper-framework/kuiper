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

    /**
     * 简写里的 redis 只「确保挂载」，不覆盖配置：用户手工配置的
     * application.cache.redis 子键（allowed_classes 白名单等）必须原样保留，
     * 否则「配了白名单又用简写」的用户白名单会凭空消失.
     */
    public function testRedisShorthandPreservesManuallyConfiguredAllowedClasses(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'implementation' => 'memory,redis',
                    'redis' => [
                        'allowed_classes' => ['App\Dto\*'],
                    ],
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        // redis 层被挂载（cacheItemPool 按 application.cache.redis.enabled 判断）
        $redisOptions = $config->get('application.cache.redis');
        $this->assertIsArray($redisOptions);
        $this->assertTrue($redisOptions['enabled']);
        // 手工配置的白名单仍在
        $this->assertSame(['App\Dto\*'], $redisOptions['allowed_classes']);
    }

    /**
     * 未配置 redis 节点时简写仍负责挂载（行为与修复前一致）.
     */
    public function testRedisShorthandMountsRedisWhenNotConfigured(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'implementation' => 'memory,redis',
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertSame(['enabled' => true], $config->get('application.cache.redis'));
    }

    /**
     * 简写里的 redis 不影响已显式设置为空数组的 redis 节点（等价于挂载默认配置）.
     */
    public function testRedisShorthandKeepsExplicitEmptyArray(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'implementation' => 'redis',
                    'redis' => [],
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertSame(['enabled' => true], $config->get('application.cache.redis'));
    }

    /**
     * 用户显式 enabled=false 是明确的关闭意图：简写不得推翻.
     */
    public function testRedisShorthandRespectsExplicitEnabledFalse(): void
    {
        $config = Config::create([
            'application' => [
                'cache' => [
                    'implementation' => 'redis',
                    'redis' => ['enabled' => false],
                ],
            ],
        ]);

        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertFalse($config->get('application.cache.redis.enabled'));
    }
}
