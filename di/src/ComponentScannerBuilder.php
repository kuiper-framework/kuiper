<?php

declare(strict_types=1);

namespace kuiper\di;

use Composer\Autoload\ClassLoader;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Builder for creating ComponentScanner instances.
 *
 * This builder helps manage the complex configuration of ComponentScanner
 * and avoids parameter sprawl in the constructor.
 */
class ComponentScannerBuilder
{
    /**
     * @var array<string, true>
     */
    private array $namespacesToScan = [];

    /**
     * @var array<string, true>
     */
    private array $excludedNamespaces = [];

    private ?CacheItemPoolInterface $fileCache = null;
    private ?LoggerInterface $logger = null;
    private ComponentCollection $componentCollection;

    public function __construct(
        private readonly ClassLoader $classLoader,
    ) {
        // 以进程级全局集合为初始集合：ComponentCollection::register() 静态
        // 登记的组件先进全局集合，此前这里 new 一个空集合，静态登记的组件
        // 带不进主容器（a66852c6 只恢复了全局状态，没修这里）
        $this->componentCollection = ComponentCollection::getInstance();
    }

    /**
     * Set the file cache for component scanning.
     *
     * @param CacheItemPoolInterface|null $fileCache The PSR-6 cache instance
     *
     * @return $this
     */
    public function withFileCache(?CacheItemPoolInterface $fileCache): self
    {
        $this->fileCache = $fileCache;

        return $this;
    }

    /**
     * Set the logger for component scanning.
     *
     * @param LoggerInterface|null $logger The logger instance
     *
     * @return $this
     */
    public function withLogger(?LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Get the ComponentCollection instance.
     *
     * @return ComponentCollection The component collection
     */
    public function getComponentCollection(): ComponentCollection
    {
        return $this->componentCollection;
    }

    /**
     * Add a namespace to scan for components.
     *
     * @param string $namespace The namespace to scan
     *
     * @return $this
     */
    public function addNamespace(string $namespace): self
    {
        $this->namespacesToScan[$namespace] = true;

        return $this;
    }

    /**
     * Add multiple namespaces to scan for components.
     *
     * @param string[] $namespaces The namespaces to scan
     *
     * @return $this
     */
    public function addNamespaces(array $namespaces): self
    {
        foreach ($namespaces as $namespace) {
            $this->namespacesToScan[$namespace] = true;
        }

        return $this;
    }

    /**
     * Exclude a namespace from component scanning.
     *
     * @param string $namespace The namespace to exclude
     *
     * @return $this
     */
    public function excludeNamespace(string $namespace): self
    {
        $this->excludedNamespaces[$namespace] = true;

        return $this;
    }

    /**
     * Build and return a configured ComponentScanner instance.
     *
     * @return ComponentScanner The configured scanner
     */
    public function build(): ComponentScanner
    {
        return new ComponentScanner(
            $this->classLoader,
            $this->componentCollection,
            $this->fileCache,
            $this->logger,
            array_keys($this->namespacesToScan),
            array_keys($this->excludedNamespaces)
        );
    }
}
