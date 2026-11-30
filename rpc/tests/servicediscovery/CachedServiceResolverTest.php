<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\servicediscovery;

use kuiper\cache\ArrayCache;
use kuiper\rpc\message\ServiceLocatorInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\servicediscovery\CachedServiceResolver;
use kuiper\rpc\servicediscovery\ServiceEndpoint;
use kuiper\rpc\servicediscovery\ServiceResolverInterface;
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;

class CachedServiceResolverTest extends TestCase
{
    public function testResolvedEndpointIsCached(): void
    {
        $underlying = new CountingResolver([
            new Endpoint('tcp', '10.0.0.1', 8080),
        ]);
        $resolver = new CachedServiceResolver($underlying, new ArrayCache());

        $locator = new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0');
        $first = $resolver->resolve($locator);
        $second = $resolver->resolve($locator);

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        // 第二次解析命中缓存，底层解析器只被调用一次
        $this->assertSame(1, $underlying->calls);
    }

    public function testCacheKeyIsPsr16Safe(): void
    {
        $underlying = new CountingResolver([
            new Endpoint('tcp', '10.0.0.1', 8080),
        ]);
        $cache = new ArrayCache();
        $resolver = new CachedServiceResolver($underlying, $cache);

        $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        // PSR-16 不允许 `:` 等保留字符，定位器字符串需要清洗后作为键
        $cached = $cache->get('kuiper.servicediscovery.demo-demo.DemoService-1.0');
        $this->assertInstanceOf(ServiceEndpoint::class, $cached);
    }

    public function testNegativeResultIsCached(): void
    {
        $underlying = new CountingResolver([]);
        $resolver = new CachedServiceResolver($underlying, new ArrayCache());

        $locator = new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0');
        $this->assertNull($resolver->resolve($locator));
        $this->assertNull($resolver->resolve($locator));

        $this->assertSame(1, $underlying->calls);
    }

    public function testExpiredEntryTriggersResolveAgain(): void
    {
        $now = 1000;
        $cache = new ArrayCache(60, 256, 0.6, static function () use (&$now) {
            return $now;
        });
        $underlying = new CountingResolver([
            new Endpoint('tcp', '10.0.0.1', 8080),
        ]);
        $resolver = new CachedServiceResolver($underlying, $cache, 1);

        $locator = new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0');
        $resolver->resolve($locator);
        $resolver->resolve($locator);
        $this->assertSame(1, $underlying->calls);

        // 时间推进超过 TTL 后，重新调用底层解析器
        $now = 1002;
        $resolver->resolve($locator);
        $this->assertSame(2, $underlying->calls);
    }

    public function testInvalidateForcesResolveAgain(): void
    {
        $underlying = new CountingResolver([
            new Endpoint('tcp', '10.0.0.1', 8080),
        ]);
        $resolver = new CachedServiceResolver($underlying, new ArrayCache());
        $locator = new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0');

        $resolver->resolve($locator);
        $resolver->invalidate($locator);
        $resolver->resolve($locator);

        $this->assertSame(2, $underlying->calls);
    }

    public function testTtlIsPassedToCacheBackend(): void
    {
        $cache = new RecordingCache();

        $resolver = new CachedServiceResolver(new CountingResolver([]), $cache, 30);
        $resolver->resolve(new ServiceLocatorImpl('demo.DemoService', 'demo', '1.0'));

        $this->assertSame(30, $cache->lastTtl);
    }
}

/**
 * 记录调用次数的假解析器：候选为空时返回 null（解析失败）.
 */
class CountingResolver implements ServiceResolverInterface
{
    public int $calls = 0;

    /**
     * @var list<Endpoint>
     */
    private array $endpoints;

    /**
     * @param list<Endpoint> $endpoints
     */
    public function __construct(array $endpoints)
    {
        $this->endpoints = $endpoints;
    }

    public function resolve(ServiceLocatorInterface $serviceLocator): ?ServiceEndpoint
    {
        ++$this->calls;

        return [] === $this->endpoints ? null : new ServiceEndpoint($this->endpoints);
    }
}

/**
 * 记录 set() 参数的 PSR-16 缓存测试替身.
 */
class RecordingCache implements \Psr\SimpleCache\CacheInterface
{
    public ?int $lastTtl = null;

    /**
     * @var array<string, mixed>
     */
    public array $values = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return \array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        $this->lastTtl = $ttl instanceof \DateInterval ? null : $ttl;
        $this->values[$key] = $value;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->values[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    /**
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete((string) $key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->values);
    }
}
