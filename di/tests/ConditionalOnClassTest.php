<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\ConfigurationDefinitionLoader;
use kuiper\di\DefinitionConfiguration;
use kuiper\di\attribute\ConditionalOnClass;
use PHPUnit\Framework\TestCase;

/**
 * 配置类级的 #[ConditionalOnClass].
 *
 * 可选依赖从 composer 的 require 移到 suggest 后，应用没装对应包时，
 * 依赖它的配置类要整体跳过（而不是抛"类不存在"）。
 */
class ConditionalOnClassTest extends TestCase
{
    private ConfigurationDefinitionLoader $loader;

    protected function setUp(): void
    {
        $this->loader = new ConfigurationDefinitionLoader();
    }

    public function testConfigurationIsSkippedWhenClassIsMissing(): void
    {
        $configuration = new #[ConditionalOnClass('Definitely\\Missing\\Package')] class implements DefinitionConfiguration {
            public function getDefinitions(): array
            {
                throw new \RuntimeException('getDefinitions 不应被执行');
            }
        };

        $this->assertSame([], $this->loader->getDefinitions($configuration));
    }

    public function testConfigurationIsLoadedWhenClassExists(): void
    {
        $configuration = new #[ConditionalOnClass(\ArrayObject::class)] class implements DefinitionConfiguration {
            public function getDefinitions(): array
            {
                return ['ok' => 'yes'];
            }
        };

        $this->assertSame(['ok' => 'yes'], $this->loader->getDefinitions($configuration));
    }

    public function testMethodLevelConditionStillWorks(): void
    {
        $configuration = new class {
            #[\kuiper\di\attribute\Bean]
            #[\kuiper\di\attribute\ConditionalOnClass('Definitely\\Missing\\Package')]
            public function skipped(): string
            {
                return 'x';
            }

            #[\kuiper\di\attribute\Bean]
            public function kept(): string
            {
                return 'y';
            }
        };

        $this->assertSame(['kept'], array_keys($this->loader->getDefinitions($configuration)));
    }

    /**
     * 各组件的配置类都带类级条件：依赖的可选包没装时整体不装配.
     */
    public function testComponentConfigurationsDeclareClassLevelConditions(): void
    {
        $expected = [
            \kuiper\web\WebConfiguration::class => \Slim\App::class,
            \kuiper\console\ConsoleApplicationConfiguration::class => \Symfony\Component\Console\Application::class,
            \kuiper\http\client\HttpClientConfiguration::class => \GuzzleHttp\ClientInterface::class,
            \kuiper\rpc\RpcClientConfiguration::class => \GuzzleHttp\Client::class,
            \kuiper\logger\LoggerConfiguration::class => \Monolog\Logger::class,
            \kuiper\otel\OtelConfiguration::class => \OpenTelemetry\API\Trace\Propagation\TraceContextPropagator::class,
            \kuiper\db\DbConfiguration::class => \Aura\SqlQuery\QueryFactory::class,
        ];

        foreach ($expected as $configurationClass => $requiredClass) {
            $attributes = (new \ReflectionClass($configurationClass))->getAttributes(ConditionalOnClass::class);
            $this->assertNotEmpty($attributes, $configurationClass.' 缺少类级 #[ConditionalOnClass]');
            $classes = array_map(static fn ($a) => $a->newInstance()->className, $attributes);
            $this->assertContains($requiredClass, $classes, $configurationClass.' 的条件类不对');
        }
    }

    /**
     * serializer 是反例：valinor 是可选依赖（suggest），类级条件会让未装
     * valinor 时整个配置类（含默认 kuiper 序列化器）失效，因此只能用方法级条件.
     */
    public function testSerializerUsesMethodLevelConditionsForValinor(): void
    {
        $reflection = new \ReflectionClass(\kuiper\serializer\SerializerConfiguration::class);
        $this->assertSame([], $reflection->getAttributes(ConditionalOnClass::class), 'SerializerConfiguration 不能有类级 #[ConditionalOnClass]');

        foreach (['valinorMapperBuilder', 'valinorNormalizerBuilder'] as $method) {
            $attributes = $reflection->getMethod($method)->getAttributes(ConditionalOnClass::class);
            $this->assertNotEmpty($attributes, $method.' 缺少方法级 #[ConditionalOnClass]');
        }
    }
}
