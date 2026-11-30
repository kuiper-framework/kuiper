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

namespace kuiper\http\client\tests\client;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use kuiper\di\Component as ComponentEntity;
use kuiper\di\ComponentCollection;
use kuiper\helper\Config;
use kuiper\http\client\attribute\HttpClient as HttpClientAttribute;
use kuiper\http\client\HttpClientConfiguration;
use kuiper\http\client\HttpClientFactory;
use kuiper\http\client\HttpClientFactoryInterface;
use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * HttpClientConfiguration 的配置解析：默认选项（超时 / 日志 / 重试）与
 * application.http_client.default 的合并策略.
 */
class HttpClientConfigurationTest extends TestCase
{
    private const ENV_NAMES = [
        'HTTP_CLIENT_TIMEOUT',
        'HTTP_CLIENT_CONNECT_TIMEOUT',
        'HTTP_CLIENT_LOGGING',
        'HTTP_CLIENT_LOG_FORMAT',
        'HTTP_CLIENT_RETRY',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        ComponentCollection::clear();
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_NAMES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createConfiguration(array $config = []): array
    {
        $configObject = Config::create($config);
        $configuration = new HttpClientConfiguration();
        $configuration->setConfig($configObject);
        $definitions = $configuration->getDefinitions();

        return [$configuration, $configObject, $definitions];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function defaultOptions(array $config = []): array
    {
        [, $configObject] = $this->createConfiguration($config);
        /** @var array<string, mixed> $options */
        $options = $configObject->get('application.http_client.default');

        return $options;
    }

    public function testTimeoutFallsBackToFactoryDefault(): void
    {
        $options = $this->defaultOptions();

        $this->assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $options['timeout']);
    }

    public function testTimeoutIsReadFromEnvironment(): void
    {
        $_ENV['HTTP_CLIENT_TIMEOUT'] = '2.5';

        $options = $this->defaultOptions();

        $this->assertSame(2.5, $options['timeout']);
    }

    public function testConnectTimeoutIsReadFromEnvironment(): void
    {
        $_ENV['HTTP_CLIENT_CONNECT_TIMEOUT'] = '1.5';

        $options = $this->defaultOptions();

        $this->assertArrayHasKey('connect_timeout', $options);
        $this->assertSame(1.5, $options['connect_timeout']);
    }

    public function testConnectTimeoutIsAbsentWhenNotConfigured(): void
    {
        $options = $this->defaultOptions();

        $this->assertArrayNotHasKey('connect_timeout', $options);
    }

    public function testInvalidTimeoutFallsBackToDefault(): void
    {
        $_ENV['HTTP_CLIENT_TIMEOUT'] = 'not-a-number';

        $options = $this->defaultOptions();

        $this->assertSame(HttpClientFactory::DEFAULT_TIMEOUT, $options['timeout']);
    }

    public function testLoggingFlagIsReadFromEnvironment(): void
    {
        $_ENV['HTTP_CLIENT_LOGGING'] = 'true';
        $this->assertTrue($this->defaultOptions()['logging']);

        $_ENV['HTTP_CLIENT_LOGGING'] = 'false';
        $this->assertFalse($this->defaultOptions()['logging']);
    }

    public function testLogFormatIsReadFromEnvironment(): void
    {
        $_ENV['HTTP_CLIENT_LOG_FORMAT'] = 'json';

        $options = $this->defaultOptions();

        $this->assertSame('json', $options['log_format']);
    }

    public function testRetryCountIsReadFromEnvironment(): void
    {
        $_ENV['HTTP_CLIENT_RETRY'] = '3';

        $options = $this->defaultOptions();

        $this->assertSame(3, $options['retry']);
    }

    public function testRetryDefaultsToZero(): void
    {
        $options = $this->defaultOptions();

        $this->assertSame(0, $options['retry']);
    }

    public function testExistingDefaultOptionsAreNotOverwritten(): void
    {
        $options = $this->defaultOptions([
            'application' => [
                'http_client' => [
                    'default' => ['timeout' => 1.25],
                ],
            ],
        ]);

        $this->assertSame(1.25, $options['timeout']);
    }

    public function testDefinitionsBindHttpClientFactory(): void
    {
        [, , $definitions] = $this->createConfiguration();

        $this->assertArrayHasKey(HttpClientFactoryInterface::class, $definitions);
    }

    public function testHttpClientBeanResolvesMiddlewareClassNames(): void
    {
        [$configuration] = $this->createConfiguration();

        $middleware = new HttpClientConfigurationTestMiddleware();
        $container = new HttpClientConfigurationTestContainer(['app.middleware' => $middleware]);
        $factory = new HttpClientConfigurationTestFactory();

        $client = $configuration->httpClient(
            $container,
            $factory,
            ['middleware' => ['app.middleware'], 'timeout' => 3.0]
        );

        $this->assertInstanceOf(ClientInterface::class, $client);
        $this->assertSame(3.0, $factory->options['timeout']);
        $this->assertSame([$middleware], $factory->options['middleware']);
    }

    public function testHttpClientBeanForwardsEmptyOptionsWhenNoneGiven(): void
    {
        [$configuration] = $this->createConfiguration();
        $factory = new HttpClientConfigurationTestFactory();

        $configuration->httpClient(new HttpClientConfigurationTestContainer([]), $factory, null);

        $this->assertSame([], $factory->options);
    }

    public function testDefaultHeadersAndBaseUriAreForwardedToTheFactory(): void
    {
        [$configuration, $configObject] = $this->createConfiguration([
            'application' => [
                'http_client' => [
                    'default' => [
                        'headers' => ['X-Token' => 'secret'],
                        'base_uri' => 'https://api.test/v1/',
                    ],
                ],
            ],
        ]);
        $factory = new HttpClientConfigurationTestFactory();

        /** @var array<string, mixed> $options */
        $options = $configObject->get('application.http_client.default');
        $configuration->httpClient(new HttpClientConfigurationTestContainer([]), $factory, $options);

        $this->assertSame(['X-Token' => 'secret'], $factory->options['headers']);
        $this->assertSame('https://api.test/v1/', $factory->options['base_uri']);
    }

    public function testNamedClientsFromConfigGetTheirOwnDefinition(): void
    {
        [, , $definitions] = $this->createConfiguration([
            'application' => [
                'http_client' => [
                    'partner' => ['timeout' => 5.0],
                ],
            ],
        ]);

        $this->assertArrayHasKey('partner', $definitions);
    }

    public function testHttpClientComponentIsRegisteredAsItsOwnDefinition(): void
    {
        $componentClass = HttpClientConfigurationTestClient::class;
        ComponentCollection::register(new ComponentEntity(
            new HttpClientAttribute(url: 'https://api.test'),
            new ClassMetadata(
                $componentClass,
                'kuiper\\http\\client\\tests\\client',
                __FILE__,
                'interface',
                null,
                [],
                [],
                false,
                true,
                false,
                []
            )
        ));

        [, , $definitions] = $this->createConfiguration();

        $this->assertArrayHasKey($componentClass, $definitions);
    }
}

#[HttpClient(url: 'https://api.test')]
interface HttpClientConfigurationTestClient
{
}

final class HttpClientConfigurationTestMiddleware implements \Psr\Http\Server\MiddlewareInterface
{
    public function process(
        \Psr\Http\Message\ServerRequestInterface $request,
        \Psr\Http\Server\RequestHandlerInterface $handler,
    ): \Psr\Http\Message\ResponseInterface {
        return $handler->handle($request);
    }
}

final class HttpClientConfigurationTestContainer implements ContainerInterface
{
    /**
     * @param array<string, object> $entries
     */
    public function __construct(private readonly array $entries = [])
    {
    }

    public function get(string $id): mixed
    {
        if (!isset($this->entries[$id])) {
            throw new \RuntimeException(sprintf('Container entry "%s" not found', $id));
        }

        return $this->entries[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}

final class HttpClientConfigurationTestFactory implements HttpClientFactoryInterface
{
    /**
     * @var array<string, mixed>
     */
    public array $options = [];

    public function create(array $options = []): ClientInterface
    {
        $this->options = $options;

        return new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200)]))]);
    }
}
