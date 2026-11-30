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

namespace kuiper\web\tests\routing;

use DI\Container;
use kuiper\di\Component as ComponentEntity;
use kuiper\di\ComponentCollection;
use kuiper\reflection\analysis\AttributeMetadata;
use kuiper\reflection\analysis\ClassMetadata;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\AttributeProcessor;
use kuiper\web\ControllerInvocationStrategy;
use kuiper\web\controller\AbstractController;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 控制器继承时的类级 #[RequestMapping] 前缀行为.
 *
 * PHP 属性不会随类继承，父类上的类级前缀不会被子类继承；子类只拿到父类
 * 方法上的方法级映射（路径为方法自身声明的路径，不带父类前缀）。
 * 这里把该已知行为固定下来。
 */
class ControllerPrefixInheritanceTest extends TestCase
{
    protected function setUp(): void
    {
        ComponentCollection::clear();
    }

    private function createClassMetadata(string $className): ClassMetadata
    {
        $reflection = new \ReflectionClass($className);
        $classAttributes = [];
        foreach ($reflection->getAttributes(RequestMapping::class) as $attribute) {
            /** @var array{0: string|string[]} $arguments */
            $arguments = $attribute->getArguments();
            $classAttributes[] = new AttributeMetadata(RequestMapping::class, [
                ['type' => is_array($arguments[0] ?? null) ? 'array' : 'scalar', 'value' => $arguments[0] ?? null],
            ]);
        }

        return new ClassMetadata(
            $reflection->getName(),
            $reflection->getNamespaceName(),
            $reflection->getFileName() ?: __FILE__,
            'class',
            $reflection->getParentClass()?->getName(),
            $reflection->getInterfaceNames(),
            $reflection->getTraitNames(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            $reflection->isReadOnly(),
            $classAttributes
        );
    }

    /**
     * @param class-string ...$controllerClasses
     */
    private function createApp(string ...$controllerClasses): App
    {
        ComponentCollection::clear();

        $container = new Container();
        foreach ($controllerClasses as $controllerClass) {
            ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata($controllerClass)));
            $container->set($controllerClass, new $controllerClass());
        }

        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        (new AttributeProcessor($container, $app))->process();

        return $app;
    }

    /**
     * @return string[]
     */
    private function patterns(App $app): array
    {
        return array_values(array_unique(array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        )));
    }

    private function dispatch(App $app, string $method, string $uri): ResponseInterface
    {
        return $app->handle((new ServerRequestFactory())->createServerRequest($method, $uri));
    }

    public function testParentClassPrefixIsAppliedToParentRoutes(): void
    {
        $app = $this->createApp(RoutePrefixParentController::class);

        $this->assertSame(['/api/items'], $this->patterns($app));
    }

    public function testSubclassDoesNotInheritParentClassPrefix(): void
    {
        $app = $this->createApp(RoutePrefixChildController::class);

        // 父类的 '/api' 前缀不会被子类继承
        $this->assertSame(['/own', '/items'], $this->patterns($app));
    }

    public function testSubclassInheritsParentMethodMappingWithoutParentPrefix(): void
    {
        $app = $this->createApp(RoutePrefixChildController::class);

        $this->assertNotContains('/api/items', $this->patterns($app));
        $this->assertContains('/items', $this->patterns($app));
    }

    public function testInheritedMethodIsDispatchedOnTheSubclassInstance(): void
    {
        $app = $this->createApp(RoutePrefixChildController::class);

        $response = $this->dispatch($app, 'GET', '/items');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['source' => 'parent'], json_decode((string) $response->getBody(), true));
    }

    public function testSubclassWithOwnPrefixUsesItsOwnPrefix(): void
    {
        $app = $this->createApp(RoutePrefixOwnChildController::class);

        // 子类自己的前缀会同时作用于继承来的父类方法
        $this->assertSame(['/own-prefix/own', '/own-prefix/items'], $this->patterns($app));
    }

    public function testParentAndSubclassRegisteredTogetherKeepDistinctPaths(): void
    {
        $app = $this->createApp(RoutePrefixParentController::class, RoutePrefixChildController::class);

        $this->assertContains('/api/items', $this->patterns($app));
        $this->assertContains('/items', $this->patterns($app));
        $this->assertContains('/own', $this->patterns($app));
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutePrefixParentController extends AbstractController
{
    #[GetMapping('/items')]
    public function items(): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode(['source' => 'parent']));

        return $response;
    }
}

#[Controller]
class RoutePrefixChildController extends RoutePrefixParentController
{
    #[GetMapping('/own')]
    public function own(): ResponseInterface
    {
        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/own-prefix')]
class RoutePrefixOwnChildController extends RoutePrefixParentController
{
    #[GetMapping('/own')]
    public function own(): ResponseInterface
    {
        return $this->getResponse();
    }
}
