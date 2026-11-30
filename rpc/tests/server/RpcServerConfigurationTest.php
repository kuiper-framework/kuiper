<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\helper\Config;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\RpcServerConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * 服务端默认报文格式与 v0.8 服务协议保持一致（TARS 报文，无需配置），
 * 需要严格 JSON-RPC 2.0 时显式设置 RPC_SERVER_CODEC=default.
 */
class RpcServerConfigurationTest extends TestCase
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

        parent::tearDown();
    }

    public function testDefaultCodecIsTarsForV08Compatibility(): void
    {
        $registry = $this->createCodecRegistry([]);

        $this->assertSame(TarsHttpJsonRpcCodec::class, get_class($registry->getCodec('http', 'jsonrpc')));
    }

    public function testCodecCanBeSwitchedToStrictJsonRpc(): void
    {
        $registry = $this->createCodecRegistry(['codec' => 'default']);

        $this->assertSame(HttpJsonRpcCodec::class, get_class($registry->getCodec('http', 'jsonrpc')));
    }

    public function testRpcServerCodecEnvSelectsCodec(): void
    {
        // kuiper 的 env() 只读 $_ENV / $_SERVER
        $this->setEnv('RPC_SERVER_CODEC', 'default');
        $registry = $this->createCodecRegistry([]);

        $this->assertSame(HttpJsonRpcCodec::class, get_class($registry->getCodec('http', 'jsonrpc')));
    }

    private function setEnv(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->savedEnv)) {
            $this->savedEnv[$name] = $_ENV[$name] ?? $_SERVER[$name] ?? false;
        }
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private function createCodecRegistry(array $serverConfig): \kuiper\rpc\codec\CodecRegistry
    {
        $configuration = new RpcServerConfiguration();
        $configuration->setConfig(Config::create(['application' => ['rpc' => ['server' => $serverConfig]]]));
        // mergeWhenAbsent 在 getDefinitions() 时填充默认值
        $configuration->getDefinitions();

        return $configuration->createCodecRegistry();
    }
}
