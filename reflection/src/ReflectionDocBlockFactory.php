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

namespace kuiper\reflection;

use kuiper\helper\Text;
use kuiper\reflection\cache\LRUCache;
use kuiper\reflection\exception\ClassNotFoundException;
use kuiper\reflection\resolution\UseStatementCache;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\ClassType;
use kuiper\reflection\type\CompositeType;
use kuiper\reflection\type\MapType;

class ReflectionDocBlockFactory implements ReflectionDocBlockFactoryInterface
{
    private const METHOD_PARAM_REGEX = '/@param\s+([^\n]+?)\s+\$([a-zA-Z_\x7f-\xff][a-zA-Z\d_\x7f-\xff]*)/';

    private static ?self $instance = null;

    private readonly LRUCache $lruCache;

    public function __construct(
        int $cacheMaxSize,
        private readonly UseStatementCache $useStatementCache,
    ) {
        $this->lruCache = new LRUCache($cacheMaxSize);
    }

    /**
     * Backward compatible singleton factory.
     *
     * @deprecated 0.9 请通过 ReflectionConfiguration 获取
     *             ReflectionDocBlockFactoryInterface 实例（容器注入），
     *             静态单例与 DI 装配并存会导致缓存/配置不一致
     */
    public static function getInstance(): self
    {
        return self::$instance ??= new self(1000, new UseStatementCache());
    }

    /**
     * @deprecated 0.9 随 getInstance() 一并废弃，仅测试装配需要
     */
    public static function setInstance(?self $instance): void
    {
        self::$instance = $instance;
    }

    /**
     * Clears all cache.
     */
    public function clearCache(): void
    {
        $this->lruCache->clear();
    }

    /**
     * Gets cache statistics.
     *
     * @return array{size: int, max_size: int, mode: string}
     */
    public function getCacheStats(): array
    {
        return [
            'mode' => 'lru',
            'size' => $this->lruCache->getSize(),
            'max_size' => $this->lruCache->getMaxSize(),
        ];
    }

    public function createPropertyDocBlock(\ReflectionProperty $property): ReflectionPropertyDocBlockInterface
    {
        $docBlock = $this->getCached($property, function () use ($property): ReflectionPropertyDocBlock {
            $type = ReflectionType::fromPhpType($property->getType());
            if ($type->isUnknown()) {
                $type = $this->parseTypeFromDocBlock(
                    (string) $property->getDocComment(),
                    $this->getPropertyDeclaringClass($property),
                    'var'
                ) ?? $type;
            }

            return new ReflectionPropertyDocBlock($property, $type);
        }, 'property:');
        if (!$docBlock instanceof ReflectionPropertyDocBlockInterface) {
            throw new \RuntimeException('Failed to create property doc block');
        }

        return $docBlock;
    }

    public function createMethodDocBlock(\ReflectionMethod $method): ReflectionMethodDocBlockInterface
    {
        $docBlock = $this->getCached($method, function () use ($method): ReflectionMethodDocBlock {
            return new ReflectionMethodDocBlock($method, $this->getParameterTypes($method), $this->getReturnType($method));
        }, 'method:');
        if (!$docBlock instanceof ReflectionMethodDocBlockInterface) {
            throw new \RuntimeException('Failed to create method doc block');
        }

        return $docBlock;
    }

    /**
     * @param \ReflectionMethod $method
     *
     * @return array<string, ReflectionTypeInterface>
     */
    private function getParameterTypes(\ReflectionMethod $method): array
    {
        /** @var ReflectionTypeInterface[] $parameterTypes */
        $parameterTypes = [];
        foreach ($method->getParameters() as $parameter) {
            $parameterTypes[$parameter->getName()] = ReflectionType::fromPhpType($parameter->getType());
        }
        [$docBlock, $declaringClass] = $this->getMethodDocComment($method);
        if ('' !== $docBlock && preg_match_all(self::METHOD_PARAM_REGEX, $docBlock, $matches)) {
            foreach ($matches[2] as $index => $name) {
                if (!isset($parameterTypes[$name])) {
                    continue;
                }
                $docType = trim($matches[1][$index]);
                if ($parameterTypes[$name]->isUnknown()
                    || ($parameterTypes[$name]->isArray() && $this->isSpecificArrayType($docType))) {
                    // 未知类型，或 docblock 提供了比 array 更具体的元素类型（Foo[]、array<K,V>）
                    try {
                        $parameterTypes[$name] = $this->parseType($docType, $declaringClass);
                    } catch (ClassNotFoundException $e) {
                        // docblock 引用了未安装的可选依赖：保留原生类型，不影响整体构建
                    }
                }
            }
        }

        return $parameterTypes;
    }

    /**
     * docblock 中的数组类型是否比 PHP 的 array 更具体（如 Foo[]、array<K,V>）.
     */
    private function isSpecificArrayType(string $docType): bool
    {
        return str_contains($docType, '[]')
            || 1 === preg_match('/^(?:array|list|iterable|non-empty-array|non-empty-list)[<{]/', $docType);
    }

    private function getReturnType(\ReflectionMethod $method): ReflectionTypeInterface
    {
        $type = ReflectionType::fromPhpType($method->getReturnType());
        if (!$type->isUnknown()) {
            return $type;
        }
        [$docBlock, $declaringClass] = $this->getMethodDocComment($method);
        if ('' !== $docBlock && preg_match(self::getDocTagRegexp('return'), $docBlock)) {
            return $this->parseTypeFromDocBlock($docBlock, $declaringClass, 'return') ?? $type;
        }

        return $type;
    }

