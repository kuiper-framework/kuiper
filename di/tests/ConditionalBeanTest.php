<?php

declare(strict_types=1);

namespace kuiper\di;

use DI\Definition\Exception\InvalidDefinition;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\ConditionalOnMissingBean;
use kuiper\di\attribute\ConditionalOnMissingClass;
use kuiper\di\attribute\ConditionalOnProperty;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class ConditionalBeanTest extends TestCase
{
    public function testConditionsFilterBeans(): void
    {
        $loader = new ConfigurationDefinitionLoader(Config::create([
            'demo' => ['enabled' => true],
        ]));

        $definitions = $loader->getDefinitions(new ConditionalDemoConfiguration());

        $this->assertArrayHasKey(ConditionalPresentBean::class, $definitions);
        $this->assertArrayNotHasKey(ConditionalMissingBean::class, $definitions);
        $this->assertArrayHasKey(ConditionalEnabledBean::class, $definitions);
        $this->assertArrayNotHasKey(ConditionalDisabledBean::class, $definitions);
    }

    public function testConditionalOnMissingBeanSeesSameConfiguration(): void
    {
        $loader = new ConfigurationDefinitionLoader();
        $definitions = $loader->getDefinitions(new ConditionalSameConfigBeanConfiguration());

        $this->assertArrayHasKey(ConditionalPresentBean::class, $definitions);
        $this->assertArrayNotHasKey(ConditionalMissingBean::class, $definitions);
    }

    public function testConditionalOnMissingBean(): void
    {
        $loader = new ConfigurationDefinitionLoader(null, $this->builder([]));
        $definitions = $loader->getDefinitions(new ConditionalMissingBeanConfiguration());
        $this->assertArrayHasKey(ConditionalMissingBean::class, $definitions);

        $loader = new ConfigurationDefinitionLoader(null, $this->builder([ConditionalPresentBean::class]));
        $definitions = $loader->getDefinitions(new ConditionalMissingBeanConfiguration());
        $this->assertArrayNotHasKey(ConditionalMissingBean::class, $definitions);
    }

    public function testDisabledBeanDoesNotSuppressMissingBeanFallback(): void
    {
        // 被 #[ConditionalOnClass] 禁用的 Bean 不应该抑制 #[ConditionalOnMissingBean] 的兜底实现
        $loader = new ConfigurationDefinitionLoader();
        $definitions = $loader->getDefinitions(new ConditionalDisabledPrimaryConfiguration());

        $this->assertArrayNotHasKey(ConditionalPresentBean::class, $definitions);
        $this->assertArrayHasKey(ConditionalMissingBean::class, $definitions);
    }

    /**
     * #[ConditionalOnMissingBean] 跨配置类：真实实现来自先注册的配置 A（落
     * internalSources），兜底配置 B 的条件必须能看到它，否则兜底 Bean 覆盖
     * 真实实现（12d85c15 后 hasDefinition 看不到 internalSources，实测
     * BASE=A、HEAD=B-fallback）.
     */
    public function testConditionalOnMissingBeanSeesBeansFromEarlierConfiguration(): void
    {
        $builder = new ContainerBuilder($this->createMock(\Composer\Autoload\ClassLoader::class), \kuiper\helper\Config::create([]));
        $builder->addConfiguration(new CrossConfigPrimaryConfiguration());
        $builder->addConfiguration(new CrossConfigFallbackConfiguration());
        $container = $builder->build();

        // 配置 A 的真实实现正常注册
        $this->assertInstanceOf(ConditionalPresentBean::class, $container->get(ConditionalPresentBean::class));

        // 配置 B 的兜底 Bean 被条件抑制：CrossConfigFallbackBean 的构造参数
        // string 无默认值，无法 autowire——若兜底定义存在则工厂可正常创建
        try {
            $bean = $container->get(CrossConfigFallbackBean::class);
            $this->fail(sprintf('Fallback bean should be suppressed, got %s', get_class($bean)));
        } catch (InvalidDefinition $e) {
            $this->assertStringContainsString('no value defined or guessable', $e->getMessage());
        }
    }

    /**
     * @param string[] $defined
     */
    private function builder(array $defined): ContainerBuilderInterface
    {
        return new class($defined) implements ContainerBuilderInterface {
            /**
             * @param string[] $defined
             */
            public function __construct(private readonly array $defined)
            {
            }

            public function addBeanAwareInjection(BeanAwareInjection $injection): self
            {
                return $this;
            }

            public function build(): ContainerInterface
            {
                throw new \LogicException('not used');
            }

            public function hasDefinition(string $name): bool
            {
                return in_array($name, $this->defined, true);
            }
        };
    }
}

class ConditionalDisabledPrimaryConfiguration
{
    #[Bean]
    #[ConditionalOnClass(\Kuiper\Missing\OptionalDependency::class)]
    public function primary(): ConditionalPresentBean
    {
        return new ConditionalPresentBean();
    }

    #[Bean]
    #[ConditionalOnMissingBean(ConditionalPresentBean::class)]
    public function fallback(): ConditionalMissingBean
    {
        return new ConditionalMissingBean();
    }
}

class ConditionalSameConfigBeanConfiguration
{
    #[Bean]
    public function primary(): ConditionalPresentBean
    {
        return new ConditionalPresentBean();
    }

    #[Bean]
    #[ConditionalOnMissingBean(ConditionalPresentBean::class)]
    public function fallback(): ConditionalMissingBean
    {
        return new ConditionalMissingBean();
    }
}

class ConditionalMissingBeanConfiguration
{
    #[Bean]
    #[ConditionalOnMissingBean(ConditionalPresentBean::class)]
    public function fallback(): ConditionalMissingBean
    {
        return new ConditionalMissingBean();
    }
}

class ConditionalDemoConfiguration
{
    #[Bean]
    #[ConditionalOnClass(\stdClass::class)]
    public function present(): ConditionalPresentBean
    {
        return new ConditionalPresentBean();
    }

    #[Bean]
    #[ConditionalOnMissingClass(\stdClass::class)]
    public function missing(): ConditionalMissingBean
    {
        return new ConditionalMissingBean();
    }

    #[Bean]
    #[ConditionalOnProperty('demo.enabled', hasValue: true)]
    public function enabled(): ConditionalEnabledBean
    {
        return new ConditionalEnabledBean();
    }

    #[Bean]
    #[ConditionalOnProperty('demo.enabled', hasValue: false)]
    public function disabled(): ConditionalDisabledBean
    {
        return new ConditionalDisabledBean();
    }
}

class ConditionalPresentBean
{
}

class ConditionalMissingBean
{
}

class ConditionalEnabledBean
{
}

class ConditionalDisabledBean
{
}

class CrossConfigPrimaryConfiguration
{
    #[Bean]
    public function primary(): ConditionalPresentBean
    {
        return new ConditionalPresentBean();
    }
}

class CrossConfigFallbackConfiguration
{
    #[Bean]
    #[ConditionalOnMissingBean(ConditionalPresentBean::class)]
    public function fallback(): CrossConfigFallbackBean
    {
        return new CrossConfigFallbackBean('from-fallback');
    }
}

class CrossConfigFallbackBean
{
    public function __construct(private readonly string $required)
    {
    }

    public function getRequired(): string
    {
        return $this->required;
    }
}
