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

namespace kuiper\rpc\tests;

use kuiper\helper\Config;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\RequestCodecInterface;
use kuiper\rpc\codec\ResponseCodecInterface;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\RpcClientConfiguration;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * RpcClientConfiguration::resolveSerialization() 的优先级：
 * attribute（仅 tars 生效）> 环境变量 > application.rpc 配置。
 *
 * 通过可观察结果（实际选中的 codec 类型）断言优先级。
 */
class RpcClientConfigurationSerializationTest extends TestCase
{
    private RpcClientConfiguration $configuration;

    /** @var string[] */
    private array $envKeys = [];

    protected function setUp(): void
    {
        $this->configuration = new RpcClientConfiguration();
    }

    protected function tearDown(): void
    {
        foreach ($this->envKeys as $key) {
            unset($_ENV[$key]);
        }
        $this->envKeys = [];

        parent::tearDown();
    }

    /**
     * attribute 上的 serialization 仅在取值为 tars 时生效：即使环境变量与配置
     * 都声明 jsonrpc，attribute tars 仍然胜出.
     */
    public function testAttributeTarsWinsOverEnvAndConfig(): void
    {
        $this->setEnv('RPC_IPOBJ__SERIALIZATION', 'jsonrpc');

        $codec = $this->resolveCodec(
            new RpcClient(service: 'IpObj', serialization: 'tars'),
            ['default' => ['serialization' => 'jsonrpc']]
        );

        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    /**
     * 环境变量优先于 application.rpc 配置.
     */
    public function testEnvWinsOverConfiguredSerialization(): void
    {
        $this->setEnv('RPC_IPOBJ__SERIALIZATION', 'tars');

        $codec = $this->resolveCodec(
            new RpcClient(service: 'IpObj'),
            ['default' => ['serialization' => 'jsonrpc']]
        );

        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    /**
     * 环境变量把 tars 降级为 jsonrpc：attribute 未显式声明 tars 时，
     * 生效的配置（含环境变量）决定报文格式.
     */
    public function testEnvJsonRpcDowngradesConfiguredTars(): void
    {
        $this->setEnv('RPC_IPOBJ__SERIALIZATION', 'jsonrpc');

        $codec = $this->resolveCodec(new RpcClient(service: 'IpObj'));

        $this->assertInstanceOf(HttpJsonRpcCodec::class, $codec);
        $this->assertNotInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    /**
     * 配置里的 tars 对非 tars 的 attribute serialization 仍然生效
     * （attribute 只有 tars 一个取值会覆盖配置）.
     */
    public function testConfiguredTarsWinsOverNonTarsAttribute(): void
    {
        $codec = $this->resolveCodec(
            new RpcClient(service: 'IpObj', serialization: 'hessian'),
            ['default' => ['serialization' => 'tars']]
        );

        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    /**
     * attribute 与配置都不是 tars 时，回退到 attribute 的原始值，
     * 未知取值最终落到 JSON-RPC codec.
     */
    public function testUnknownSerializationFallsBackToAttributeThenJsonRpcCodec(): void
    {
        $codec = $this->resolveCodec(
            new RpcClient(service: 'IpObj', serialization: 'hessian'),
            ['default' => ['serialization' => 'jsonrpc']]
        );

        $this->assertInstanceOf(HttpJsonRpcCodec::class, $codec);
    }

    /**
     * 走真实的 RpcClientConfiguration 构建 codec registry，取出其中唯一的 codec.
     */
    private function resolveCodec(RpcClient $rpcClient, array $rpcConfig = []): RequestCodecInterface&ResponseCodecInterface
    {
        $this->configuration->setConfig(Config::create(['application' => ['rpc' => $rpcConfig]]));
        // 与容器构建一致：先走 getDefinitions() 填充 application.rpc 的默认值
        $this->configuration->getDefinitions();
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

        $method = new \ReflectionMethod($this->configuration, 'createExecutorFactory');
        /** @var RpcExecutorFactory $factory */
        $factory = $method->invokeArgs($this->configuration, [$container, $rpcClient]);

        $handler = (new \ReflectionProperty($factory, 'handler'))->getValue($factory);
        /** @var \kuiper\rpc\codec\CodecRegistry $registry */
        $registry = (new \ReflectionProperty($handler, 'codecRegistry'))->getValue($handler);

        $codecs = (new \ReflectionProperty($registry, 'codecs'))->getValue($registry);
        $this->assertCount(1, $codecs);

        return $codecs[0];
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $this->envKeys[] = $key;
    }
}
