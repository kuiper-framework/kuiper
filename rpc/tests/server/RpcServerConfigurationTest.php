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

    public function testJsonCodecRegistryCarriesLoggerForMisconfigurationWarning(): void
    {
        // 误配探测的告警必须真的进日志：容器装配时把 logger 注入 codec
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var array<int, string> */
            public array $warnings = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ('warning' === (string) $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        $registry = $this->createCodecRegistry(['codec' => 'json'], $logger);
        $codec = $registry->getCodec('http', 'jsonrpc');

        $codec->decodeRequest(new \kuiper\rpc\transporter\message\HttpTransportRequest(
            'http://rpc.test/rpc',
            'POST',
            '{"id":1,"jsonrpc":"2.0","method":"Demo.query","params":["1.1.1.1"],"@extended":"1.0"}',
            ['Content-Type' => 'application/json']
        ));

        $this->assertNotSame([], $logger->warnings);
        $this->assertStringContainsString('RPC_SERVER_CODEC=tars', $logger->warnings[0]);
    }

    public function testTarsCodecRegistryDoesNotWarnOnExtendedRequest(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var array<int, string> */
            public array $warnings = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ('warning' === (string) $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        // 默认 codec 是 tars：@extended 是正常协议，不得告警
        $registry = $this->createCodecRegistry([], $logger);
        $registry->getCodec('http', 'jsonrpc')->decodeRequest(new \kuiper\rpc\transporter\message\HttpTransportRequest(
            'http://rpc.test/rpc',
            'POST',
            '{"id":1,"jsonrpc":"2.0","method":"Demo.query","params":["1.1.1.1"],"@extended":"1.0"}',
            ['Content-Type' => 'application/json']
        ));

        $this->assertSame([], $logger->warnings);
    }

    private function setEnv(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->savedEnv)) {
            $this->savedEnv[$name] = $_ENV[$name] ?? $_SERVER[$name] ?? false;
        }
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private function createCodecRegistry(array $serverConfig, ?\Psr\Log\LoggerInterface $logger = null): \kuiper\rpc\codec\CodecRegistry
    {
        $configuration = new RpcServerConfiguration();
        $configuration->setConfig(Config::create(['application' => ['rpc' => ['server' => $serverConfig]]]));
        // mergeWhenAbsent 在 getDefinitions() 时填充默认值
        $configuration->getDefinitions();

        return $configuration->createCodecRegistry($logger);
    }
}
