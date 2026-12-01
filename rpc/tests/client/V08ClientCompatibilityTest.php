<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client;

use kuiper\di\ComponentCollection;
use kuiper\helper\Config;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\client\tests\fixtures\V08IpServant;
use kuiper\rpc\client\tests\fixtures\V08JsonRpcClient;
use kuiper\rpc\RpcClientConfiguration;
use kuiper\rpc\transporter\Endpoint;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * v0.8 客户端不改代码调用 v0.9 服务端的兼容性。
 *
 * 这里的 "v0.8 客户端" 指：
 *  - 客户端接口标注 v0.8 风格的 attribute（kuiper\jsonrpc\attribute\JsonRpcClient，
 *    它继承 v0.9 的 RpcClient）；
 *  - 服务地址用 v0.8 约定的环境变量 JSONRPC_CLIENT_{接口全类名}__ENDPOINT。
 *
 * 验证的是配置如何变成最终生效的服务地址——地址错了，请求就发不到服务端。
 */
class V08ClientCompatibilityTest extends TestCase
{
    protected function setUp(): void
    {
        ComponentCollection::clearInstance();
        ComponentCollection::clear();
    }

    protected function tearDown(): void
    {
        unset(
            $_ENV[self::legacyEnvPrefix(V08IpServant::class).'ENDPOINT'],
            $_ENV['RPC_WINWIN_IP_IPOBJ__HOST'],
            $_ENV['RPC_WINWIN_IP_IPOBJ__PORT'],
        );
        ComponentCollection::clearInstance();
        ComponentCollection::clear();
    }

    /**
     * v0.8 风格的 attribute 是 RpcClient 的子类，v0.9 的客户端扫描（IS_INSTANCEOF）能捡到.
     */
    public function testV08StyleAttributeIsRecognized(): void
    {
        $attribute = new V08JsonRpcClient(service: 'IpObj', ns: 'winwin-ip');

        $this->assertInstanceOf(RpcClient::class, $attribute);
        $this->assertSame('IpObj', $attribute->getService());
        $this->assertSame('winwin-ip', $attribute->getNamespace());
    }

    /**
     * v0.8 的 ENDPOINT 环境变量（完整 URL）真的作用到服务地址上.
     */
    public function testV08EndpointEnvProducesCorrectAddress(): void
    {
        $_ENV[self::legacyEnvPrefix(V08IpServant::class).'ENDPOINT'] = 'http://v08-host:18081/v08-rpc';

        $endpoint = $this->createEndpoint();

        $this->assertSame('v08-host', $endpoint->getHost());
        $this->assertSame(18081, $endpoint->getPort());
        $this->assertSame('/v08-rpc', $endpoint->getPath());
    }

    /**
     * v0.8 的 attribute 上带 endpoint 时也生效.
     */
    public function testV08AttributeEndpointProducesCorrectAddress(): void
    {
        $endpoint = $this->createEndpoint(new V08JsonRpcClient(
            service: 'IpObj',
            ns: 'winwin-ip',
            endpoint: 'http://attr-host:19090/rpc'
        ));

        $this->assertSame('attr-host', $endpoint->getHost());
        $this->assertSame(19090, $endpoint->getPort());
        $this->assertSame('/rpc', $endpoint->getPath());
    }

    /**
     * v0.9 的环境变量优先于 v0.8 的 attribute endpoint.
     */
    public function testV09EnvTakesPriorityOverV08Attribute(): void
    {
        $_ENV['RPC_WINWIN_IP_IPOBJ__HOST'] = 'v09-host';
        $_ENV['RPC_WINWIN_IP_IPOBJ__PORT'] = '19091';

        $endpoint = $this->createEndpoint(new V08JsonRpcClient(
            service: 'IpObj',
            ns: 'winwin-ip',
            endpoint: 'http://attr-host:19090/rpc'
        ));

        $this->assertSame('v09-host', $endpoint->getHost());
        $this->assertSame(19091, $endpoint->getPort());
    }

    /**
     * v0.8 的环境变量前缀：JSONRPC_CLIENT_ + 接口全类名（大写，. \ - 换成 _）.
     */
    private static function legacyEnvPrefix(string $interfaceName): string
    {
        return 'JSONRPC_CLIENT_'.str_replace(['.', '\\', '-'], '_', strtoupper($interfaceName)).'__';
    }

    /**
     * 走完整的客户端配置解析，得到最终生效的服务地址.
     */
    private function createEndpoint(?RpcClient $rpcClient = null): Endpoint
    {
        $rpcClient ??= new V08JsonRpcClient(service: 'IpObj', ns: 'winwin-ip');

        $configuration = new RpcClientConfiguration();
        $configuration->setConfig(Config::create());
        $configuration->getDefinitions();
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                // 测试容器需要提供生产环境由 ReflectionConfiguration 注册的服务
                return \kuiper\reflection\ReflectionDocBlockFactoryInterface::class === $id
                    ? \kuiper\reflection\ReflectionDocBlockFactory::getInstance()
                    : new Serializer();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        $method = new \ReflectionMethod($configuration, 'createExecutorFactory');
        /** @var RpcExecutorFactory $factory */
        $factory = $method->invokeArgs($configuration, [$container, $rpcClient, V08IpServant::class]);
        $requestFactory = (new \ReflectionProperty($factory, 'rpcRequestFactory'))->getValue($factory);

        /** @var Endpoint $endpoint */
        $endpoint = (new \ReflectionProperty($requestFactory, 'endpoint'))->getValue($requestFactory);

        return $endpoint;
    }
}
