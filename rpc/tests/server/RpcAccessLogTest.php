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
use kuiper\rpc\server\middleware\AccessLog;
use kuiper\runtime\MappedRequestHandler;
use kuiper\web\HttpMessageFactoryConfiguration;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * RPC 语义层访问日志（业务成败可见性）集成测试.
 *
 * server\middleware\AccessLog 默认启用后：
 * - 每次 RPC 调用写一行日志到专用通道 rpc-access.log（与传输层 access.log 分文件）；
 * - 成功 / 业务失败 / 异常三类可辨识：success + error_type + error_code；
 * - 采样只作用于成功请求，失败始终记录；
 * - 开关 application.rpc.access_log_enabled=false 可整体关停。
 */
class RpcAccessLogTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        ComponentCollection::clear();
        $this->workDir = sys_get_temp_dir().'/kuiper-rpc-access-log-enabled-'.bin2hex(random_bytes(6));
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

    public function testSuccessfulCallIsLoggedWithSuccessFlag(): void
    {
        $handler = $this->createHandler();

        $response = $handler->handle($this->createRpcRequest('EchoService.hello'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('pong', (string) $response->getBody());

        $log = $this->readAccessLog();
        $this->assertStringContainsString('rpc server request', $log);
        $this->assertStringContainsString('"service":"EchoService"', $log);
        $this->assertStringContainsString('"method":"hello"', $log);
        $this->assertStringContainsString('"success":true', $log);
        $this->assertStringContainsString('"total_duration_ms":', $log);
    }

    public function testProtocolFailureIsLoggedWithErrorTypeAndCode(): void
    {
        $handler = $this->createHandler();

        $response = $handler->handle($this->createRpcRequest('EchoService.missing'));

        // 业务失败在 HTTP 层仍是 200（协议标准）
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"error"', (string) $response->getBody());

        $log = $this->readAccessLog();
        $this->assertStringContainsString('"success":false', $log);
        $this->assertStringContainsString('"error_type":"JsonRpcServerException"', $log);
        $this->assertStringContainsString('"error_code":-32601', $log);
        $this->assertStringContainsString('"method":"missing"', $log);
    }

    public function testServiceExceptionIsLoggedWithRootCauseType(): void
    {
        $handler = $this->createHandler();

        // 服务方法抛异常：serve() 转成 -32603 错误响应（业务异常不穿出中间件链），
        // 语义层日志以 success=false + 根因类型呈现
        $response = $handler->handle($this->createRpcRequest('EchoService.boom'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('service exploded', (string) $response->getBody());

        $log = $this->readAccessLog();
        $this->assertStringContainsString('"success":false', $log);
        $this->assertStringContainsString('"error_type":"RuntimeException"', $log);
        $this->assertStringContainsString('"error":"service exploded"', $log);
        $this->assertStringContainsString('"error_code":-32603', $log);
    }

    public function testSemanticLogUsesDedicatedChannelSeparateFromTransportLog(): void
    {
        $handler = $this->createHandler();

        $handler->handle($this->createRpcRequest('EchoService.hello'));

        // 语义层：rpc-access.log 记业务成败
        $this->assertStringContainsString('"service":"EchoService"', $this->readAccessLog());
        // 传输层：access.log 记请求到达（POST /rpc），但不表达业务成败
        $this->assertFileExists($this->workDir.'/access.log', '传输层 access.log 应记录请求');
        $this->assertStringContainsString('POST', (string) file_get_contents($this->workDir.'/access.log'));
        // 语义层日志不能混入 root logger（default.log）
        $this->assertStringNotContainsString(
            '"service":"EchoService"',
            (string) @file_get_contents($this->workDir.'/default.log'),
            'RPC 业务成败日志不应写 root logger'
        );
    }

    public function testSamplingKeepsFailuresAndDropsSuccesses(): void
    {
        $handler = $this->createHandler(['log_sample_rate' => 0.0]);

        // 成功请求被采样丢弃
        $handler->handle($this->createRpcRequest('EchoService.hello'));
        $this->assertStringNotContainsString(
            '"method":"hello"',
            $this->readAccessLog(),
            '采样率为 0 时成功请求不应记录'
        );

        // 失败请求始终记录（告警信号不随采样丢失）
        $handler->handle($this->createRpcRequest('EchoService.missing'));
        $log = $this->readAccessLog();
        $this->assertStringContainsString('"method":"missing"', $log, '采样率为 0 时失败请求仍应记录');
        $this->assertStringContainsString('"success":false', $log);
    }

    public function testSwitchOffDisablesAccessLog(): void
    {
        $handler = $this->createHandler(['access_log_enabled' => false]);

        $response = $handler->handle($this->createRpcRequest('EchoService.hello'));

        // 业务功能不受开关影响
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('pong', (string) $response->getBody());
        $this->assertFileDoesNotExist(
            $this->workDir.'/rpc-access.log',
            '开关关闭时不应产生 rpc-access.log'
        );
    }

    public function testUserConfiguredAccessLogIsNotMountedTwice(): void
    {
        $handler = $this->createHandler(['server' => ['middlewares' => [AccessLog::class]]]);

        $handler->handle($this->createRpcRequest('EchoService.hello'));

        $this->assertSame(
            1,
            substr_count($this->readAccessLog(), 'rpc server request'),
            '用户显式挂载 AccessLog 时不应再自动挂载一次'
        );
    }

    /**
     * @param array<string, mixed> $rpcConfig application.rpc 下的配置覆盖
     */
    private function createHandler(array $rpcConfig = []): MappedRequestHandler
    {
        $server = array_merge([
            'codec' => 'default',
            'services' => ['EchoService' => ['class' => AccessLogEchoService::class]],
        ], $rpcConfig['server'] ?? []);
        unset($rpcConfig['server']);

        $config = Config::create([
            'application' => [
                'base_path' => $this->workDir,
                'logging' => ['path' => $this->workDir],
                'web' => ['log_file' => $this->workDir.'/access.log'],
                'rpc' => array_merge([
                    'access_log_file' => $this->workDir.'/rpc-access.log',
                ], $rpcConfig, ['server' => $server]),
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

    private function createRpcRequest(string $method): ServerRequestInterface
    {
        return (new ServerRequest('POST', 'http://127.0.0.1:9801/rpc'))
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Utils::streamFor(json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => $method,
                'params' => [],
            ], JSON_THROW_ON_ERROR)));
    }

    /**
     * 读取语义层访问日志；尚未产生日志文件时返回空串.
     */
    private function readAccessLog(): string
    {
        $file = $this->workDir.'/rpc-access.log';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }
}

class AccessLogEchoService
{
    public function hello(): string
    {
        return 'pong';
    }

    public function boom(): string
    {
        throw new \RuntimeException('service exploded');
    }
}
