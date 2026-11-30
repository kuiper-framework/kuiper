<?php

declare(strict_types=1);

namespace kuiper\reflection;

use Composer\Autoload\ClassLoader;
use kuiper\reflection\analysis\ClassMetadata;
use kuiper\reflection\analysis\StaticClassAnalyzer;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ReflectionNamespace implements LoggerAwareInterface
{
    use LoggerAwareTrait;
    /**
     * @var array<string, array<string, ReflectionClassInterface>>
     */
    private array $localCache = [];

    /**
     * @var CacheItemPoolInterface|null
     */
    private ?CacheItemPoolInterface $cache;

    private StaticClassAnalyzer $staticAnalyzer;

    /**
     * @var array<string, array<string, true>>
     */
    private array $namespaceDirs = [];

    public function __construct(
        ClassLoader $classLoader,
        ?CacheItemPoolInterface $cache = null,
        ?StaticClassAnalyzer $staticAnalyzer = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->cache = $cache;
        $this->staticAnalyzer = $staticAnalyzer ?? new StaticClassAnalyzer();
        $this->logger = $logger ?? new NullLogger();

        $prefixes = $classLoader->getPrefixesPsr4();
        if (is_array($prefixes)) {
            foreach ($prefixes as $namespace => $dirs) {
                if (is_array($dirs)) {
                    foreach ($dirs as $dir) {
                        $this->register($namespace, $dir);
                    }
                }
            }
        }
    }

    /**
     * Registers directory for the namespace.
     *
     * @param string $namespace
     * @param string $dir
     *
     * @return static
     */
    public function register(string $namespace, string $dir): static
    {
        $namespace = $this->normalizeNamespace($namespace);
        $this->namespaceDirs[$namespace][$dir] = true;

        return $this;
    }

    private function normalizeNamespace(string $namespace): string
    {
        return trim($namespace, '\\').'\\';
    }

    /**
     * @param array<mixed> $namespaces
     *
     * @return array<int, string>
     */
    private function getSourcePaths(array $namespaces): array
    {
        $dirs = [];
        foreach ($namespaces as $namespace) {
            if (!is_string($namespace)) {
                continue;
            }
            $namespace = $this->normalizeNamespace($namespace);

            // Find all matching prefixes for this namespace
            foreach ($this->namespaceDirs as $prefix => $prefixDirs) {
                if (!empty($prefix) && str_starts_with($namespace, $prefix)) {
                    // Build directories for all matching prefixes
                    foreach (array_keys($prefixDirs) as $dir) {
                        $dir .= '/'.str_replace('\\', '/', substr($namespace, \strlen($prefix)));
                        // Only return existing directories
                        if (is_dir($dir)) {
                            $dirs[] = $dir;
                            $this->logger?->debug("Resolved namespace {$namespace} to directory '{$dir}'");
                        }
                    }
                }
            }
        }
        $this->logger?->debug('Source paths for namespaces', ['namespaces' => $namespaces, 'dirs' => $dirs, 'namespaceDirs' => $this->namespaceDirs]);

        return $dirs;
    }

    /**
     * Gets class metadata for the specified namespaces (static analysis, zero code execution).
     *
     * @param string[] $namespaces List of namespaces
     *
     * @return array<string, ReflectionClassInterface>
     */
    public function getClasses(array $namespaces): array
    {
        $directories = $this->getSourcePaths($namespaces);
        $id = hash('sha256', implode("\0", $directories));

        if (isset($this->localCache[$id])) {
            return $this->localCache[$id];
        }

        // Check file cache
        if (null !== $this->cache) {
            $cached = $this->getMetadataFromFileCache($id, $directories);
            if (null !== $cached) {
                $this->localCache[$id] = $cached;

                return $cached;
            }
        }

        // Execute static analysis
        $analyzer = $this->staticAnalyzer;
        /** @var array<string, ReflectionClassInterface> */
        $classes = [];

        foreach ($directories as $dir) {
            $path = realpath($dir);
            if (false === $path) {
                continue;
            }

            $found = $analyzer->analyzeDirectory($path);
            $classes = array_merge($classes, $found);
        }

        // Save to cache
        $this->localCache[$id] = $classes;

        if (null !== $this->cache) {
            $this->saveMetadataToFileCache($id, $classes, $directories);
        }

        return $classes;
    }

    /**
     * Gets class metadata from file cache.
     *
     * @param string   $cacheKey    Cache key
     * @param string[] $directories List of directories
     *
     * @return array<string, ReflectionClassInterface>|null Cached data, null if cache is invalid or not exists
     */
    private function getMetadataFromFileCache(string $cacheKey, array $directories): ?array
    {
        if (null === $this->cache) {
            return null;
        }
        $item = $this->cache->getItem($cacheKey);
        if (!$item->isHit()) {
            return null;
        }

        /** @var array<string, mixed> $cached */
        $cached = $item->get();

        // Check if file signatures have changed
        if (isset($cached['signatures'])) {
            $currentSignatures = $this->getFileSignatures($directories);
            if ($cached['signatures'] !== $currentSignatures) {
                // Files have changed, delete cache
                $this->cache->deleteItem($cacheKey);

                return null;
            }
        }

        // Rebuild ClassMetadata objects，键必须保持为 class-string：
        // ComponentScanner 直接把键当作类名使用
        if (isset($cached['metadata']) && is_array($cached['metadata'])) {
            $metadata = [];
            foreach ($cached['metadata'] as $className => $data) {
                if (!is_string($className) || !is_array($data)) {
                    continue;
                }
                $normalized = [];
                foreach ($data as $key => $value) {
                    if (is_string($key)) {
                        $normalized[$key] = $value;
                    }
                }
                $metadata[$className] = ClassMetadata::fromArray($normalized);
            }

            return $metadata;
        }

        return null;
    }

    /**
     * Saves class metadata to file cache.
     *
     * @param string                                  $cacheKey    Cache key
     * @param array<string, ReflectionClassInterface> $classes     List of class metadata
     * @param string[]                                $directories List of directories
     * @param int                                     $ttl         Cache TTL in seconds, default 1 hour
     */
    private function saveMetadataToFileCache(string $cacheKey, array $classes, array $directories, int $ttl = 3600): void
    {
        if (null === $this->cache) {
            return;
        }
        $this->cache->save(
            $this->cache->getItem($cacheKey)
                ->set([
                    'metadata' => array_map(fn ($m) => $m->toArray(), $classes),
                    'signatures' => $this->getFileSignatures($directories),
                    'timestamp' => time(),
                ])
                ->expiresAfter($ttl)
        );
    }

    /**
     * Gets signatures of all PHP files in directories (for cache invalidation).
     *
     * @param string[] $directories List of directories
     *
     * @return array        Mapping from file path to modification time
     * @return array<mixed>
     */
    private function getFileSignatures(array $directories): array
    {
        $signatures = [];

        foreach ($directories as $dir) {
            $path = realpath($dir);
            if (false === $path) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->isFile() && 'php' === $file->getExtension()) {
                    $signatures[$file->getPathname()] = $file->getMTime();
                }
            }
        }

        ksort($signatures);

        return $signatures;
    }
}
