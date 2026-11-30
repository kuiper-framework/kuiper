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
use kuiper\web\attribute\LoginOnly;
use kuiper\web\attribute\RateLimit;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\AttributeProcessor;
use kuiper\web\ControllerInvocationStrategy;
use kuiper\web\controller\AbstractController;
use kuiper\web\middleware\AbstractMiddlewareFactory;
use kuiper\web\ratelimit\RateLimiterInterface;
use kuiper\web\ratelimit\RateLimitInfo;
use kuiper\web\security\GenericUserIdentity;
use kuiper\web\security\SecurityContext;
use kuiper\web\session\EphemeralSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 路由级中间件：属性 → AttributeProcessor → 路由中间件栈.
 *
 * 覆盖方法级 / 类级中间件挂载、同类型覆盖、优先级排序，以及框架自带的
 * #[RateLimit] / #[LoginOnly] 中间件的实际行为。
 */
class RouteMiddlewareAttachmentTest extends TestCase
{
    protected function setUp(): void
    {
        ComponentCollection::clear();
        RouteMiddlewareRecorder::reset();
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
    private function createApp(
        string $controllerClass,
        ?RateLimiterInterface $limiter = null,
        bool $authenticated = false,
    ): App {
        ComponentCollection::clear();
        ComponentCollection::register(new ComponentEntity(new Controller(), $this->createClassMetadata($controllerClass)));

        $container = new Container();
        $container->set($controllerClass, new $controllerClass());
        if (null !== $limiter) {
            $container->set(RateLimiterInterface::class, $limiter);
        }

        $app = AppFactory::create(new ResponseFactory(), $container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);
        // 注入会话，LoginOnly 中间件依赖 SecurityContext::SESSION
        $app->add(new RouteMiddlewareTestSessionMiddleware($authenticated));

        (new AttributeProcessor($container, $app))->process();

        return $app;
    }

    private function dispatch(App $app, string $method, string $uri): ResponseInterface
    {
        return $app->handle((new ServerRequestFactory())->createServerRequest($method, $uri));
    }

    public function testMethodLevelMiddlewareIsAttachedToItsRouteOnly(): void
    {
        $app = $this->createApp(RouteMiddlewareController::class);

        $this->dispatch($app, 'GET', '/api/guarded');
        $this->assertSame(['method-level'], RouteMiddlewareRecorder::trace());

        // 未标注中间件的路由不应触发
        $this->dispatch($app, 'GET', '/api/plain');
        $this->assertSame(['method-level'], RouteMiddlewareRecorder::trace());
    }

    public function testClassLevelMiddlewareIsAttachedToEveryRouteOfTheClass(): void
    {
        $app = $this->createApp(RouteMiddlewareClassLevelController::class);

        $this->dispatch($app, 'GET', '/api/class-level/one');
        $this->dispatch($app, 'GET', '/api/class-level/two');

        $this->assertSame(['class-level', 'class-level'], RouteMiddlewareRecorder::trace());
    }

    public function testMethodLevelMiddlewareOverridesClassLevelOneOfTheSameType(): void
    {
        $app = $this->createApp(RouteMiddlewareOverrideController::class);

        $this->dispatch($app, 'GET', '/api/override/override');

        // 方法级与类级是同一个工厂类，只应保留方法级那一个
        $this->assertSame(['method-level'], RouteMiddlewareRecorder::trace());
    }

    public function testMiddlewareWithLargerPriorityNumberRunsFirst(): void
    {
        $app = $this->createApp(RouteMiddlewarePriorityController::class);

        $this->dispatch($app, 'GET', '/api/priority/priority');

        // AttributeProcessor 按 priority 升序挂载，而 Slim 的路由中间件栈是后进先出，
        // 因此 priority 数值更大的中间件实际先执行（与 MiddlewareFactory 注释里
        // "the smaller one run first" 的描述相反，此处固定当前实际行为）。
        $this->assertSame(['high(20)', 'low(10)'], RouteMiddlewareRecorder::trace());
    }

    public function testRateLimitMiddlewareAddsRateLimitHeaders(): void
    {
        $app = $this->createApp(RouteRateLimitController::class, new RouteMiddlewareFakeLimiter());

        $response = $this->dispatch($app, 'GET', '/api/rate-limited');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('100', $response->getHeaderLine('X-RateLimit-Limit'));
        $this->assertSame('99', $response->getHeaderLine('X-RateLimit-Remaining'));
        $this->assertSame('60', $response->getHeaderLine('X-RateLimit-Reset'));
    }

    public function testRateLimitExceededIsRejectedWith429(): void
    {
        $app = $this->createApp(RouteRateLimitController::class, new RouteMiddlewareFakeLimiter(false));

        $response = $this->dispatch($app, 'GET', '/api/rate-limited');

        $this->assertSame(429, $response->getStatusCode());
    }

    public function testLoginOnlyRejectsGuest(): void
    {
        $app = $this->createApp(RouteLoginOnlyController::class);

        $response = $this->dispatch($app, 'GET', '/api/login-only');

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testLoginOnlyAllowsAuthenticatedUser(): void
    {
        $app = $this->createApp(RouteLoginOnlyController::class, null, true);

        $response = $this->dispatch($app, 'GET', '/api/login-only');

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testLoginOnlyDoesNotAffectOtherRoutes(): void
    {
        $app = $this->createApp(RouteLoginOnlyController::class);

        $response = $this->dispatch($app, 'GET', '/api/open');

        $this->assertSame(200, $response->getStatusCode());
    }
}

/**
 * 记录中间件执行顺序.
 */
final class RouteMiddlewareRecorder
{
    /**
     * @var string[]
     */
    private static array $trace = [];

    public static function record(string $label): void
    {
        self::$trace[] = $label;
    }

    /**
     * @return string[]
     */
    public static function trace(): array
    {
        return self::$trace;
    }

    public static function reset(): void
    {
        self::$trace = [];
    }
}

abstract class RouteMiddlewareRecorderFactory extends AbstractMiddlewareFactory
{
    public function create(ContainerInterface $container): MiddlewareInterface
    {
        return new RouteMiddlewareRecorderMiddleware($this->label());
    }

    abstract protected function label(): string;
}

final class RouteMiddlewareRecorderMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $label)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        RouteMiddlewareRecorder::record($this->label);

        return $handler->handle($request);
    }
}

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RouteMethodMiddleware extends RouteMiddlewareRecorderFactory
{
    public function __construct(int $priority = 1024)
    {
        parent::__construct($priority);
    }

    protected function label(): string
    {
        return 'method-level';
    }
}

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RouteClassMiddleware extends RouteMiddlewareRecorderFactory
{
    public function __construct(int $priority = 1024)
    {
        parent::__construct($priority);
    }

    protected function label(): string
    {
        return 'class-level';
    }
}

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RouteLowPriorityMiddleware extends RouteMiddlewareRecorderFactory
{
    public function __construct(int $priority = 10)
    {
        parent::__construct($priority);
    }

    protected function label(): string
    {
        return 'low(10)';
    }
}

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RouteHighPriorityMiddleware extends RouteMiddlewareRecorderFactory
{
    public function __construct(int $priority = 20)
    {
        parent::__construct($priority);
    }

    protected function label(): string
    {
        return 'high(20)';
    }
}

