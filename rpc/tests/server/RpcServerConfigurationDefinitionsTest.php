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

namespace kuiper\rpc\tests\server;

use kuiper\helper\Config;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\codec\TcpJsonRpcCodec;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcServerConfiguration;
use kuiper\rpc\server\DefaultRpcServerResponseFactory;
use kuiper\rpc\server\InMemoryServiceRegistry;
use kuiper\rpc\server\RpcServer;
use kuiper\rpc\server\RpcServerRpcRequestHandler;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * RpcServerConfiguration 的注册清单与 codec 默认值.
 *
 * 默认报文格式与 v0.8 服务协议保持一致（TARS 报文，codec=tars 而非 default）；
 * 需要严格 JSON-RPC 2.0 时显式设置 RPC_SERVER_CODEC=default。
 */
class RpcServerConfigurationDefinitionsTest extends TestCase
{
    /**
     * @var array<string, string|false>
     */
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if (false === $value) {
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }
        $this->savedEnv = [];

        putenv('RPC_SERVER_CODEC');
        unset($_ENV['RPC_SERVER_CODEC'], $_SERVER['RPC_SERVER_CODEC']);
        foreach (['RPC_SERVER_ERROR_DATA_ENCODING', 'RPC_SERVER_ERROR_HTTP_STATUS'] as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }

        parent::tearDown();
    }

    public function testDefinitionsRegisterAllServerBeans(): void
    {
        $definitions = $this->createConfiguration()->getDefinitions();

        $this->assertEqualsCanonicalizing([
            \kuiper\rpc\server\ServiceRegistryInterface::class,
            \kuiper\rpc\server\RpcServerResponseFactoryInterface::class,
            \kuiper\rpc\codec\CodecRegistry::class,
            RpcServer::class,
            \kuiper\rpc\server\JsonRpcHttpRequestHandler::class,
            \kuiper\rpc\server\JsonRpcHttpApplication::class,
            \kuiper\runtime\MappedRequestHandler::class,
        ], array_keys($definitions));
    }

    public function testDefaultCodecIsTarsNotDefault(): void
    {
        $configuration = $this->createConfiguration();
        $config = (new \ReflectionProperty(RpcServerConfiguration::class, 'config'))->getValue($configuration);

        $this->assertSame('tars', $config->get('application.rpc.server.codec'));
        $this->assertSame('/rpc', $config->get('application.rpc.server.path'));
        $this->assertSame([], $config->get('application.rpc.server.services'));
    }

    public function testCodecRegistryDefaultsToTarsCodecPlusTcpCodec(): void
    {
        $registry = $this->createConfiguration()->createCodecRegistry();

        $this->assertSame(TarsHttpJsonRpcCodec::class, get_class($registry->getCodec('http', 'jsonrpc')));
        $this->assertSame(TcpJsonRpcCodec::class, get_class($registry->getCodec('tcp', 'jsonrpc')));
    }

    public function testCodecDefaultSelectsStrictJsonRpcCodec(): void
    {
        $this->setEnv('RPC_SERVER_CODEC', 'default');
        $configuration = $this->createConfiguration();

        $config = (new \ReflectionProperty(RpcServerConfiguration::class, 'config'))->getValue($configuration);
        $this->assertSame('default', $config->get('application.rpc.server.codec'));
        $this->assertSame(
            HttpJsonRpcCodec::class,
            get_class($configuration->createCodecRegistry()->getCodec('http', 'jsonrpc'))
        );
    }

    public function testErrorCompatibilityDefaultsKeepV09Behaviour(): void
    {
        $configuration = $this->createConfiguration();
        $config = (new \ReflectionProperty(RpcServerConfiguration::class, 'config'))->getValue($configuration);

        $this->assertSame('json', $config->get('application.rpc.server.error_data_encoding'));
        $this->assertSame('200', $config->get('application.rpc.server.error_http_status'));

        $transport = $configuration->createCodecRegistry()->getCodec('http', 'jsonrpc')
            ->encodeResponse(self::errorResponse());

        if (!$transport instanceof HttpTransportResponse) {
            $this->fail('expected HttpTransportResponse');
        }
        $this->assertSame(200, $transport->getStatusCode());
        $content = json_decode((string) $transport->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $decoded = json_decode(base64_decode((string) $content['error']['data'], true), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(\RuntimeException::class, $decoded['class']);
    }

    public function testErrorCompatibilityEnvSwitchesCodecToV08Semantics(): void
    {
        $this->setEnv('RPC_SERVER_ERROR_DATA_ENCODING', 'php-serialize');
        $this->setEnv('RPC_SERVER_ERROR_HTTP_STATUS', 'v08');
        $configuration = $this->createConfiguration();

        $transport = $configuration->createCodecRegistry()->getCodec('http', 'jsonrpc')
            ->encodeResponse(self::errorResponse());

        if (!$transport instanceof HttpTransportResponse) {
            $this->fail('expected HttpTransportResponse');
        }
        $this->assertSame(500, $transport->getStatusCode());
        $content = json_decode((string) $transport->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $decoded = unserialize(base64_decode((string) $content['error']['data'], true), ['allowed_classes' => false]);
        $this->assertIsArray($decoded);
        $this->assertSame(\RuntimeException::class, $decoded['class']);
    }

    public function testErrorHttpStatusEnvSwitchesRequestErrorsTo400(): void
    {
        $this->setEnv('RPC_SERVER_ERROR_HTTP_STATUS', 'v08');
        $configuration = $this->createConfiguration();
        $rpcServer = new RpcServer(
            $configuration->createCodecRegistry(),
            new RpcServerRpcRequestHandler(new InMemoryServiceRegistry(), new DefaultRpcServerResponseFactory())
        );
        $psr17 = new Psr17Factory();
        $handler = $configuration->createHttpRequestHandler($rpcServer, $psr17);

        $response = $handler->handle(
            (new ServerRequest('POST', 'http://localhost/rpc'))
                ->withHeader('Content-Type', 'application/json')
                ->withBody($psr17->createStream('not-json'))
        );

        $this->assertSame(400, $response->getStatusCode());
    }

    private static function errorResponse(): RpcResponse
    {
        $request = new RpcRequest(
            new RpcMethod('Demo', new ServiceLocatorImpl('Demo', '', '1.0'), 'query', []),
            [],
            Endpoint::fromString('http://127.0.0.1:8080/rpc')
        );

        return new RpcResponse($request, [], new \RuntimeException('biz', 1011400));
    }

    private function setEnv(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->savedEnv)) {
            $this->savedEnv[$name] = $_ENV[$name] ?? $_SERVER[$name] ?? false;
        }
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private function createConfiguration(): RpcServerConfiguration
    {
        $configuration = new RpcServerConfiguration();
        $configuration->setConfig(Config::create());
        // mergeWhenAbsent 在 getDefinitions() 时填充默认值
        $configuration->getDefinitions();

        return $configuration;
    }
}
