<?php

declare(strict_types=1);

namespace kuiper\di;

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
