<?php

declare(strict_types=1);

namespace kuiper\integration\runtime;

use kuiper\runtime\fixtures\TempProject;
use kuiper\runtime\MappedRequestHandler;
use kuiper\runtime\SwooleHttpRunner;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Swoole worker 重建后的入口 handler（web + rpc 共存应用）.
 *
 * 下游实测缺陷：SERVER_MODE=swoole 时 worker 重建优先取容器里的
 * RequestHandlerInterface（WebConfiguration 的 requestHandler bean，占用
 * RequestHandlerInterface::class 这个 bean 名），绕过了入口
 * MappedRequestHandler，导致所有 POST /rpc 返回 404。
 *
 * 这里用真实的 WebConfiguration + RpcServerConfiguration 装配容器，
 * 覆盖真实 bean 布局。
 */
final class SwooleRpcEntrypointTest extends TestCase
{
    private TempProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = TempProject::create([
            'extra' => [
                'kuiper' => [
                    'configuration' => [
                        'kuiper\logger\LoggerConfiguration',
                        'kuiper\web\HttpMessageFactoryConfiguration',
                        'kuiper\web\WebConfiguration',
                        'kuiper\rpc\RpcServerConfiguration',
                    ],
                ],
            ],
        ]);
        mkdir($this->project->dir().'/logs', 0777, true);
        $_SERVER['SERVER_MODE'] = $_ENV['SERVER_MODE'] = 'swoole';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SERVER_MODE'], $_ENV['SERVER_MODE']);
        putenv('SERVER_MODE');
        $this->project->cleanup();
        parent::tearDown();
    }

    public function testWorkerRebuildKeepsTheMappedRequestHandlerEntrypoint(): void
    {
        $runtime = $this->project->runtime();

        // 前置条件：web + rpc 共存时容器里两个 handler bean 同时存在，
        // RequestHandlerInterface 这个名字被 web 的 requestHandler bean 占用
        $container = $runtime->getContainer();
        $this->assertTrue($container->has(RequestHandlerInterface::class));
        $this->assertTrue($container->has(MappedRequestHandler::class));
        $this->assertInstanceOf(\Slim\App::class, $container->get(RequestHandlerInterface::class));

        // 模拟 public/index.php：入口闭包从主容器取 MappedRequestHandler
        $application = $container->get(MappedRequestHandler::class);
        $runner = $runtime->getRunner($application);
        $this->assertInstanceOf(SwooleHttpRunner::class, $runner);

        // onWorkerStart 里的重建
        $property = new \ReflectionProperty(SwooleHttpRunner::class, 'applicationFactory');
        /** @var \Closure(): array{0: RequestHandlerInterface, 1: mixed, 2: mixed} $factory */
        $factory = $property->getValue($runner);
        [$handler] = $factory();

        $this->assertInstanceOf(MappedRequestHandler::class, $handler, 'worker 重建必须保留入口分发器');

        $psr17 = new Psr17Factory();
        $response = $handler->handle($psr17->createServerRequest('POST', 'http://localhost/rpc'));

        $this->assertSame(200, $response->getStatusCode(), 'POST /rpc 必须命中 JSON-RPC 分支，而不是落到 web handler 的 404');
        $this->assertStringContainsString('jsonrpc', (string) $response->getBody());
    }
}
