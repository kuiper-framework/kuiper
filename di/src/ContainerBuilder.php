<?php

declare(strict_types=1);

namespace kuiper\di;

use Composer\Autoload\ClassLoader;
use DI\Container;
use DI\Definition\Source\AttributeBasedAutowiring;
use DI\Definition\Source\DefinitionArray;
use DI\Definition\Source\DefinitionFile;
use DI\Definition\Source\DefinitionSource;
use DI\Definition\Source\ReflectionBasedAutowiring;
use DI\Definition\Source\SourceChain;
use DI\Proxy\NativeProxyFactory;
use DI\Proxy\ProxyFactory;
use kuiper\di\attribute\Configuration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * @psalm-template ContainerClass of Container
 */
class ContainerBuilder implements ContainerBuilderInterface
{
    /**
     * Name of the container class, used to create the container.
     *
     * @var class-string<Container>
     *
     * @psalm-var class-string<ContainerClass>
     */
    private string $containerClass;

    private bool $useAutowiring = true;

    private bool $useAttributes = true;

    private BeanAwareAutowiring $autowiring;

    /**
     * If PHP-DI is wrapped in another container, this references the wrapper.
     */
    private ?ContainerInterface $wrapperContainer = null;

    /**
     * @var array<DefinitionSource|string|array<mixed>>
     */
    private array $definitionSources = [];

    /**
     * Whether the container has already been built.
     */
    private bool $locked = false;

    /**
     * If set, write the proxies to disk in this directory to improve performances.
     */
    private ?string $proxyDirectory = null;

    /**
     * Configuration objects.
     *
     * @var object[]
     */
    private array $configurations = [];

    /**
     * Stack to track currently configuring classes for circular dependency detection.
     *
     * @var array<string, true>
     */
    private array $configuringClasses = [];

    /**
     * Builder for creating ComponentScanner instances.
     */
    private ?ComponentScannerBuilder $scannerBuilder = null;

    /**
     * @param class-string<Container> $containerClass name of the container class, used to create the container
     *
     * @psalm-param class-string<ContainerClass> $containerClass
     */
    public function __construct(
        private readonly ClassLoader $classLoader,
        private readonly ConfigInterface $config,
        string $containerClass = Container::class,
    ) {
        $this->containerClass = $containerClass;
        $this->autowiring = new BeanAwareAutowiring();
    }

    /**
     * Enable or disable the use of autowiring to guess injections.
     *
     * Enabled by default.
     *
     * @return $this
     */
    public function useAutowiring(bool $bool): self
    {
        $this->ensureNotLocked();

        $this->useAutowiring = $bool;

        return $this;
    }

    /**
     * Enable or disable the use of PHP 8 attributes to configure injections.
     *
     * Disabled by default.
     *
     * @return $this
     */
    public function useAttributes(bool $bool): self
    {
        $this->ensureNotLocked();

        $this->useAttributes = $bool;

        return $this;
    }

    /**
     * Configure the proxy generation.
     *
     * For dev environment, use `writeProxiesToFile(false)` (default configuration)
     * For production environment, use `writeProxiesToFile(true, 'tmp/proxies')`
     *
     * @see https://php-di.org/doc/lazy-injection.html
     *
     * @param bool        $writeToFile    If true, write the proxies to disk to improve performances
     * @param string|null $proxyDirectory Directory where to write the proxies
     *
     * @return $this
     *
     * @throws \InvalidArgumentException when writeToFile is set to true and the proxy directory is null
     */
    public function writeProxiesToFile(bool $writeToFile, ?string $proxyDirectory = null): self
    {
        $this->ensureNotLocked();

        if ($writeToFile && null === $proxyDirectory) {
            throw new \InvalidArgumentException('The proxy directory must be specified if you want to write proxies on disk');
        }
        $this->proxyDirectory = $writeToFile ? $proxyDirectory : null;

        return $this;
    }

    /**
     * If PHP-DI's container is wrapped by another container, we can
     * set this so that PHP-DI will use the wrapper rather than itself for building objects.
     *
     * @return $this
     */
    public function wrapContainer(ContainerInterface $otherContainer): self
    {
        $this->ensureNotLocked();

        $this->wrapperContainer = $otherContainer;

        return $this;
    }

    /**
     * Add definitions to the container.
     *
     * @param string|array|DefinitionSource ...$definitions Can be an array of definitions, the
     *                                                      name of a file containing definitions
     *                                                      or a DefinitionSource object.
     * @param array<mixed>                  $definitions
     *
     * @return $this
     */
    public function addDefinitions(string|array|DefinitionSource ...$definitions): self
    {
        $this->ensureNotLocked();

        foreach ($definitions as $definition) {
            $this->definitionSources[] = $definition;
        }

        return $this;
    }

