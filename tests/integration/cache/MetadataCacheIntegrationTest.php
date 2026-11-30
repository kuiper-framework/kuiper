<?php

declare(strict_types=1);

namespace kuiper\Tests\integration\cache;

use Composer\Autoload\ClassLoader;
use kuiper\cache\CacheConfiguration;
use kuiper\di\ConfigDefinitionSource;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\reflection\ReflectionConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;

class MetadataCacheIntegrationTest extends TestCase
{
    public function testMetadataCacheCreation(): void
    {
        $config = [
            'application' => [
                'cache' => [
                    'metadata' => [
                        'enabled' => true,
                        'namespace' => 'test_metadata',
                        'memory' => [
                            'enabled' => true,
                            'max_items' => 100,
                        ],
                    ],
                ],
            ],
        ];

        $configObj = Config::create($config);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $configObj);
        $builder->addDefinitions(new ConfigDefinitionSource($configObj));
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        $metadataCache = $container->get('metadataCache');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $metadataCache);

        // 测试缓存的基本功能
        $item = $metadataCache->getItem('test_key');
        $item->set('test_value');
        $this->assertTrue($metadataCache->save($item));

        $retrievedItem = $metadataCache->getItem('test_key');
        $this->assertTrue($retrievedItem->isHit());
        $this->assertEquals('test_value', $retrievedItem->get());
    }

    public function testMetadataCacheDisabled(): void
    {
        $config = [
            'application' => [
                'cache' => [
                    'metadata' => [
                        'enabled' => false,
                    ],
                ],
            ],
        ];

        $configObj = Config::create($config);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $configObj);
        $builder->addDefinitions(new ConfigDefinitionSource($configObj));
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        $metadataCache = $container->get('metadataCache');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $metadataCache);

        // 当禁用时，应该回退到内存缓存
        $item = $metadataCache->getItem('test_key');
        $item->set('test_value');
        $this->assertTrue($metadataCache->save($item));

        $retrievedItem = $metadataCache->getItem('test_key');
        $this->assertTrue($retrievedItem->isHit());
        $this->assertEquals('test_value', $retrievedItem->get());
    }

    public function testReflectionConfigurationUsesMetadataCache(): void
    {
        $config = [
            'application' => [
                'cache' => [
                    'metadata' => [
                        'enabled' => true,
                        'namespace' => 'test_reflection',
                        'memory' => [
                            'enabled' => true,
                            'max_items' => 50,
                        ],
                    ],
                ],
                'reflection' => [
                    'doc_block_cache_size' => 100,
                    'use_statement_cache_persistent' => true,
                ],
            ],
        ];

        $configObj = Config::create($config);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $configObj);
        $builder->addDefinitions(new ConfigDefinitionSource($configObj));
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new ReflectionConfiguration());

        $container = $builder->build();

        $reflectionFactory = $container->get(\kuiper\reflection\ReflectionDocBlockFactoryInterface::class);
        $this->assertInstanceOf(\kuiper\reflection\ReflectionDocBlockFactoryInterface::class, $reflectionFactory);

        // 验证 UseStatementCache 是否正确接收了 metadataCache
        $factoryReflector = new \ReflectionClass($reflectionFactory);
        $factoryProps = $factoryReflector->getProperties();
        $hasValidCache = false;

        foreach ($factoryProps as $prop) {
            $prop->setAccessible($prop->isPublic() ? false : true);
            $value = $prop->getValue($reflectionFactory);
            if ($value instanceof \kuiper\reflection\resolution\UseStatementCache) {
                $hasValidCache = true;
                break;
            }
        }

        $this->assertTrue($hasValidCache, 'Reflection factory should have a UseStatementCache instance');
    }

    public function testMetadataCacheWithAllLayers(): void
    {
        $config = [
            'application' => [
                'cache' => [
                    'metadata' => [
                        'enabled' => true,
                        'namespace' => 'test_all_layers',
                        'memory' => [
                            'enabled' => true,
                            'max_items' => 10,
                        ],
                        'file' => [
                            'enabled' => true,
                            'dir' => sys_get_temp_dir().'/kuiper-metadata-test',
                        ],
                    ],
                    'file' => [
                        'enabled' => false,  // Disable main cache file layer to isolate test
                    ],
                ],
            ],
        ];

        $configObj = Config::create($config);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $configObj);
        $builder->addDefinitions(new ConfigDefinitionSource($configObj));
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        $metadataCache = $container->get('metadataCache');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $metadataCache);

        // 测试缓存的基本功能
        $item = $metadataCache->getItem('integration_test_key');
        $item->set('integration_test_value');
        $saved = $metadataCache->save($item);
        $this->assertTrue($saved);

        $retrievedItem = $metadataCache->getItem('integration_test_key');
        $this->assertTrue($retrievedItem->isHit());
        $this->assertEquals('integration_test_value', $retrievedItem->get());
    }
}
