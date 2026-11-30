<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use DI\Container;
use kuiper\di\Component as ComponentEntity;
use kuiper\di\ComponentCollection;
use kuiper\reflection\analysis\AttributeMetadata;
use kuiper\reflection\analysis\ClassMetadata;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\AttributeProcessor;
use kuiper\web\ControllerInvocationStrategy;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * 构建真实的 Slim App：Controller 属性 → AttributeProcessor → 路由注册 → dispatch.
 */
trait CreatesWebApp
{
    /**
     * 预先构造的控制器实例（可选，未提供的类直接 new）.
     *
     * @var array<class-string, object>
     */
    protected array $controllerInstances = [];

    /**
     * @param class-string ...$controllerClasses
     */
    protected function createApp(string ...$controllerClasses): App
    {
        $container = new Container();
        ComponentCollection::clear();

        foreach ($controllerClasses as $controllerClass) {
            $reflection = new \ReflectionClass($controllerClass);
            $classAttributes = [];
            foreach ($reflection->getAttributes(RequestMapping::class) as $attribute) {
                $arguments = $attribute->getArguments();
                $prefix = $arguments[0] ?? null;
                $classAttributes[] = new AttributeMetadata(
                    RequestMapping::class,
                    [['type' => is_array($prefix) ? 'array' : 'scalar', 'value' => $prefix]]
                );
            }
            $metadata = new ClassMetadata(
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
            ComponentCollection::register(new ComponentEntity(new Controller(), $metadata));
            $container->set(
                $controllerClass,
                $this->controllerInstances[$controllerClass] ?? new $controllerClass()
            );
        }

        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        $processor = new AttributeProcessor($container, $app);
        $processor->process();

        return $app;
    }

    protected function dispatch(App $app, string $method, string $uri, array $jsonBody = [], array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ([] !== $jsonBody) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream((string) json_encode($jsonBody)));
        }

        return $app->handle($request);
    }

    /**
     * 从响应中解析 JSON.
     */
    protected function decode(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }
}
