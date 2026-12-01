<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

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
        $this->logger = new NullLogger();
        $this->propagateLogger();
    }

    /**
     * {@inheritdoc}
     *
     * 注入 logger 时同步透传给内部 parser：解析失败的告警只在 parser 侧记录，
     * 不透传则告警被 parser 的 NullLogger 吞掉（真实装配路径）.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
        $this->propagateLogger();
    }

    private function propagateLogger(): void
    {
        // parser 实现 LoggerAwareInterface（类型由属性声明保证）；
        // trait 的 logger 可空，未注入时用 NullLogger 兜底
        $this->parser->setLogger($this->logger ?? new NullLogger());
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
