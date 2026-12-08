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

        // 先收集并校验全部路由定义，此时不注册任何路由。
        // 这样校验失败（例如同一个方法映射到多个路径却又设置了路由名）时不会残留半截路由，
        // 也不会因为异常中断而让 processed 标记丢失导致重复注册。
        $plans = $this->collectRoutePlans();

        // 标记为已处理：即使下面注册过程出错，再次调用 process() 也不会重复注册路由
        $this->processed = true;

        foreach ($plans as $plan) {
            $this->registerRoutes($plan);
        }
    }

    /**
     * 收集所有控制器的路由定义并做校验.
     *
     * @return list<array{prefix: string|null, routes: list<array{pattern: string, methods: array<string>, handler: array{0: class-string, 1: string}, name: string|null, middleware: list<MiddlewareFactory>}>}>
     */
    private function collectRoutePlans(): array
    {
        $plans = [];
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
            $plans[] = [
                'prefix' => (null === $prefix || '' === $prefix) ? null : $prefix,
                'routes' => $this->collectControllerRoutes($controllerClass),
            ];
        }

        return $plans;
    }

    /**
     * 收集单个控制器的路由定义.
     *
     * @return list<array{pattern: string, methods: array<string>, handler: array{0: class-string, 1: string}, name: string|null, middleware: list<MiddlewareFactory>}>
     */
    private function collectControllerRoutes(ReflectionClassInterface $controllerClass): array
    {
        // 转换为 ReflectionClass 以访问方法信息
        $reflectionClass = $controllerClass instanceof \ReflectionClass
            ? $controllerClass
            : $controllerClass->toReflectionClass();

        $controller = $this->container->get($reflectionClass->getName());
        if (!is_object($controller)) {
            throw new \InvalidArgumentException(sprintf('Controller %s is not instantiable', $reflectionClass->getName()));
        }
        /** @var class-string $handlerClass */
        $handlerClass = get_class($controller);
        $routes = [];
        foreach ($reflectionClass->getMethods() as $reflectionMethod) {
            if (!$reflectionMethod->isPublic() || $reflectionMethod->isStatic()) {
                continue;
            }
            $attributes = $reflectionMethod->getAttributes(RequestMapping::class, \ReflectionAttribute::IS_INSTANCEOF);
            if (0 === count($attributes)) {
                continue;
            }
            /** @var RequestMapping $requestMapping */
            $requestMapping = $attributes[0]->newInstance();
            $mappings = $requestMapping->getMapping();
            $name = $requestMapping->getName();
            if (Text::isNotEmpty($name) && count($mappings) > 1) {
                // 一个方法映射到多个路径时不能设置路由名，在注册任何路由之前就报错
                throw new \InvalidArgumentException('Cannot set route name when there multiple routes for method '.$reflectionMethod->getDeclaringClass()->getName().'::'.$reflectionMethod->getName());
            }
            /** @var array{0: class-string, 1: string} $handler */
            $handler = [$handlerClass, $reflectionMethod->getName()];
            $middleware = $this->collectRouteMiddleware($reflectionMethod, $reflectionClass);
            foreach ($mappings as $pattern) {
                $routes[] = [
                    'pattern' => $pattern,
                    'methods' => $requestMapping->getMethod(),
                    'handler' => $handler,
                    'name' => Text::isNotEmpty($name) ? $name : null,
                    'middleware' => $middleware,
                ];
            }
        }

        return $routes;
    }

    /**
     * 收集路由的中间件工厂.
     *
     * 收集顺序：方法级 > 控制器自身类级 > 方法声明类类级（同类型 attribute
     * 方法级覆盖类级）。控制器自身的类级中间件对继承来的方法同样生效
     * （与类级前缀的取法保持一致），而方法声明类的类级中间件继续保留，
     * 避免继承关系上的中间件丢失。
     *
     * 执行顺序（恢复 v0.8 语义，见 TODO #45）：
     * - priority 数值小的先执行（`MiddlewareFactory::getPriority()` 约定）；
     * - 同 priority 时类级中间件先于方法级执行。典型场景：类级 `#[Jwt]` 先于
     *   方法级 `#[PreAuthorize]` 执行，后者依赖前者设置的 SecurityContext 身份；
     *   v0.9 早期实现反转后把方法级排到了前面，导致 JWT 校验永不运行、一律 401。
     *
     * 返回值是压栈顺序：Slim 的路由中间件栈后进先出，所以按执行顺序逆序返回，
     * 使最后 add 的（priority 最小、且同 priority 的类级）最先执行。
     *
     * @param \ReflectionClass<object> $controllerClass
     *
     * @return list<MiddlewareFactory>
     */
    private function collectRouteMiddleware(\ReflectionMethod $method, \ReflectionClass $controllerClass): array
    {
        // entries: attribute 类名 => [level, factory]，level 0 为类级、1 为方法级。
        // 同 priority 时 level 小的排在执行顺序前面，即类级先执行。
        /** @var array<string, array{0: int, 1: MiddlewareFactory}> $entries */
        $entries = [];
        foreach ($method->getAttributes(MiddlewareFactory::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $attr = $attribute->newInstance();
            $entries[get_class($attr)] = [1, $attr];
        }
        foreach ([$controllerClass, $method->getDeclaringClass()] as $class) {
            foreach ($class->getAttributes(MiddlewareFactory::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $attr = $attribute->newInstance();
                if (!isset($entries[get_class($attr)])) {
                    $entries[get_class($attr)] = [0, $attr];
                }
            }
        }
        if (empty($entries)) {
            return [];
        }
        $sorted = array_values($entries);
        usort($sorted, static function (array $a, array $b): int {
            $order = $a[1]->getPriority() <=> $b[1]->getPriority();

            return 0 !== $order ? $order : $a[0] <=> $b[0];
        });

        // $sorted 为执行顺序；反转后返回即压栈顺序（后 add 的先执行）
        return array_reverse(array_map(static fn (array $entry): MiddlewareFactory => $entry[1], $sorted));
    }

    /**
     * 注册路由.
     *
     * @param array{prefix: string|null, routes: list<array{pattern: string, methods: array<string>, handler: array{0: class-string, 1: string}, name: string|null, middleware: list<MiddlewareFactory>}>} $plan
     */
    private function registerRoutes(array $plan): void
    {
        if (null === $plan['prefix']) {
            $this->addRoutes($this->routeCollector, $plan['routes']);

            return;
        }
        // Slim 的 CallableResolver 会把分组回调重新绑定到容器上，
        // 闭包里的 $this 不是 AttributeProcessor，要自己捕获
        $self = $this;
        $this->routeCollector->group($plan['prefix'], function (RouteCollectorProxyInterface $group) use ($self, $plan): void {
            $self->addRoutes($group, $plan['routes']);
        });
    }

    /**
     * 把路由定义注册到路由收集器.
     *
     * @param RouteCollectorProxyInterface<ContainerInterface>                                                                                                         $routeCollector
     * @param list<array{pattern: string, methods: array<string>, handler: array{0: class-string, 1: string}, name: string|null, middleware: list<MiddlewareFactory>}> $routes
     */
    private function addRoutes(RouteCollectorProxyInterface $routeCollector, array $routes): void
    {
        foreach ($routes as $definition) {
            $methods = $definition['methods'];
            if (count($methods) > 0) {
                $route = $routeCollector->map($methods, $definition['pattern'], $definition['handler']);
            } else {
                $route = $routeCollector->any($definition['pattern'], $definition['handler']);
            }
            foreach ($definition['middleware'] as $filter) {
                $route->add($filter->create($this->container));
            }
            if (null !== $definition['name']) {
                $route->setName($definition['name']);
            }
        }
    }
}
