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
use GuzzleHttp\Psr7\Uri;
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

/**
 * 命名路由的反查能力：urlFor() / fullUrlFor().
 */
class RouteNameUrlLookupTest extends TestCase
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

    private function createApp(string $controllerClass): App
    {
        ComponentCollection::clear();
        ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata($controllerClass)));

        $container = new Container();
        $container->set($controllerClass, new $controllerClass());

        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        (new AttributeProcessor($container, $app))->process();

        return $app;
    }

    public function testUrlForReturnsPathOfNamedRoute(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->assertSame('/api/items', $parser->urlFor('items.index'));
    }

    public function testUrlForSubstitutesPathParameters(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->assertSame('/api/items/42', $parser->urlFor('items.show', ['id' => 42]));
    }

    public function testUrlForAppendsQueryParameters(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->assertSame(
            '/api/items?page=2&size=10',
            $parser->urlFor('items.index', [], ['page' => 2, 'size' => 10])
        );
    }

    public function testUrlForMissingPathParameterIsRejected(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing data for URL segment');

        $parser->urlFor('items.show');
    }

    public function testFullUrlForIncludesSchemeAndAuthority(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->assertSame(
            'https://api.example.com/api/items/7',
            $parser->fullUrlFor(new Uri('https://api.example.com/base'), 'items.show', ['id' => 7])
        );
    }

    public function testUrlForIncludesConfiguredBasePath(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $app->getRouteCollector()->setBasePath('/gateway');
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->assertSame('/gateway/api/items', $parser->urlFor('items.index'));
    }

    public function testUrlForUnknownRouteNameIsRejected(): void
    {
        $app = $this->createApp(RouteNameLookupController::class);
        $parser = $app->getRouteCollector()->getRouteParser();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Named route does not exist for name: missing.route');

        $parser->urlFor('missing.route');
    }
}

#[Controller]
#[RequestMapping('/api')]
class RouteNameLookupController extends AbstractController
{
    #[GetMapping('/items', name: 'items.index')]
    public function index(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/items/{id}', name: 'items.show')]
    public function show(string $id): ResponseInterface
    {
        return $this->getResponse();
    }
}
