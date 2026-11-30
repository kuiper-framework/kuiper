<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\di\Component;
use kuiper\di\ComponentCollection;
use kuiper\helper\Config;
use kuiper\rpc\attribute\RpcService;
use kuiper\reflection\ReflectionClassInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcServerConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class RpcServiceAutoRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        ComponentCollection::setInstance(new ComponentCollection());
    }

    protected function tearDown(): void
    {
        ComponentCollection::clearInstance();
    }

    public function testInterfaceAnnotationRegistersImplementationFromContainer(): void
    {
        $this->registerMetadataComponent(TestDemoService::class, new RpcService(service: 'demo.DemoService'));

        $implementation = new TestDemoServiceImpl();
        $registry = $this->createRegistry([TestDemoService::class => $implementation]);

        self::assertSame(
            $implementation,
            $registry->getService(new ServiceLocatorImpl('demo.DemoService', '', '1.0'))
        );
    }

    public function testInterfaceWithoutImplementationIsSkipped(): void
    {
        $this->registerMetadataComponent(TestDemoService::class, new RpcService(service: 'demo.DemoService'));

        $registry = $this->createRegistry([]);

        self::assertNull($registry->getService(new ServiceLocatorImpl('demo.DemoService', '', '1.0')));
    }

    /**
     * @param array<string, object> $services
     */
    private function createRegistry(array $services): \kuiper\rpc\server\ServiceRegistryInterface
    {
        $container = new class($services) implements ContainerInterface {
            /**
             * @param array<string, object> $services
             */
            public function __construct(private readonly array $services)
            {
            }

            public function get(string $id): mixed
            {
                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };

        $configuration = new RpcServerConfiguration();
        $configuration->setConfig(Config::create([
            'application' => ['rpc' => ['server' => []]],
        ]));

        return $configuration->createServiceRegistry($container);
    }

    private function registerMetadataComponent(string $className, object $attribute): void
    {
        $reflection = $this->createMock(ReflectionClassInterface::class);
        $reflection->method('getName')->willReturn($className);
        $reflection->method('isInstantiable')->willReturn(false);
        ComponentCollection::register(new Component($attribute, $reflection));
    }
}

interface TestDemoService
{
    public function hello(string $name): string;
}

class TestDemoServiceImpl implements TestDemoService
{
    public function hello(string $name): string
    {
        return 'Hello, '.$name;
    }
}
