<?php

declare(strict_types=1);

namespace kuiper\web\test\ratelimit;

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\web\ratelimit\RateLimitInfo;
use kuiper\web\ratelimit\RequestKeyResolver;
use kuiper\web\ratelimit\SlidingWindowRateLimiter;
use kuiper\web\ratelimit\Storage\CacheRateLimitStorage;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * 速率限制测试.
 */
class RateLimitTest extends TestCase
{
    private CacheItemPool $cache;

    protected function setUp(): void
    {
        $this->cache = new CacheItemPool(new Ephemeral());
    }

    public function testSlidingWindowAllowsRequestsWithinLimit(): void
    {
        $storage = new CacheRateLimitStorage($this->cache);
        $limiter = new SlidingWindowRateLimiter($storage, new RequestKeyResolver('ip'), 60, 10);
        $request = (new Psr17Factory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '127.0.0.1']);

        // 发送 5 个请求，限制是 10
        for ($i = 0; $i < 5; ++$i) {
            $info = $limiter->limit($request);
            $this->assertTrue($info->isAllowed());
            $this->assertEquals(10, $info->getLimit());
            $this->assertEquals(10 - $i - 1, $info->getRemaining());
        }
    }

    public function testSlidingWindowBlocksRequestsOverLimit(): void
    {
        $storage = new CacheRateLimitStorage($this->cache);
        $limiter = new SlidingWindowRateLimiter($storage, new RequestKeyResolver('ip'), 60, 10);
        $request = (new Psr17Factory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '127.0.0.2']);

        // 发送 15 个请求，限制是 10
        $allowedCount = 0;
        $blockedCount = 0;
        for ($i = 0; $i < 15; ++$i) {
            $info = $limiter->limit($request);
            if ($info->isAllowed()) {
                ++$allowedCount;
            } else {
                ++$blockedCount;
            }
        }

        $this->assertEquals(10, $allowedCount);
        $this->assertEquals(5, $blockedCount);
    }

    public function testKeyResolverIpStrategy(): void
    {
        $resolver = new RequestKeyResolver(RequestKeyResolver::STRATEGY_IP);
        $request = $this->createRequestWithServerParams([
            'REMOTE_ADDR' => '192.168.1.100',
        ]);

        $key = $resolver->resolve($request);
        $this->assertEquals('192.168.1.100', $key);
    }

    public function testKeyResolverUserStrategy(): void
    {
        $resolver = new RequestKeyResolver(RequestKeyResolver::STRATEGY_USER);
        $request = (new Psr17Factory())
            ->createServerRequest('GET', '/')
            ->withAttribute('userIdentity', $this->createMockUser(123));

        $key = $resolver->resolve($request);
        $this->assertEquals('user:123', $key);
    }

    public function testKeyResolverPathStrategy(): void
    {
        $resolver = new RequestKeyResolver(RequestKeyResolver::STRATEGY_PATH);
        $request = (new Psr17Factory())
            ->createServerRequest('GET', '/api/users');

        $key = $resolver->resolve($request);
        $this->assertEquals('path:/api/users', $key);
    }

    public function testRateLimitInfo(): void
    {
        $info = new RateLimitInfo(true, 100, 95, 1234567890);

        $this->assertTrue($info->isAllowed());
        $this->assertEquals(100, $info->getLimit());
        $this->assertEquals(95, $info->getRemaining());
        $this->assertEquals(1234567890, $info->getReset());
    }

    private function createMockUser(int $id): object
    {
        return new class($id) {
            public function __construct(public readonly int $id)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
    }

    /**
     * 创建带有自定义服务器参数的请求.
     */
    private function createRequestWithServerParams(array $serverParams): ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('GET', '/');

        return new class($request, $serverParams) implements ServerRequestInterface {
            private array $serverParams;

            public function __construct(
                private readonly ServerRequestInterface $request,
                array $serverParams,
            ) {
                $this->serverParams = $serverParams + $request->getServerParams();
            }

            public function getServerParams(): array
            {
                return $this->serverParams;
            }

            public function getCookieParams(): array
            {
                return $this->request->getCookieParams();
            }

            public function withCookieParams(array $cookies): ServerRequestInterface
            {
                return $this->request->withCookieParams($cookies);
            }

            public function getQueryParams(): array
            {
                return $this->request->getQueryParams();
            }

            public function withQueryParams(array $query): ServerRequestInterface
            {
                return $this->request->withQueryParams($query);
            }

            public function getUploadedFiles(): array
            {
                return $this->request->getUploadedFiles();
            }

            public function withUploadedFiles(array $uploadedFiles): ServerRequestInterface
            {
                return $this->request->withUploadedFiles($uploadedFiles);
            }

            public function getParsedBody(): array|object|null
            {
                return $this->request->getParsedBody();
            }

            public function withParsedBody($data): ServerRequestInterface
            {
                return $this->request->withParsedBody($data);
            }

            public function getAttributes(): array
            {
                return $this->request->getAttributes();
            }

            public function getAttribute($name, $default = null)
            {
                return $this->request->getAttribute($name, $default);
            }

            public function withAttribute($name, $value): ServerRequestInterface
            {
                return $this->request->withAttribute($name, $value);
            }

            public function withoutAttribute($name): ServerRequestInterface
            {
                return $this->request->withoutAttribute($name);
            }

            public function getRequestTarget(): string
            {
                return $this->request->getRequestTarget();
            }

            public function withRequestTarget($requestTarget): ServerRequestInterface
            {
                return $this->request->withRequestTarget($requestTarget);
            }

            public function getMethod(): string
            {
                return $this->request->getMethod();
            }

            public function withMethod($method): ServerRequestInterface
            {
                return $this->request->withMethod($method);
            }

            public function getUri(): UriInterface
            {
                return $this->request->getUri();
            }

            public function withUri(UriInterface $uri, $preserveHost = false): ServerRequestInterface
            {
                return $this->request->withUri($uri, $preserveHost);
            }

            public function getProtocolVersion(): string
            {
                return $this->request->getProtocolVersion();
            }

            public function withProtocolVersion($version): ServerRequestInterface
            {
                return $this->request->withProtocolVersion($version);
            }

            public function getHeaders(): array
            {
                return $this->request->getHeaders();
            }

            public function hasHeader($name): bool
            {
                return $this->request->hasHeader($name);
            }

            public function getHeader($name): array
            {
                return $this->request->getHeader($name);
            }

            public function getHeaderLine($name): string
            {
                return $this->request->getHeaderLine($name);
            }

            public function withHeader($name, $value): ServerRequestInterface
            {
                return $this->request->withHeader($name, $value);
            }

            public function withAddedHeader($name, $value): ServerRequestInterface
            {
                return $this->request->withAddedHeader($name, $value);
            }

            public function withoutHeader($name): ServerRequestInterface
            {
                return $this->request->withoutHeader($name);
            }

            public function getBody(): \Psr\Http\Message\StreamInterface
            {
                return $this->request->getBody();
            }

            public function withBody(\Psr\Http\Message\StreamInterface $body): ServerRequestInterface
            {
                return $this->request->withBody($body);
            }
        };
    }
}
