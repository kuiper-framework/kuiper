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

use DI\Container;
use kuiper\di\Component as ComponentEntity;
use kuiper\di\ComponentCollection;
use kuiper\reflection\analysis\AttributeMetadata;
use kuiper\reflection\analysis\ClassMetadata;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 真实 Slim App 路由全链路：Controller 属性 → AttributeProcessor 注册路由 →
 * Slim 路由匹配 → ControllerInvocationStrategy 调用 → 响应返回.
 */
class SlimRoutingIntegrationTest extends \PHPUnit\Framework\TestCase
{
    private AttributeProcessor $processor;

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
    private function createApp(string $controllerClass, object $controller): App
    {
        ComponentCollection::clear();
        ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata($controllerClass)));

        $container = new Container();
        $container->set($controllerClass, $controller);

        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());
        // 与 WebConfiguration 一致：路由中间件 + 错误中间件（否则 404/405/异常会直接抛出）
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        $this->processor = new AttributeProcessor($container, $app);
        $this->processor->process();

        return $app;
    }

    private function dispatch(App $app, string $method, string $uri): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri);

        return $app->handle($request);
    }

    public function testGetRouteDispatchedWithPathParameter(): void
    {
        $app = $this->createApp(SlimRoutingFixtureController::class, new SlimRoutingFixtureController());

        $response = $this->dispatch($app, 'GET', '/api/users/42');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['id' => '42'], json_decode((string) $response->getBody(), true));
    }

    public function testPostRouteDispatched(): void
    {
        $app = $this->createApp(SlimRoutingFixtureController::class, new SlimRoutingFixtureController());

        $response = $this->dispatch($app, 'POST', '/api/users');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['created' => true], json_decode((string) $response->getBody(), true));
    }

    public function testMethodNotAllowedForWrongVerb(): void
    {
        $app = $this->createApp(SlimRoutingFixtureController::class, new SlimRoutingFixtureController());

        $response = $this->dispatch($app, 'DELETE', '/api/users/42');

        $this->assertSame(405, $response->getStatusCode());
    }

    public function testUnknownPathReturnsNotFound(): void
    {
        $app = $this->createApp(SlimRoutingFixtureController::class, new SlimRoutingFixtureController());

        $response = $this->dispatch($app, 'GET', '/api/unknown');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testControllerExceptionBecomesErrorResponse(): void
    {
        $app = $this->createApp(SlimRoutingFixtureController::class, new SlimRoutingFixtureController());

        $response = $this->dispatch($app, 'GET', '/api/boom');

        // 未注册错误处理器时由 Slim 默认处理器接管，状态码 500
        $this->assertSame(500, $response->getStatusCode());
    }

    public function testRouteIsOnlyRegisteredOnce(): void
    {
        $app = $this->createApp(SlimRoutingFixtureController::class, new SlimRoutingFixtureController());

        // process() 幂等：同一实例再次处理不会重复注册路由
        $this->processor->process();

        $routes = $app->getRouteCollector()->getRoutes();
        $patterns = array_values(array_map(static fn ($route) => $route->getPattern(), $routes));
        $this->assertSame($patterns, array_unique($patterns));
    }
}

#[Controller]
#[RequestMapping('/api')]
class SlimRoutingFixtureController extends AbstractController
{
    #[GetMapping('/users/{id}')]
    public function show(string $id): ResponseInterface
    {
        $this->getResponse()->getBody()->write((string) json_encode(['id' => $id]));

        return $this->getResponse();
    }

    #[PostMapping('/users')]
    public function create(): ResponseInterface
    {
        $response = $this->getResponse()->withStatus(201);
        $response->getBody()->write((string) json_encode(['created' => true]));

        return $response;
    }

    #[GetMapping('/boom')]
    public function boom(): ResponseInterface
    {
        throw new \RuntimeException('controller failure');
    }
}
