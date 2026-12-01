<?php

declare(strict_types=1);

namespace kuiper\http\client\tests\client;

use kuiper\http\client\HttpClientConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * 组件级环境变量读取的安全回归测试.
 *
 * 审核 C1：envOptions 此前把 $_SERVER 一并扫入——CGI/FastCGI 会把请求头以
 * HTTP_* 形式注入 $_SERVER，HTTP_CLIENT_ 前缀与请求头形式重叠，客户端可以
 * 伪造 proxy、verify 等 Guzzle 选项。
 */
class HttpClientConfigurationEnvOptionsTest extends TestCase
{
    private const ENV_NAME = 'HTTP_CLIENT_APP_DEMOCLIENT__TIMEOUT';

    protected function tearDown(): void
    {
        unset($_ENV[self::ENV_NAME], $_SERVER[self::ENV_NAME]);
        putenv(self::ENV_NAME);
        unset($_SERVER['HTTP_CLIENT_APP_DEMOCLIENT__PROXY'], $_ENV['HTTP_CLIENT_APP_DEMOCLIENT__PROXY']);
        putenv('HTTP_CLIENT_APP_DEMOCLIENT__PROXY');
    }

    private function envOptions(string $componentId): array
    {
        $configuration = new \ReflectionClass(HttpClientConfiguration::class);
        $method = $configuration->getMethod('envOptions');

        return $method->invoke($configuration->newInstanceWithoutConstructor(), $componentId);
    }

    public function testServerHeaderInjectionIsIgnored(): void
    {
        // php-fpm 会把请求头 HTTP-CLIENT-... 转成 $_SERVER['HTTP_CLIENT_...']
        $_SERVER['HTTP_CLIENT_APP_DEMOCLIENT__PROXY'] = 'http://evil:8080';
        $_SERVER[self::ENV_NAME] = '999';

        $options = $this->envOptions('App\\DemoClient');

        $this->assertArrayNotHasKey('proxy', $options, '$_SERVER 注入的请求头不得成为客户端选项');
        $this->assertArrayNotHasKey('timeout', $options);
    }

    public function testGetenvIsStillRead(): void
    {
        // php-fpm（variables_order 不含 E）下 $_ENV 为空，getenv 是必要的配置入口
        putenv(self::ENV_NAME.'=5');

        $options = $this->envOptions('App\\DemoClient');

        $this->assertSame('5', $options['timeout']);
    }

    public function testEnvSupersedesGetenv(): void
    {
        // 与 helper env() 的取值顺序一致：$_ENV 优先于 getenv()
        putenv(self::ENV_NAME.'=5');
        $_ENV[self::ENV_NAME] = '3';

        $options = $this->envOptions('App\\DemoClient');

        $this->assertSame('3', $options['timeout']);
    }

    public function testLoggingFlagNormalizationFromGetenv(): void
    {
        putenv('HTTP_CLIENT_APP_DEMOCLIENT__LOGGING=TRUE');

        $options = $this->envOptions('App\\DemoClient');

        $this->assertTrue($options['logging']);
    }
}