    private function getCached(\ReflectionMethod|\ReflectionProperty $reflection, callable $callback, string $prefix): mixed
    {
        $className = $reflection->getDeclaringClass()->getName();
        $key = $prefix.$reflection->getName();
        $cacheKey = $className.':'.$key;

        $value = $this->lruCache->get($cacheKey);
        if (null === $value) {
            $value = $callback();
            $this->lruCache->set($cacheKey, $value);
        }

        return $value;
    }

    /**
     * @param \ReflectionClass<object> $declaringClass
     */
    private function parseTypeFromDocBlock(string $docBlock, \ReflectionClass $declaringClass, string $annotationTag): ?ReflectionTypeInterface
    {
        if ('' !== $docBlock && preg_match(self::getDocTagRegexp($annotationTag), $docBlock, $matches)) {
            return $this->parseType($matches[1], $declaringClass);
        }

        return null;
    }

    private static function getDocTagRegexp(string $annotationTag): string
    {
        if ('param' === $annotationTag) {
            return '/@param\s+(.*?)\s*\$/ms';
        }

        return '#@'.$annotationTag.'\s+(.*?)\s*$#ms';
    }

    /**
     * Parses the type.
     *
     * @param \ReflectionClass<object> $declaringClass
     *
     * @return ReflectionTypeInterface
     */
    private function parseType(string $type, \ReflectionClass $declaringClass): ReflectionTypeInterface
    {
        if (empty($type)) {
            throw new \InvalidArgumentException('Type cannot be empty');
        }
        if (in_array($type, ['self', 'static', '$this'], true)) {
            return ReflectionType::parse($declaringClass->getName());
        }
        $reflectionType = ReflectionType::parse($type);

        return $this->resolveFqcn($reflectionType, $declaringClass);
    }

    /**
     * @param \ReflectionClass<object> $declaringClass
     *
     * @throws exception\SyntaxErrorException
     * @throws ClassNotFoundException
     * @throws exception\FileNotFoundException
     */
    private function resolveFqcn(ReflectionTypeInterface $type, \ReflectionClass $declaringClass): ReflectionTypeInterface
    {
        if ($type instanceof ArrayType) {
            $valueType = $this->resolveFqcn($type->getValueType(), $declaringClass);

            return new ArrayType($valueType, $type->getDimension(), $type->allowsNull());
        }
        if ($type instanceof MapType) {
            $valueType = $this->resolveFqcn($type->getValueType(), $declaringClass);

            return new MapType($type->getKeyType(), $valueType, $type->allowsNull());
        }

        if ($type instanceof CompositeType) {
            $types = [];
            foreach ($type->getTypes() as $subType) {
                $types[] = $this->resolveFqcn($subType, $declaringClass);
            }

            return CompositeType::create($types);
        }

        if ($type->isClass()) {
            $name = $type->getName();
            if ('\\' !== $name[0]) {
                // Use UseStatementCache to resolve class name from use statements
                $filePath = $declaringClass->getFileName();
                if (false !== $filePath) {
                    /** @var string $filePath */
                    $useStatementMap = $this->useStatementCache->getUseStatements($filePath);
                    $fqcn = $useStatementMap->resolveClass($name);
                    if (class_exists($fqcn) || interface_exists($fqcn)) {
                        return new ClassType($fqcn, $type->allowsNull());
                    }
                }
                // Fallback: try to resolve from the namespace
                $fqcn = $declaringClass->getNamespaceName().'\\'.$name;
                if (class_exists($fqcn) || interface_exists($fqcn)) {
                    return new ClassType($fqcn, $type->allowsNull());
                }
            }

            $this->assertClassExists($name);
        }

        return $type;
    }

    /**
     * @return array{0: string, 1: \ReflectionClass<object>}
     */
    private function getMethodDocComment(\ReflectionMethod $method): array
    {
        $doc = (string) $method->getDocComment();
        if (Text::isEmpty($doc) || false !== stripos($doc, '@inheritdoc')) {
            $name = $method->getName();
            $class = $method->getDeclaringClass();
            if ((false !== ($parent = $class->getParentClass())) && $parent->hasMethod($name)) {
                return $this->getMethodDocComment($parent->getMethod($name));
            }
            foreach ($class->getInterfaces() as $interface) {
                if ($interface->hasMethod($name)) {
                    $method = $interface->getMethod($name);

                    return [(string) $method->getDocComment(), $method->getDeclaringClass()];
                }
            }
        }

        return [$doc, $method->getDeclaringClass()];
    }

    /**
     * @throws ClassNotFoundException
     */
    private function assertClassExists(string $className): void
    {
        if (class_exists($className) || interface_exists($className)) {
            return;
        }
        throw new ClassNotFoundException("Class '$className' does not exist");
    }

    /**
     * @return \ReflectionClass<object>
     */
    protected function getPropertyDeclaringClass(\ReflectionProperty $property): \ReflectionClass
    {
        foreach ($property->getDeclaringClass()->getTraits() as $trait) {
            if ($trait->hasProperty($property->getName())) {
                return $trait;
            }
        }

        return $property->getDeclaringClass();
    }
}
