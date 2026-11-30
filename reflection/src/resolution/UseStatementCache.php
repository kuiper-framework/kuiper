<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * Caches parsed use statements to avoid reparsing files.
 */
class UseStatementCache implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const CACHE_VERSION = 'v1';
    private const CACHE_TTL = 3600; // 1 hour

    private ?CacheItemPoolInterface $cache;
    private UseStatementParser $parser;

    /** @var array<string, UseStatementMap> */
    private array $memoryCache = [];

    public function __construct(
        ?CacheItemPoolInterface $cache = null,
        ?UseStatementParser $parser = null,
    ) {
        $this->cache = $cache;
        $this->parser = $parser ?? new UseStatementParser();
    }

    /**
     * Gets use statements for a file, using cache if available.
     */
    public function getUseStatements(string $filePath): UseStatementMap
    {
        // Check memory cache first
        if (isset($this->memoryCache[$filePath])) {
            return $this->memoryCache[$filePath];
        }

        // Check persistent cache if available
        if (null !== $this->cache) {
            $cached = $this->getFromPersistentCache($filePath);
            if (null !== $cached) {
                $this->memoryCache[$filePath] = $cached;

                return $cached;
            }
        }

        // Parse file
        $useStatementMap = $this->parser->parseFile($filePath);
        $this->memoryCache[$filePath] = $useStatementMap;

        // Save to persistent cache
        if (null !== $this->cache) {
            $this->saveToPersistentCache($filePath, $useStatementMap);
        }

        return $useStatementMap;
    }

    /**
     * Clears memory cache.
     */
    public function clearMemoryCache(): void
    {
        $this->memoryCache = [];
    }

    private function getFromPersistentCache(string $filePath): ?UseStatementMap
    {
        if (null === $this->cache) {
            return null;
        }
        $cacheKey = $this->getCacheKey($filePath);
        $item = $this->cache->getItem($cacheKey);

        if (!$item->isHit()) {
            return null;
        }

        /** @var array<string, mixed> $cached */
        $cached = $item->get();

        // Validate file hasn't changed
        if (!file_exists($filePath)) {
            $this->cache->deleteItem($cacheKey);

            return null;
        }

        if (isset($cached['fileMTime']) && filemtime($filePath) > $cached['fileMTime']) {
            $this->cache->deleteItem($cacheKey);

            return null;
        }

        $map = $cached['map'] ?? [];

        return UseStatementMap::fromArray(is_array($map) ? $map : []);
    }

    private function saveToPersistentCache(
        string $filePath,
        UseStatementMap $map,
    ): void {
        if (null === $this->cache) {
            return;
        }
        $cacheKey = $this->getCacheKey($filePath);

        $data = [
            'map' => $map->toArray(),
            'fileMTime' => filemtime($filePath),
            'version' => self::CACHE_VERSION,
        ];

        try {
            $this->cache->save(
                $this->cache->getItem($cacheKey)
                    ->set($data)
                    ->expiresAfter(self::CACHE_TTL)
            );
        } catch (\Throwable $e) {
            $this->logger?->warning('Failed to cache use statements', [
                'file' => $filePath,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function getCacheKey(string $filePath): string
    {
        return self::CACHE_VERSION.':use:'.hash('sha256', $filePath);
    }
}
