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
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\OptionsMapping;
use kuiper\web\attribute\PatchMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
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
 * AttributeProcessor 路由注册全链路：控制器属性 → Slim 路由表.
 *
 * 覆盖：HTTP 方法映射、类级前缀分组、多方法 / 任意方法、正则约束、命名路由、
 * 非 public / static 方法跳过、命名空间过滤。
 */
class AttributeProcessorRouteRegistrationTest extends TestCase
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
     * @param class-string $controllerClass
     */
    private function createApp(string $controllerClass, ?string $contextUrl = null, ?string $namespace = null): App
    {
        [$app] = $this->createAppAndProcessor($controllerClass, $contextUrl, $namespace);

        return $app;
    }

    /**
     * @param class-string $controllerClass
     *
     * @return array{0: App, 1: AttributeProcessor}
     */
    private function createAppAndProcessor(string $controllerClass, ?string $contextUrl = null, ?string $namespace = null): array
    {
        ComponentCollection::clear();
        ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata($controllerClass)));

        $container = new Container();
        $container->set($controllerClass, new $controllerClass());

        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        $processor = new AttributeProcessor($container, $app, $contextUrl, $namespace);
        $processor->process();

        return [$app, $processor];
    }

    /**
     * 以 "METHOD PATTERN" 为键返回已注册路由.
     *
     * @return array<string, \Slim\Interfaces\RouteInterface>
     */
    private function routeMap(App $app): array
    {
        $map = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $map[$method.' '.$route->getPattern()] = $route;
            }
        }

        return $map;
    }

    private function dispatch(App $app, string $method, string $uri): ResponseInterface
    {
        return $app->handle((new ServerRequestFactory())->createServerRequest($method, $uri));
    }

    public function testVerbAttributesRegisterTheirOwnHttpMethod(): void
    {
        $app = $this->createApp(RoutingVerbController::class);
        $routes = $this->routeMap($app);

        $this->assertArrayHasKey('GET /api/items', $routes);
        $this->assertArrayHasKey('POST /api/items', $routes);
        $this->assertArrayHasKey('PUT /api/items/{id}', $routes);
        $this->assertArrayHasKey('PATCH /api/items/{id}', $routes);
        $this->assertArrayHasKey('DELETE /api/items/{id}', $routes);
        $this->assertArrayHasKey('OPTIONS /api/items', $routes);

        $this->assertSame(['GET'], $routes['GET /api/items']->getMethods());
        $this->assertSame(['POST'], $routes['POST /api/items']->getMethods());
        $this->assertSame(['PUT'], $routes['PUT /api/items/{id}']->getMethods());
        $this->assertSame(['PATCH'], $routes['PATCH /api/items/{id}']->getMethods());
        $this->assertSame(['DELETE'], $routes['DELETE /api/items/{id}']->getMethods());
        $this->assertSame(['OPTIONS'], $routes['OPTIONS /api/items']->getMethods());
    }

    public function testClassLevelRequestMappingPrefixesMethodPaths(): void
    {
        $app = $this->createApp(RoutingVerbController::class);
        $patterns = array_values(array_unique(array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        )));

        $this->assertContains('/api/items', $patterns);
        $this->assertContains('/api/items/{id}', $patterns);
        $this->assertNotContains('/items', $patterns);
    }

    public function testContextUrlIsPrependedToClassPrefix(): void
    {
        $app = $this->createApp(RoutingVerbController::class, '/ctx');

        $patterns = array_values(array_unique(array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        )));

        $this->assertContains('/ctx/api/items', $patterns);
    }

    public function testContextUrlAppliesWhenControllerHasNoClassPrefix(): void
    {
        $app = $this->createApp(RoutingNoPrefixController::class, '/ctx');
        $routes = $this->routeMap($app);

        $this->assertArrayHasKey('GET /ctx/plain', $routes);
    }

    public function testRequestMappingWithMultipleMethodsRegistersEveryVerb(): void
    {
        $app = $this->createApp(RoutingMultiMethodController::class);
        $routes = $this->routeMap($app);

        $this->assertSame(['GET', 'POST'], $routes['GET /api/multi']->getMethods());
        $this->assertSame(['GET', 'POST'], $routes['POST /api/multi']->getMethods());

        $this->assertSame(200, $this->dispatch($app, 'GET', '/api/multi')->getStatusCode());
        $this->assertSame(200, $this->dispatch($app, 'POST', '/api/multi')->getStatusCode());
        // 未声明的方法不命中该路由
        $this->assertSame(405, $this->dispatch($app, 'DELETE', '/api/multi')->getStatusCode());
    }

    public function testRequestMappingWithEmptyMethodAcceptsAnyVerb(): void
    {
        $app = $this->createApp(RoutingAnyMethodController::class);
        $routes = $this->routeMap($app);

        $this->assertSame(
            ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
            $routes['GET /api/any']->getMethods()
        );

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $this->assertSame(
                200,
                $this->dispatch($app, $method, '/api/any')->getStatusCode(),
                $method.' 应命中任意方法路由'
            );
        }
    }

    public function testRequestMappingWithSeveralPathsRegistersOneRoutePerPath(): void
    {
        $app = $this->createApp(RoutingMultiPathController::class);
        $routes = $this->routeMap($app);

        $this->assertArrayHasKey('GET /api/legacy', $routes);
        $this->assertArrayHasKey('GET /api/v1', $routes);

        $this->assertSame(200, $this->dispatch($app, 'GET', '/api/legacy')->getStatusCode());
        $this->assertSame(200, $this->dispatch($app, 'GET', '/api/v1')->getStatusCode());
    }

    public function testSettingRouteNameOnSeveralPathsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set route name when there multiple routes');

        $this->createApp(RoutingNamedMultiPathController::class);
    }

    public function testRouteNameConflictMessageContainsTheDeclaringClassName(): void
    {
        try {
            $this->createApp(RoutingNamedMultiPathController::class);
            $this->fail('应抛出 InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            // 消息里要是类名而不是 ReflectionClass 对象
            $this->assertStringContainsString(
                RoutingNamedMultiPathController::class.'::multi',
                $e->getMessage()
            );
            $this->assertStringNotContainsString('ReflectionClass', $e->getMessage());
        }
    }

    public function testRouteNameConflictDoesNotLeaveAnyRouteRegistered(): void
    {
        ComponentCollection::clear();
        ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata(RoutingNamedMultiPathController::class)));

        $container = new Container();
        $container->set(RoutingNamedMultiPathController::class, new RoutingNamedMultiPathController());

        $app = AppFactory::create(new ResponseFactory(), $container);

        try {
            (new AttributeProcessor($container, $app))->process();
            $this->fail('应抛出 InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // 异常信息由上面的用例断言
        }

        // 校验失败时不能残留半截路由
        $this->assertSame([], $app->getRouteCollector()->getRoutes());
    }

    public function testProcessingTwiceDoesNotRegisterRoutesTwice(): void
    {
        [$app, $processor] = $this->createAppAndProcessor(RoutingVerbController::class);
        $routeCount = count($app->getRouteCollector()->getRoutes());
        $this->assertGreaterThan(0, $routeCount);

        $processor->process();

        $this->assertCount($routeCount, $app->getRouteCollector()->getRoutes());
    }

    public function testNamedRouteIsRegisteredAndCanBeLookedUp(): void
    {
        $app = $this->createApp(RoutingNamedController::class);
        $routes = $this->routeMap($app);

        $this->assertSame('items.index', $routes['GET /api/named']->getName());
        $this->assertSame(
            'items.index',
            $app->getRouteCollector()->getNamedRoute('items.index')->getName()
        );
    }

    public function testRouteWithoutNameHasNoRouteName(): void
    {
        $app = $this->createApp(RoutingVerbController::class);
        $routes = $this->routeMap($app);

        $this->assertNull($routes['GET /api/items']->getName());
    }

    public function testPathParameterRegexConstraintAcceptsMatchingSegment(): void
    {
        $app = $this->createApp(RoutingConstraintController::class);

        $response = $this->dispatch($app, 'GET', '/api/items/42');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['id' => '42'], json_decode((string) $response->getBody(), true));
    }

    public function testPathParameterRegexConstraintRejectsNonMatchingSegment(): void
    {
        $app = $this->createApp(RoutingConstraintController::class);

        $this->assertSame(404, $this->dispatch($app, 'GET', '/api/items/abc')->getStatusCode());
    }

    public function testNonPublicMethodIsNotRegistered(): void
    {
        $app = $this->createApp(RoutingVisibilityController::class);
        $patterns = array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        );

        $this->assertContains('/api/public', $patterns);
        $this->assertNotContains('/api/protected', $patterns);
        $this->assertNotContains('/api/private', $patterns);
    }

    public function testStaticMethodIsNotRegistered(): void
    {
        $app = $this->createApp(RoutingVisibilityController::class);
        $patterns = array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        );

        $this->assertNotContains('/api/static', $patterns);
    }

    public function testMethodWithoutMappingAttributeIsNotRegistered(): void
    {
        $app = $this->createApp(RoutingVisibilityController::class);
        $patterns = array_map(
            static fn ($route) => $route->getPattern(),
            $app->getRouteCollector()->getRoutes()
        );

        $this->assertNotContains('/api/unmapped', $patterns);
    }

    public function testControllerOutsideConfiguredNamespaceIsSkipped(): void
    {
        $app = $this->createApp(RoutingVerbController::class, null, 'kuiper\\web\\tests\\routing\\Other');

        $this->assertSame([], $app->getRouteCollector()->getRoutes());
    }

    public function testControllerInsideConfiguredNamespaceIsRegistered(): void
    {
        $app = $this->createApp(RoutingVerbController::class, null, 'kuiper\\web\\tests\\routing');

        $this->assertNotSame([], $app->getRouteCollector()->getRoutes());
    }

    public function testControllerThatCannotBeInstantiatedIsRejected(): void
    {
        ComponentCollection::clear();
        ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata(RoutingVerbController::class)));

        $container = new Container();
        // 容器里放的不是对象，处理器应明确报错
        $container->set(RoutingVerbController::class, 'not-an-object');

        $app = AppFactory::create(new ResponseFactory(), $container);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not instantiable');

        (new AttributeProcessor($container, $app))->process();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingVerbController extends AbstractController
{
    #[GetMapping('/items')]
    public function index(): ResponseInterface
    {
        return $this->json(['method' => 'GET']);
    }

    #[PostMapping('/items')]
    public function create(): ResponseInterface
    {
        return $this->json(['method' => 'POST']);
    }

    #[PutMapping('/items/{id}')]
    public function update(string $id): ResponseInterface
    {
        return $this->json(['method' => 'PUT', 'id' => $id]);
    }

    #[PatchMapping('/items/{id}')]
    public function patch(string $id): ResponseInterface
    {
        return $this->json(['method' => 'PATCH', 'id' => $id]);
    }

    #[DeleteMapping('/items/{id}')]
    public function delete(string $id): ResponseInterface
    {
        return $this->json(['method' => 'DELETE', 'id' => $id]);
    }

    #[OptionsMapping('/items')]
    public function options(): ResponseInterface
    {
        return $this->json(['method' => 'OPTIONS']);
    }

    private function json(array $data): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode($data));

        return $response;
    }
}

