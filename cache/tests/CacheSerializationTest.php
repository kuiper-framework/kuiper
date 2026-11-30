<?php

declare(strict_types=1);

namespace kuiper\cache;

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\SwooleTableCache;
use PHPUnit\Framework\TestCase;

class CacheSerializationTest extends TestCase
{
    public function testEphemeralAllowsObjectsByDefault(): void
    {
        $pool = new CacheItemPool(new Ephemeral());
        $item = $pool->getItem('object');
        $item->set(new CacheSerializationDto(42));
        $pool->save($item);

        $cached = $pool->getItem('object')->get();
        $this->assertInstanceOf(CacheSerializationDto::class, $cached);
        $this->assertSame(42, $cached->value);
    }

    public function testEphemeralSupportsAllowedClassesWhitelist(): void
    {
        $pool = new CacheItemPool(new Ephemeral([
            'serialize' => true,
            'allowed_classes' => [CacheSerializationDto::class],
        ]));
        $item = $pool->getItem('object');
        $item->set(new CacheSerializationDto(7));
        $pool->save($item);

        $cached = $pool->getItem('object')->get();
        $this->assertInstanceOf(CacheSerializationDto::class, $cached);
        $this->assertSame(7, $cached->value);
    }

    public function testSwooleTableCacheAllowsObjectsByDefault(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('swoole extension is required');
        }

        $cache = new SwooleTableCache();
        $cache->set('object', new CacheSerializationDto(99));

        $cached = $cache->get('object');
        $this->assertInstanceOf(CacheSerializationDto::class, $cached);
        $this->assertSame(99, $cached->value);
    }
}

class CacheSerializationDto
{
    public function __construct(public int $value)
    {
    }
}