    public function hasDefinition(string $name): bool
    {
        foreach (array_reverse($this->definitionSources) as $source) {
            if (is_array($source) && array_key_exists($name, $source)) {
                return true;
            }
            if ($source instanceof DefinitionSource && null !== $source->getDefinition($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ContainerBuilder<ContainerClass>
     */
    public function addBeanAwareInjection(BeanAwareInjection $injection): self
    {
        $this->autowiring->add($injection);

        return $this;
    }

    /**
     * Add a configuration object to the container.
     *
     * @throws \RuntimeException         if circular dependency is detected
     * @throws \InvalidArgumentException if a dependent configuration class is invalid
     */
    /**
     * @return ContainerBuilder<ContainerClass>
     */
    public function addConfiguration(object $configuration): self
    {
        $configClass = get_class($configuration);

        // Detect circular dependency
        if (isset($this->configuringClasses[$configClass])) {
            $chain = implode(' -> ', array_keys($this->configuringClasses));
            throw new \RuntimeException(sprintf('Circular dependency detected in configuration classes: %s -> %s', $chain, $configClass));
        }

        // Mark current class as being configured
        $this->configuringClasses[$configClass] = true;

        try {
            $this->attachConfigurationInterfaces($configuration);
            $this->processConfigurationAttributes($configuration);
            $this->registerConfiguration($configuration);
        } finally {
            // Always clear the mark
            unset($this->configuringClasses[$configClass]);
        }

        return $this;
    }

    /**
     * Attach container builder and config to configuration if it implements aware interfaces.
     */
    private function attachConfigurationInterfaces(object $configuration): void
    {
        if ($configuration instanceof ContainerBuilderAwareInterface) {
            $configuration->setContainerBuilder($this);
        }
        if ($configuration instanceof ConfigAwareInterface) {
            $configuration->setConfig($this->config);
        }
    }

    /**
     * Process Configuration attributes and handle dependencies.
     *
     * @throws \RuntimeException         if circular dependency is detected
     * @throws \InvalidArgumentException if a dependent configuration class is invalid
     */
    private function processConfigurationAttributes(object $configuration): void
    {
        $configurationClass = new \ReflectionClass($configuration);
        $configurationAttributes = $configurationClass->getAttributes(Configuration::class);

        if (empty($configurationAttributes)) {
            return;
        }

        foreach ($configurationAttributes as $reflectionAttribute) {
            /** @var Configuration $attribute */
            $attribute = $reflectionAttribute->newInstance();
            $this->processDependentConfigurations($attribute);
        }
    }

    /**
     * Process dependent configuration classes specified in Configuration attribute.
     *
     * @throws \RuntimeException         if circular dependency is detected
     * @throws \InvalidArgumentException if a dependent configuration class is invalid
     */
    private function processDependentConfigurations(Configuration $attribute): void
    {
        if (empty($attribute->getDependsOn())) {
            return;
        }

        foreach ($attribute->getDependsOn() as $dependConfigurationClass) {
            $this->validateAndAddConfiguration($dependConfigurationClass);
        }
    }

    /**
     * Validate and add a configuration class.
     *
     * @throws \InvalidArgumentException if the class is invalid
     * @throws \RuntimeException         if circular dependency is detected
     */
    private function validateAndAddConfiguration(string $className): void
    {
        // Validate class exists
        if (!class_exists($className)) {
            throw new \InvalidArgumentException(sprintf('Configuration class %s does not exist', $className));
        }

        // Validate class implements necessary interface
        if (!is_subclass_of($className, DefinitionConfiguration::class)) {
            throw new \InvalidArgumentException(sprintf('Configuration class %s must implement %s', $className, DefinitionConfiguration::class));
        }

        // Recursively add the configuration (circular dependency detection happens inside addConfiguration)
        $this->addConfiguration(new $className());
    }

    /**
     * Register the configuration in the configurations array.
     */
    private function registerConfiguration(object $configuration): void
    {
        $this->configurations[get_class($configuration)] = $configuration;
    }

    /**
     * Get or create the ComponentScannerBuilder.
     */
    private function getScannerBuilder(): ComponentScannerBuilder
    {
        if (null === $this->scannerBuilder) {
            $this->scannerBuilder = new ComponentScannerBuilder($this->classLoader);
        }

        return $this->scannerBuilder;
    }

    /**
     * @param array<mixed> $namespaces
     */
    /**
     * @param array<int, string> $namespaces
     *
     * @return ContainerBuilder<ContainerClass>
     */
    public function componentScan(array $namespaces): self
    {
        $this->ensureNotLocked();
        $this->getScannerBuilder()->addNamespaces($namespaces);

        return $this;
    }

    /**
     * @return ContainerBuilder<ContainerClass>
     */
    public function componentScanExclude(string $namespace): self
    {
        $this->ensureNotLocked();
        $this->getScannerBuilder()->excludeNamespace($namespace);

        return $this;
    }

    /**
     * Set the PSR-6 cache for component scan file metadata caching.
     *
     * This cache is used to store file metadata (class names, attributes, etc.)
     * to improve component scan performance. The cache is validated against
     * file modification times to ensure freshness.
     *
     * @param CacheItemPoolInterface|null $cache PSR-6 cache instance, or null to disable caching
     *
     * @return $this
     */
    public function setComponentScanCache(?CacheItemPoolInterface $cache): self
    {
        $this->ensureNotLocked();
        $this->getScannerBuilder()->withFileCache($cache);

        return $this;
    }

    /**
     * Set the logger for component scan debugging.
     *
     * This logger is passed to the ComponentScanner to enable logging
     * of the component scan process for debugging purposes.
     *
     * @param LoggerInterface|null $logger Logger instance, or null to disable logging
     *
     * @return $this
     */
    public function setComponentScanLogger(?LoggerInterface $logger): self
    {
        $this->ensureNotLocked();
        $this->getScannerBuilder()->withLogger($logger);

        return $this;
    }

    private function scanComponents(): void
    {
        if (null !== $this->scannerBuilder) {
            $scanner = $this->scannerBuilder->build();
            $scanner->scan();
        }
    }

    private function ensureNotLocked(): void
    {
        if ($this->locked) {
            throw new \LogicException('The ContainerBuilder cannot be modified after the container has been built');
        }
    }

    private function registerConfigurations(ComponentCollection $componentCollection): void
    {
        foreach ($componentCollection->get(Configuration::class) as $configuration) {
            $this->addConfiguration($configuration->getComponentClass()->toReflectionClass()->newInstance());
        }
        if (!empty($this->configurations)) {
            $definitionLoader = new ConfigurationDefinitionLoader($this->config, $this);
            foreach ($this->configurations as $configuration) {
                $this->addDefinitions($definitionLoader->getDefinitions($configuration));
            }
        }
    }

    public function build(): ContainerInterface
    {
        $this->scanComponents();

        // Get ComponentCollection from scanner builder if available
        $componentCollection = null !== $this->scannerBuilder
            ? $this->scannerBuilder->getComponentCollection()
            : new ComponentCollection();
        ComponentCollection::setInstance($componentCollection);

        $this->registerConfigurations($componentCollection);

        // Add ComponentDefinitionSource if there are scanned components
        if ($componentCollection->hasComponents()) {
            $this->addDefinitions(new ComponentDefinitionSource($componentCollection));
        }
        $this->addDefinitions(new ConfigDefinitionSource($this->config));

        // Register ComponentCollection in the container
        $this->addDefinitions([
            ConfigInterface::class => \DI\value($this->config),
            ComponentCollection::class => \DI\value($componentCollection),
        ]);

        $sources = array_reverse($this->definitionSources);

        if ($this->useAttributes) {
            $this->autowiring->setAutowiring(new AttributeBasedAutowiring());
            $sources[] = $this->autowiring;
        } elseif ($this->useAutowiring) {
            $this->autowiring->setAutowiring(new ReflectionBasedAutowiring());
            $sources[] = $this->autowiring;
        }

        $sources = array_map(function ($definitions) {
            if (is_string($definitions)) {
                // File
                return new DefinitionFile($definitions, $this->autowiring);
            }
            if (is_array($definitions)) {
                return new DefinitionArray($definitions, $this->autowiring);
            }

            return $definitions;
        }, $sources);
        /** @var list<DefinitionSource> $sources */
        $source = new SourceChain($sources);

        // Mutable definition source
        $source->setMutableDefinitionSource(new DefinitionArray([], $this->autowiring));

        $proxyFactory = (\PHP_VERSION_ID >= 80400)
            ? new NativeProxyFactory()
            : new ProxyFactory($this->proxyDirectory);

        $this->locked = true;

        $containerClass = $this->containerClass;

        $container = new $containerClass($source, $proxyFactory, $this->wrapperContainer);
        // 保存最近构建的容器，供无法注入容器的静态 API（如 Pinyin::getInstance()）懒解析服务
        ContainerRegistry::set($container);

        return $container;
    }
}