#[Controller]
class RoutingNoPrefixController extends AbstractController
{
    #[GetMapping('/plain')]
    public function plain(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('plain');

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingMultiMethodController extends AbstractController
{
    #[RequestMapping('/multi', method: ['GET', 'POST'])]
    public function multi(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('multi');

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingAnyMethodController extends AbstractController
{
    #[RequestMapping('/any')]
    public function any(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('any');

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingMultiPathController extends AbstractController
{
    #[RequestMapping(['/legacy', '/v1'], method: ['GET'])]
    public function multi(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('multi');

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingNamedMultiPathController extends AbstractController
{
    #[RequestMapping(['/legacy', '/v1'], name: 'multi.name', method: ['GET'])]
    public function multi(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('multi');

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingNamedController extends AbstractController
{
    #[GetMapping('/named', name: 'items.index')]
    public function named(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('named');

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingConstraintController extends AbstractController
{
    #[GetMapping('/items/{id:[0-9]+}')]
    public function show(string $id): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode(['id' => $id]));

        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RoutingVisibilityController extends AbstractController
{
    #[GetMapping('/public')]
    public function publicAction(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/protected')]
    protected function protectedAction(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/private')]
    private function privateAction(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/static')]
    public static function staticAction(): ResponseInterface
    {
        return new \Slim\Psr7\Response();
    }

    public function unmappedAction(): ResponseInterface
    {
        return $this->getResponse();
    }
}
