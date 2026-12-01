<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\ReflectionClassInterface;
use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Static class analyzer using PHP-Parser AST.
 * Extracts class information without executing code.
 */
class StaticClassAnalyzer
{
    private const AST_CACHE_VERSION = 'v1';
    private const ALLOWED_EXTENSIONS = ['php'];

    private Parser $parser;
    private LoggerInterface $logger;
    private ?CacheItemPoolInterface $astCache;
    private ?string $allowedBasePath;

    public function __construct(
        ?Parser $parser = null,
        ?LoggerInterface $logger = null,
        ?CacheItemPoolInterface $astCache = null,
        ?string $allowedBasePath = null,
    ) {
        $this->parser = $parser ?? $this->createDefaultParser();
        $this->logger = $logger ?? new NullLogger();
        $this->astCache = $astCache;
        $this->allowedBasePath = $allowedBasePath;
    }

    /**
     * Analyzes a single PHP file and extracts class metadata.
     *
     * @param string $filePath Absolute path to PHP file
     *
     * @return array<int, ReflectionClassInterface> Array of class metadata (empty if parse fails)
     */
    public function analyzeFile(string $filePath): array
    {
        // Validate and sanitize file path to prevent path traversal attacks
        $realPath = realpath($filePath);
        if (false === $realPath) {
            $this->logger->warning('File does not exist or path is invalid', ['path' => $filePath]);

            return [];
        }

        // Ensure path is within allowed base directory if configured
        if (null !== $this->allowedBasePath) {
            // 必须按目录边界匹配：裸前缀 strpos 会让 /app/src-evil 通过 /app/src 的白名单
            $basePath = rtrim($this->allowedBasePath, '/').'/';
            if (!str_starts_with($realPath, $basePath)) {
                $this->logger->error('File path outside allowed directory', [
                    'path' => $filePath,
                    'realPath' => $realPath,
                    'allowedBasePath' => $this->allowedBasePath,
                ]);

                throw new \InvalidArgumentException(sprintf('File path "%s" is outside allowed directory "%s"', $filePath, $this->allowedBasePath));
            }
        }

        // Validate file extension
        $extension = pathinfo($realPath, PATHINFO_EXTENSION);
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            $this->logger->error('Invalid file extension', [
                'path' => $filePath,
                'extension' => $extension,
                'allowed' => self::ALLOWED_EXTENSIONS,
            ]);

            throw new \InvalidArgumentException(sprintf('Only files with extensions %s are allowed, got "%s"', implode(', ', self::ALLOWED_EXTENSIONS), $extension));
        }

        $fileHash = $this->getFileHash($realPath);

        // Try AST cache if available
        if ($this->astCache) {
            $cached = $this->getFromAstCache($realPath, $fileHash);
            if (is_array($cached)) {
                /** @var array<int, ReflectionClassInterface> $cached */
                return $cached;
            }
        }

        // Read and parse file
        $code = file_get_contents($realPath);
        if (false === $code) {
            $this->logger->error('Failed to read file', ['path' => $realPath]);

            return [];
        }

        try {
            $ast = $this->parser->parse($code);
            if (null === $ast) {
                $this->logger->warning('Empty AST', ['path' => $filePath]);

                return [];
            }

            // Traverse AST and extract class info
            $traverser = new NodeTraverser();
            $visitor = new ClassNodeVisitor($realPath);
            $traverser->addVisitor($visitor);
            $traverser->traverse($ast);

            /** @var array<int, ClassMetadata> $classes */
            $classes = $visitor->getClasses();

            // Cache the result
            if ($this->astCache && !empty($classes)) {
                $this->saveToAstCache($realPath, $fileHash, $classes);
            }

            return $classes;
        } catch (Error $e) {
            $this->logger->error('Parse error', [
                'path' => $realPath,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Analyzes all PHP files in a directory recursively.
     *
     * @param string $directory Absolute path to directory
     *
     * @return array<string, ReflectionClassInterface> Map of fully qualified class names to metadata
     */
    public function analyzeDirectory(string $directory): array
    {
        $classes = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isFile() && 'php' === $file->getExtension()) {
                $filePath = $file->getPathname();
                foreach ($this->analyzeFile($filePath) as $metadata) {
                    $classes[$metadata->getName()] = $metadata;
                }
            }
        }

        return $classes;
    }

    private function createDefaultParser(): Parser
    {
        $factory = new ParserFactory();

        // Use PHP 8.1 parser for maximum compatibility
        return $factory->createForVersion(PhpVersion::fromComponents(8, 1));
    }

    private function getFileHash(string $filePath): string
    {
        return hash('sha256', file_get_contents($filePath) ?: '');
    }

    /**
     * @return array<mixed>
     */
    private function getFromAstCache(string $filePath, string $fileHash): ?array
    {
        if (null === $this->astCache) {
            return null;
        }
        $cacheKey = self::AST_CACHE_VERSION.':ast:'.$fileHash;
        $item = $this->astCache->getItem($cacheKey);

        if (!$item->isHit()) {
            return null;
        }

        /** @var array<string, mixed> $cached */
        $cached = $item->get();

        // Validate file still matches
        if (!isset($cached['fileName']) || $cached['fileName'] !== $filePath) {
            return null;
        }

        // Reconstruct ClassMetadata objects
        $classes = [];
        $cachedClasses = $cached['classes'] ?? [];
        if (is_array($cachedClasses)) {
            foreach ($cachedClasses as $data) {
                if (!is_array($data)) {
                    continue;
                }
                $normalized = [];
                foreach ($data as $key => $value) {
                    if (is_string($key)) {
                        $normalized[$key] = $value;
                    }
                }
                $classes[] = ClassMetadata::fromArray($normalized);
            }
        }

        return $classes;
    }

    /**
     * @param array<int, ClassMetadata> $classes
     */
    private function saveToAstCache(string $filePath, string $fileHash, array $classes): void
    {
        $cacheKey = self::AST_CACHE_VERSION.':ast:'.$fileHash;

        $data = [
            'fileName' => $filePath,
            'fileHash' => $fileHash,
            'classes' => array_map(fn ($m) => $m->toArray(), $classes),
            'timestamp' => time(),
        ];

        if (null === $this->astCache) {
            return;
        }
        $this->astCache->save(
            $this->astCache->getItem($cacheKey)
                ->set($data)
                ->expiresAfter(86400) // 24 hours
        );
    }
}
