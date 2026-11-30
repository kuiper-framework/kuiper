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

namespace kuiper\rpc\server;

use kuiper\di\ContainerBuilderAwareInterface;
use kuiper\event\EventDispatcherAwareInterface;
use kuiper\event\EventListenerInterface;
use kuiper\event\EventSubscriberInterface;
use kuiper\helper\ConfigAwareInterface;
use kuiper\rpc\message\ServiceLocatorInterface;
use kuiper\web\view\ViewAwareInterface;
use Psr\Log\LoggerAwareInterface;

class Service
{
    /**
     * 这些接口的方法属于框架基础设施，不应暴露为 RPC 方法.
     */
    private const IGNORED_INTERFACES = [
        LoggerAwareInterface::class,
        ConfigAwareInterface::class,
        ContainerBuilderAwareInterface::class,
        EventDispatcherAwareInterface::class,
        EventListenerInterface::class,
        EventSubscriberInterface::class,
        ViewAwareInterface::class,
    ];

    /**
     * PHP 内置接口，不属于业务服务契约.
     */
    private const IGNORED_BUILTIN_INTERFACES = [
        \Stringable::class,
        \JsonSerializable::class,
        \Countable::class,
        \IteratorAggregate::class,
        \Iterator::class,
        \ArrayAccess::class,
        \Traversable::class,
        \Serializable::class,
        \UnitEnum::class,
        \BackedEnum::class,
    ];

    /**
     * @param callable[] $methods
     */
    public function __construct(
        private readonly ServiceLocatorInterface $serviceLocator,
        private readonly object $service,
        private readonly array $methods = [],
    ) {
    }

    public function getServiceLocator(): ServiceLocatorInterface
    {
        return $this->serviceLocator;
    }

    public function getService(): object
    {
        return $this->service;
    }

    /**
     * @return callable[]
     */
    public function getMethods(): array
    {
        return $this->methods;
    }

    public function hasMethod(string $name): bool
    {
        return isset($this->methods[$name]);
    }

    public function getMethod(string $name): ?callable
    {
        return $this->methods[$name] ?? null;
    }

    public static function fromObject(object $service, ServiceLocatorInterface $locator): self
    {
        $reflectionClass = new \ReflectionClass($service);
        $serviceInterfaces = array_values(array_filter(
            $reflectionClass->getInterfaceNames(),
            static fn (string $interface): bool => self::isServiceInterface($interface)
        ));

        if ([] !== $serviceInterfaces) {
            return new self($locator, $service, self::collectInterfaceMethods($service, $serviceInterfaces));
        }

        return new self($locator, $service, self::collectPublicMethods($service, $reflectionClass));
    }

    /**
     * @param class-string[] $interfaces
     *
     * @return array<string, callable>
     */
    private static function collectInterfaceMethods(object $service, array $interfaces): array
    {
        $methods = [];
        foreach ($interfaces as $interface) {
            foreach ((new \ReflectionClass($interface))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isStatic()) {
                    continue;
                }
                $callable = [$service, $method->getName()];
                if (is_callable($callable)) {
                    $methods[$method->getName()] = $callable;
                }
            }
        }

        return $methods;
    }

    /**
     * @param \ReflectionClass<object> $reflectionClass
     *
     * @return array<string, callable>
     */
    private static function collectPublicMethods(object $service, \ReflectionClass $reflectionClass): array
    {
        $methods = [];
        $ignoredMethods = self::getIgnoredMethods($reflectionClass);
        foreach ($reflectionClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $methodName = $method->getName();
            if ($method->isConstructor()
                || $method->isDestructor()
                || $method->isStatic()
                || str_starts_with($methodName, '__')
                || isset($ignoredMethods[$methodName])) {
                continue;
            }
            $callable = [$service, $methodName];
            if (is_callable($callable)) {
                $methods[$methodName] = $callable;
            }
        }

        return $methods;
    }

    private static function isServiceInterface(string $interface): bool
    {
        if (str_starts_with($interface, 'Psr\\')) {
            return false;
        }

        return !in_array($interface, self::IGNORED_INTERFACES, true)
            && !in_array($interface, self::IGNORED_BUILTIN_INTERFACES, true);
    }

    /**
     * @param \ReflectionClass<object> $reflectionClass
     *
     * @return array<string, true>
     */
    private static function getIgnoredMethods(\ReflectionClass $reflectionClass): array
    {
        $ignored = [];
        foreach (self::IGNORED_INTERFACES as $interface) {
            if (!$reflectionClass->implementsInterface($interface)) {
                continue;
            }
            foreach ((new \ReflectionClass($interface))->getMethods() as $method) {
                $ignored[$method->getName()] = true;
            }
        }

        return $ignored;
    }
}