final class RouteMiddlewareFakeLimiter implements RateLimiterInterface
{
    public function __construct(
        private readonly bool $allowed = true,
        private readonly int $limit = 100,
        private readonly int $remaining = 99,
        private readonly int $reset = 60,
    ) {
    }

    public function limit(ServerRequestInterface $request): RateLimitInfo
    {
        return new RateLimitInfo($this->allowed, $this->limit, $this->remaining, $this->reset);
    }
}

final class RouteMiddlewareTestSessionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly bool $authenticated)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $request = $request->withAttribute(SecurityContext::SESSION, new EphemeralSession());
        if ($this->authenticated) {
            $request = SecurityContext::setIdentity(new GenericUserIdentity(['username' => 'tester']), $request);
        }

        return $handler->handle($request);
    }
}

#[Controller]
#[RequestMapping('/api')]
class RouteMiddlewareController extends AbstractController
{
    #[GetMapping('/guarded')]
    #[RouteMethodMiddleware]
    public function guarded(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/plain')]
    public function plain(): ResponseInterface
    {
        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api/class-level')]
#[RouteClassMiddleware]
class RouteMiddlewareClassLevelController extends AbstractController
{
    #[GetMapping('/one')]
    public function one(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/two')]
    public function two(): ResponseInterface
    {
        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api/override')]
#[RouteMethodMiddleware]
class RouteMiddlewareOverrideController extends AbstractController
{
    #[GetMapping('/override')]
    #[RouteMethodMiddleware]
    public function override(): ResponseInterface
    {
        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api/priority')]
class RouteMiddlewarePriorityController extends AbstractController
{
    #[GetMapping('/priority')]
    #[RouteLowPriorityMiddleware]
    #[RouteHighPriorityMiddleware]
    public function priority(): ResponseInterface
    {
        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RouteRateLimitController extends AbstractController
{
    #[GetMapping('/rate-limited')]
    #[RateLimit]
    public function rateLimited(): ResponseInterface
    {
        return $this->getResponse();
    }
}

#[Controller]
#[RequestMapping('/api')]
class RouteLoginOnlyController extends AbstractController
{
    #[GetMapping('/login-only')]
    #[LoginOnly]
    public function loginOnly(): ResponseInterface
    {
        return $this->getResponse();
    }

    #[GetMapping('/open')]
    public function open(): ResponseInterface
    {
        return $this->getResponse();
    }
}
