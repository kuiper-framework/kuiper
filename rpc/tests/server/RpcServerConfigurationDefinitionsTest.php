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
use kuiper\rpc\RpcServerConfiguration;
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

        parent::tearDown();
    }

    public function testDefinitionsRegisterAllServerBeans(): void
    {
        $definitions = $this->createConfiguration()->getDefinitions();

        $this->assertEqualsCanonicalizing([
            \kuiper\rpc\server\ServiceRegistryInterface::class,
            \kuiper\rpc\server\RpcServerResponseFactoryInterface::class,
            \kuiper\rpc\codec\CodecRegistry::class,
            \kuiper\rpc\server\RpcServer::class,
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
