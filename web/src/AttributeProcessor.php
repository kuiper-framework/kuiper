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

namespace kuiper\web;

use kuiper\di\ComponentCollection;
use kuiper\helper\Text;
use kuiper\reflection\ReflectionClassInterface;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\middleware\MiddlewareFactory;
use Psr\Container\ContainerInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Interfaces\RouteGroupInterface;
use Slim\Interfaces\RouteInterface;

class AttributeProcessor implements AttributeProcessorInterface
{
    private bool $processed = false;

    public function __construct(
        private readonly ContainerInterface $container,
        /** @var RouteCollectorProxyInterface<ContainerInterface> */
        private readonly RouteCollectorProxyInterface $routeCollector,
        private readonly ?string $contextUrl = null,
        private readonly ?string $namespace = null,
    ) {
    }

    public function process(): void
    {
        // 如果已经处理过路由,则跳过 (路由缓存优化)
        if ($this->processed) {
            return;
        }

        $seen = [];
        foreach (ComponentCollection::getComponents(Controller::class) as $attribute) {
            $controllerClass = $attribute->getComponentClass();
            if (null !== $this->namespace && !str_starts_with($controllerClass->getNamespaceName(), $this->namespace)) {
                continue;
            }
            if (isset($seen[$controllerClass->getName()])) {
                continue;
            }
            $seen[$controllerClass->getName()] = true;
            $prefix = $this->contextUrl;
            $attributes = $controllerClass->getAttributes(RequestMapping::class);
            if (count($attributes) > 0) {
                /** @var RequestMapping $requestMapping */
                $requestMapping = $attributes[0]->newInstance();
                $prefix .= $requestMapping->getMapping()[0];
            }
            if (null === $prefix || '' === $prefix) {
                $this->addMapping($this->routeCollector, $controllerClass);
            } else {
                $self = $this;
                $this->routeCollector->group($prefix, function (RouteCollectorProxyInterface $group) use ($self, $controllerClass): void {
                    $self->addMapping($group, $controllerClass);
                });
            }
        }

        // 标记为已处理
        $this->processed = true;
    }

    /**
     * @param RouteCollectorProxyInterface<ContainerInterface> $routeCollector
     */
    private function addMapping(RouteCollectorProxyInterface $routeCollector, ReflectionClassInterface $controllerClass): void
    {
        // 转换为 ReflectionClass 以访问方法信息
        $reflectionClass = $controllerClass instanceof \ReflectionClass
            ? $controllerClass
            : $controllerClass->toReflectionClass();

        $controller = $this->container->get($reflectionClass->getName());
        if (!is_object($controller)) {
            throw new \InvalidArgumentException(sprintf('Controller %s is not instantiable', $reflectionClass->getName()));
        }
        foreach ($reflectionClass->getMethods() as $reflectionMethod) {
            if (!$reflectionMethod->isPublic() || $reflectionMethod->isStatic()) {
                continue;
            }
            $attributes = $reflectionMethod->getAttributes(RequestMapping::class, \ReflectionAttribute::IS_INSTANCEOF);
            if (count($attributes) > 0) {
                /** @var RequestMapping $requestMapping */
                $requestMapping = $attributes[0]->newInstance();
                /** @var class-string $controllerClass */
                $controllerClass = get_class($controller);
                /** @var array{0: class-string, 1: string} $handler */
                $handler = [$controllerClass, $reflectionMethod->getName()];
                foreach ($requestMapping->getMapping() as $pattern) {
                    $methods = $requestMapping->getMethod();
                    if (count($methods) > 0) {
                        $route = $routeCollector->map($methods, $pattern, $handler);
                    } else {
                        $route = $routeCollector->any($pattern, $handler);
                    }
                    $this->addRouteMiddleware($route, $reflectionMethod);
                    if (Text::isNotEmpty($requestMapping->getName())) {
                        if (count($requestMapping->getMapping()) > 1) {
                            throw new \InvalidArgumentException('Cannot set route name when there multiple routes for method '.$reflectionMethod->getDeclaringClass().'::'.$reflectionMethod->getName());
                        }
                        $route->setName($requestMapping->getName());
                    }
                }
            }
        }
    }

    private function addRouteMiddleware(RouteInterface|RouteGroupInterface $route, \ReflectionMethod $method): void
    {
        /** @var MiddlewareFactory[] $filters */
        $filters = [];
        foreach ($method->getAttributes(MiddlewareFactory::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $attr = $attribute->newInstance();
            $filters[get_class($attr)] = $attr;
        }
        foreach ($method->getDeclaringClass()->getAttributes(MiddlewareFactory::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $attr = $attribute->newInstance();
            if (!isset($filters[get_class($attr)])) {
                $filters[get_class($attr)] = $attr;
            }
        }
        if (!empty($filters)) {
            usort($filters, static function (MiddlewareFactory $a, MiddlewareFactory $b): int {
                return $a->getPriority() - $b->getPriority();
            });
            // Slim 的路由中间件栈是后进先出：后 add 的先执行。
            // 与 WebConfiguration 处理全局中间件一致，反转后压栈，保证 priority 数值小的先执行
            // （见 MiddlewareFactory::getPriority() 的约定 "the smaller one run first"）。
            foreach (array_reverse($filters) as $filter) {
                $route->add($filter->create($this->container));
            }
        }
    }
}
