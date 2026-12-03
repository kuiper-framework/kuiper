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

namespace kuiper\runtime\tests;

use kuiper\runtime\fixtures\RpcWebSharedContainerConfiguration;
use kuiper\runtime\fixtures\TempProject;
use kuiper\runtime\fixtures\WebOnlyContainerConfiguration;
use kuiper\runtime\MappedRequestHandler;
use kuiper\runtime\Runtime;
use kuiper\runtime\SwooleHttpRunner;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * SERVER_MODE=swoole 下 worker 重建（onWorkerStart 的 applicationFactory 闭包）.
 *
 * 缺陷回归：入口是 MappedRequestHandler 的 web+rpc 共存应用，worker 重建
 * 优先取了容器里的 RequestHandlerInterface（web handler bean 名），绕过
 * MappedRequestHandler 导致 POST /rpc 全部 404。
 */
class RuntimeSwooleWorkerRebuildTest extends TestCase
{
    private TempProject $project;

    /**
     * @var array<string, string|false>
     */
    private array $savedServerMode = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServerMode = [
            'SERVER_MODE' => $_SERVER['SERVER_MODE'] ?? $_ENV['SERVER_MODE'] ?? false,
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->savedServerMode as $name => $value) {
            if (false === $value) {
                unset($_SERVER[$name], $_ENV[$name]);
            } else {
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
        putenv('SERVER_MODE');
        if (isset($this->project)) {
            $this->project->cleanup();
        }
        parent::tearDown();
    }

    /**
     * web+rpc 共存（入口 = MappedRequestHandler）：worker 重建必须保留入口分发器，
     * POST /rpc 命中 RPC 分支，其余请求仍落到 web handler（fallback 不回归）.
     */
    public function testSwooleWorkerRebuildKeepsTheMappedRequestHandlerEntrypoint(): void
    {
        $runtime = $this->createSwooleRuntime(RpcWebSharedContainerConfiguration::class);

        // 模拟 public/index.php：入口闭包从主容器取 MappedRequestHandler
        $application = $runtime->getContainer()->get(MappedRequestHandler::class);
        $runner = $runtime->getRunner($application);
        $this->assertInstanceOf(SwooleHttpRunner::class, $runner);

        [$handler] = $this->rebuildWorkerHandler($runner);

        $psr17 = new Psr17Factory();

        $rpcResponse = $handler->handle($psr17->createServerRequest('POST', 'http://localhost/rpc'));
        $this->assertSame(200, $rpcResponse->getStatusCode(), 'POST /rpc 必须命中 RPC 分支而不是落到 web handler 404');
        $this->assertSame('rpc', $rpcResponse->getHeaderLine('X-Stub-Handler'));

        $webResponse = $handler->handle($psr17->createServerRequest('POST', 'http://localhost/api/users'));
        $this->assertSame(404, $webResponse->getStatusCode(), '非 RPC 路径仍然由 web handler 兜底');
        $this->assertSame('web', $webResponse->getHeaderLine('X-Stub-Handler'));
    }

    /**
     * 纯 web 应用（没有 rpc 入口 bean）：worker 重建行为不变，仍取 RequestHandlerInterface.
     */
    public function testSwooleWorkerRebuildStillResolvesTheWebHandlerWithoutRpcEntrypoint(): void
    {
        $runtime = $this->createSwooleRuntime(WebOnlyContainerConfiguration::class);

        $application = $runtime->getContainer()->get(RequestHandlerInterface::class);
        $this->assertInstanceOf(RequestHandlerInterface::class, $application);
        $runner = $runtime->getRunner($application);
        $this->assertInstanceOf(SwooleHttpRunner::class, $runner);

        [$handler] = $this->rebuildWorkerHandler($runner);

        $psr17 = new Psr17Factory();
        $response = $handler->handle($psr17->createServerRequest('GET', 'http://localhost/'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('web', $response->getHeaderLine('X-Stub-Handler'), '纯 web 应用重建后仍是 web handler');
    }

    private function createSwooleRuntime(string $configurationClass): Runtime
    {
        $this->project = TempProject::create([
            'extra' => ['kuiper' => ['configuration' => [$configurationClass]]],
        ]);
        $_SERVER['SERVER_MODE'] = $_ENV['SERVER_MODE'] = 'swoole';

        return $this->project->runtime();
    }

    /**
     * 执行 SwooleHttpRunner 的 applicationFactory 闭包（即 onWorkerStart 里的重建）.
     *
     * @return array{0: RequestHandlerInterface, 1: mixed, 2: mixed}
     */
    private function rebuildWorkerHandler(SwooleHttpRunner $runner): array
    {
        $property = new \ReflectionProperty(SwooleHttpRunner::class, 'applicationFactory');
        /** @var \Closure(): array{0: RequestHandlerInterface, 1: mixed, 2: mixed} $factory */
        $factory = $property->getValue($runner);

        return $factory();
    }
}
