<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\di\BeanAwareInjection;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\server\DefaultRpcServerResponseFactory;
use kuiper\rpc\server\middleware\AccessLog;
use kuiper\rpc\server\middleware\AuthenticationMiddleware;
use kuiper\rpc\server\middleware\Error;
use kuiper\rpc\server\middleware\RateLimitMiddleware;
use kuiper\rpc\server\middleware\SensitiveDataMaskingMiddleware;
use kuiper\rpc\server\RpcServerResponseFactoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 服务端中间件必须能被 DI 容器自动装配，
 * 这样 application.rpc.server.middleware 里直接写类名即可生效.
 */
class MiddlewareContainerTest extends TestCase
{
    public function testMiddlewaresAreResolvableByContainer(): void
    {
        $container = $this->createContainer();

        foreach ([
            AccessLog::class,
            AuthenticationMiddleware::class,
            Error::class,
            RateLimitMiddleware::class,
            SensitiveDataMaskingMiddleware::class,
        ] as $class) {
            $middleware = $container->get($class);
            $this->assertInstanceOf(MiddlewareInterface::class, $middleware, $class.' 应当是可装配的服务端中间件');
        }
    }

    public function testLoggerIsInjectedIntoMiddlewares(): void
    {
        $container = $this->createContainer();

        foreach ([
            AccessLog::class,
            AuthenticationMiddleware::class,
            RateLimitMiddleware::class,
            SensitiveDataMaskingMiddleware::class,
        ] as $class) {
            /** @var LoggerAwareInterface $middleware */
            $middleware = $container->get($class);
            $this->assertInstanceOf(LoggerAwareInterface::class, $middleware);

            $property = new \ReflectionProperty($middleware, 'logger');
            $property->setAccessible(true);
            $this->assertInstanceOf(LoggerInterface::class, $property->getValue($middleware), $class.' 应当被注入 logger');
        }
    }

    private function createContainer(): \Psr\Container\ContainerInterface
    {
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->addBeanAwareInjection(BeanAwareInjection::create(LoggerAwareInterface::class));
        $builder->addDefinitions([
            LoggerInterface::class => \DI\create(NullLogger::class),
            RpcServerResponseFactoryInterface::class => \DI\create(DefaultRpcServerResponseFactory::class),
        ]);

        return $builder->build();
    }
}
