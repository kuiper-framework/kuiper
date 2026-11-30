<?php

declare(strict_types=1);

namespace kuiper\http\client\tests;

use kuiper\helper\Config;
use kuiper\http\client\HttpClientConfiguration;
use kuiper\http\client\HttpClientFactory;
use PHPUnit\Framework\TestCase;

/**
 * HTTP 客户端超时配置读取：环境变量名与实际生效路径一致.
 *
 * `HTTP_CLIENT_TIMEOUT` / `HTTP_CLIENT_CONNECT_TIMEOUT` 分别写入
 * `application.http_client.default.timeout` / `connect_timeout`。
 */
class HttpClientConfigurationTimeoutTest extends TestCase
{
    private const ENV_NAMES = [
        'HTTP_CLIENT_TIMEOUT',
        'HTTP_CLIENT_CONNECT_TIMEOUT',
        'HTTP_CLIENT_LOGGING',
        'HTTP_CLIENT_LOG_FORMAT',
        'HTTP_CLIENT_RETRY',
    ];

    /**
     * @var array<string, string|null>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $this->envBackup[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            unset($_ENV[$name], $_SERVER[$name]);
            if (null !== $value) {
                $_ENV[$name] = $value;
            }
        }
    }

    public function testTimeoutAndConnectTimeoutAreReadFromEnv(): void
    {
        $_ENV['HTTP_CLIENT_TIMEOUT'] = '12.5';
        $_ENV['HTTP_CLIENT_CONNECT_TIMEOUT'] = '3.5';

        /** @var array<string, mixed> $options */
        $options = $this->createConfig()->get('application.http_client.default');

        self::assertSame(12.5, $options['timeout']);
        self::assertSame(3.5, $options['connect_timeout']);
    }

    public function testTimeoutDefaultsToFactoryDefault(): void
    {
        /** @var array<string, mixed> $options */
        $options = $this->createConfig()->get('application.http_client.default');

        // 配置层只透传显式配置；connect_timeout 未设置时由工厂按 timeout 推导
        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $options['timeout']);
        self::assertArrayNotHasKey('connect_timeout', $options);
    }

    public function testInvalidTimeoutValueFallsBackToDefault(): void
    {
        $_ENV['HTTP_CLIENT_TIMEOUT'] = 'not-a-number';

        /** @var array<string, mixed> $options */
        $options = $this->createConfig()->get('application.http_client.default');

        self::assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $options['timeout']);
    }

    private function createConfig(): Config
    {
        $config = Config::create();
        $configuration = new HttpClientConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        return $config;
    }
}
