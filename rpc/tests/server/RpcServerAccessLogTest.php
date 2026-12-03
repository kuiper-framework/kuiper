<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\logger\LoggerConfiguration;
use kuiper\rpc\RpcServerConfiguration;
use kuiper\runtime\MappedRequestHandler;
use kuiper\web\HttpMessageFactoryConfiguration;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * RPC HTTP 请求（POST /rpc）接入 web 访问日志的回归测试.
 *
 * 缺陷背景（0.9.4-RC4 下游冒烟）：swoole 模式下 POST /rpc 的请求不写入
 * access.log，运维侧看不到 RPC 流量——RPC 请求经 MappedRequestHandler 分发后
 * 绕过 Slim 中间件栈（web 的 AccessLog 挂在那里），从未被记录。
 *
 * 修复后：RPC 请求与 web 请求写入同一个 access.log，格式一致，路径
 * （/rpc）天然区分；开关 application.web.access_log_include_rpc 可关闭。
 */
class RpcServerAccessLogTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        ComponentCollection::clear();
        $this->workDir = sys_get_temp_dir().'/kuiper-rpc-access-log-'.bin2hex(random_bytes(6));
        if (!mkdir($this->workDir, 0775, true) && !is_dir($this->workDir)) {
            self::fail('无法创建临时目录：'.$this->workDir);
        }
    }

    protected function tearDown(): void
    {
        ComponentCollection::clear();
        foreach (glob($this->workDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->workDir);
        parent::tearDown();
    }

    public function testRpcRequestIsWrittenToAccessLog(): void
    {
        $handler = $this->createHandler();
        $handler->handle($this->createWebRequest());
        $handler->handle($this->createRpcRequest());

        $log = $this->readAccessLog();

        $this->assertStringContainsString('GET 127.0.0.1:9801/web-path', $log, 'web 请求仍应记录');
        $this->assertStringContainsString('POST 127.0.0.1:9801/rpc', $log, 'RPC 请求应写入 access.log');
    }

    public function testRpcRequestIsNotLoggedWhenSwitchIsOff(): void
    {
        $handler = $this->createHandler(['access_log_include_rpc' => false]);
        $handler->handle($this->createWebRequest());
        $handler->handle($this->createRpcRequest());

        $log = $this->readAccessLog();

        $this->assertStringContainsString('GET 127.0.0.1:9801/web-path', $log, 'web 请求仍应记录');
        $this->assertStringNotContainsString('/rpc', $log, '开关关闭时 RPC 请求不应记录');
    }

    public function testRpcRequestIsNotLoggedWhenAccessLogIsDisabled(): void
    {
        $handler = $this->createHandler(['access_log_enabled' => false]);
        $handler->handle($this->createRpcRequest());

        $this->assertFileDoesNotExist(
            $this->workDir.'/access.log',
            'access_log_enabled=false 时不应产生访问日志文件'
        );
    }

    /**
     * 语义边界：只有真正进入 JSON-RPC 处理的请求才记录。
     *
     * RPC 端点自身拒绝的请求（方法不对、路径不在 paths 内）由 RPC 应用直接
     * 返回 404/405，未进入 JSON-RPC 处理，不产生访问日志行。
     */
    public function testRpcEndpointRejectionsAreNotLogged(): void
    {
        $handler = $this->createHandler([], ['paths' => ['/rpc']]);

        $rejected = $handler->handle(new ServerRequest('GET', 'http://127.0.0.1:9801/rpc'));
        $this->assertSame(404, $rejected->getStatusCode());

        $notAllowedPath = $handler->handle(
            (new ServerRequest('POST', 'http://127.0.0.1:9801/rpc/other'))
                ->withHeader('Content-Type', 'application/json')
                ->withBody(Utils::streamFor('{}'))
        );
        $this->assertSame(404, $notAllowedPath->getStatusCode());

        $this->assertFileDoesNotExist(
            $this->workDir.'/access.log',
            'RPC 端点自身的 404 不应产生访问日志'
        );
    }

    /**
     * @param array<string, mixed> $webConfig
     * @param array<string, mixed> $rpcConfig
     */
    private function createHandler(array $webConfig = [], array $rpcConfig = []): MappedRequestHandler
    {
        $config = Config::create([
            'application' => [
                'base_path' => $this->workDir,
                'logging' => ['path' => $this->workDir],
                'web' => array_merge(['log_file' => $this->workDir.'/access.log'], $webConfig),
                'rpc' => ['server' => array_merge(['codec' => 'default'], $rpcConfig)],
            ],
        ]);

        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new HttpMessageFactoryConfiguration());
        $builder->addConfiguration(new WebConfiguration());
        $builder->addConfiguration(new RpcServerConfiguration());
        $container = $builder->build();
        $config->replacePlaceholder(static fn (string $key): bool => !str_starts_with($key, 'ENV.'));

        $handler = $container->get(MappedRequestHandler::class);
        self::assertInstanceOf(MappedRequestHandler::class, $handler);

        return $handler;
    }

    private function createWebRequest(): ServerRequestInterface
    {
        return new ServerRequest('GET', 'http://127.0.0.1:9801/web-path');
    }

    private function createRpcRequest(): ServerRequestInterface
    {
        return (new ServerRequest('POST', 'http://127.0.0.1:9801/rpc'))
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Utils::streamFor('{"jsonrpc":"2.0","id":1,"method":"demo.Demo.hello","params":{}}'));
    }

    private function readAccessLog(): string
    {
        $file = $this->workDir.'/access.log';
        self::assertFileExists($file, 'access.log 应存在');

        return (string) file_get_contents($file);
    }
}
