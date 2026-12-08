<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\di;

use Composer\Autoload\ClassLoader;
use kuiper\reflection\analysis\StaticClassAnalyzer;
use kuiper\reflection\ReflectionClassInterface;
use kuiper\reflection\ReflectionNamespace;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Attribute\AsCommand;

class ComponentScanner implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @var array<mixed>
     */
    private static array $COMPONENT_ATTRIBUTES = [
        attribute\Component::class,
        AsCommand::class,
    ];

    /**
     * @param string[] $namespacesToScan
     * @param string[] $excludedNamespaces
     */
    public function __construct(
        private readonly ClassLoader $classLoader,
        private readonly ComponentCollection $componentCollection,
        private readonly ?CacheItemPoolInterface $cache = null,
        ?LoggerInterface $logger = null,
        private array $namespacesToScan = [],
        private array $excludedNamespaces = [],
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * 注册额外的组件注解类.
     *
     * @deprecated 该方法维护一个进程级可变的静态全局数组，且仓库内外均无调用方；
     *             扫描注解集合应保持不可变。当前没有等价的公开扩展点，
     *             如有扩展需求请提出 issue 增加构造参数。
     */
    public static function register(string $componentClass): void
    {
        if (!in_array($componentClass, self::$COMPONENT_ATTRIBUTES, true)) {
            self::$COMPONENT_ATTRIBUTES[] = $componentClass;
        }
    }

    public function scan(): void
    {
        if (empty($this->namespacesToScan)) {
            return;
        }
        $namespaces = array_reverse($this->namespacesToScan);
        $this->logger?->debug('Scanning components in namespaces', ['namespaces' => $namespaces]);
        // 静态分析阶段的告警（如无法静态求值的 attribute 参数）必须走扫描器
        // 自己的 logger：ReflectionNamespace 默认给 StaticClassAnalyzer 的是
        // NullLogger，不显式传入就会静默
        $ns = new ReflectionNamespace(
            $this->classLoader,
            $this->cache,
            new StaticClassAnalyzer(logger: $this->logger),
            $this->logger,
        );
        $scannedCount = 0;
        $registeredCount = 0;
        foreach ($ns->getClasses($namespaces) as $className => $reflectionClass) {
            ++$scannedCount;
            if ($this->shouldIgnore($className)) {
                $this->logger?->debug('Ignoring component', ['class' => $className]);
                continue;
            }
            /** @var ReflectionClassInterface $reflectionClass */
            $this->registerComponent($className, $reflectionClass);
            ++$registeredCount;
        }
        $this->logger?->debug('Component scan completed', [
            'scanned' => $scannedCount,
            'registered' => $registeredCount,
            'namespaces' => $namespaces,
        ]);
    }

    /**
     * @throws \RuntimeException if component registration fails
     */
    private function registerComponent(string $className, ReflectionClassInterface $reflectionClass): void
    {
        foreach (self::$COMPONENT_ATTRIBUTES as $attributeClass) {
            if (!is_string($attributeClass) || !class_exists($attributeClass)) {
                continue;
            }

            try {
                foreach ($reflectionClass->getAttributes($attributeClass, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $component = new Component($attribute->newInstance(), $reflectionClass);
                    $this->componentCollection->addComponent($component);
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException(sprintf('Failed to register component %s with attribute %s: %s', $className, $attributeClass, $e->getMessage()), 0, $e);
            }
        }
    }

    private function shouldIgnore(string $className): bool
    {
        foreach ($this->excludedNamespaces as $excludedNamespace) {
            // 归一化为命名空间前缀（带尾部反斜杠）再匹配：排除 App\Foo 时
            // 不能连带排除 App\Foobar（裸前缀匹配的边界错误）
            if (str_starts_with($className, rtrim($excludedNamespace, '\\').'\\')) {
                return true;
            }
        }

        return false;
    }
}
