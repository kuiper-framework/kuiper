<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

/**
 * Value object containing parsed use statements from a PHP file.
 * Immutable and serializable for caching.
 */
class UseStatementMap
{
    /**
     * @param array<string, string> $classes   Alias -> FQCN mapping (e.g., 'UserModel' => 'App\Models\User')
     * @param array<string, string> $functions Alias -> FQN mapping
     * @param array<string, string> $constants Alias -> FQN mapping
     * @param string                $namespace File namespace
     */
    public function __construct(
        private readonly array $classes,
        private readonly array $functions,
        private readonly array $constants,
        private readonly string $namespace,
    ) {
    }

    /**
     * Resolves a class name to FQCN.
     *
     * @param string $className The class name to resolve (can be relative or fully qualified)
     *
     * @return string Fully qualified class name
     */
    public function resolveClass(string $className): string
    {
        return $this->doResolveClass($className, true);
    }

    /**
     * Resolves a class name to FQCN without namespace fallback.
     *
     * @param string $className The class name to resolve (can be relative or fully qualified)
     *
     * @return string Fully qualified class name
     */
    public function resolveClassWithoutFallback(string $className): string
    {
        return $this->doResolveClass($className, false);
    }

    private function doResolveClass(string $className, bool $withFallbackNamespace): string
    {
        // Already fully qualified
        if (str_starts_with($className, '\\')) {
            return substr($className, 1);
        }

        // Check if it's a simple alias
        if (isset($this->classes[$className])) {
            return $this->classes[$className];
        }

        // Check if it's a namespaced alias (e.g., 'Models\User')
        if (str_contains($className, '\\')) {
            $parts = explode('\\', $className, 2);
            $prefix = $parts[0];
            if (isset($this->classes[$prefix])) {
                return $this->classes[$prefix].'\\'.$parts[1];
            }
        }

        // Fallback: prepend current namespace
        if ($withFallbackNamespace && $this->namespace) {
            return $this->namespace.'\\'.$className;
        }

        return $className;
    }

    /**
     * Checks if a class alias exists.
     */
    public function hasClassAlias(string $alias): bool
    {
        return isset($this->classes[$alias]);
    }

    /**
     * Gets all class aliases.
     *
     * @return array<string, string>
     */
    public function getClassAliases(): array
    {
        return $this->classes;
    }

    /**
     * Gets the file namespace.
     */
    public function getNamespace(): string
    {
        return $this->namespace;
    }

    /**
     * Serializes to array for caching.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'classes' => $this->classes,
            'functions' => $this->functions,
            'constants' => $this->constants,
            'namespace' => $this->namespace,
        ];
    }

    /**
     * Creates from cached array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $namespace = $data['namespace'] ?? '';

        return new self(
            self::normalizeMap($data['classes'] ?? []),
            self::normalizeMap($data['functions'] ?? []),
            self::normalizeMap($data['constants'] ?? []),
            is_string($namespace) ? $namespace : ''
        );
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeMap(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Creates an empty map for files without use statements.
     */
    public static function empty(string $namespace = ''): self
    {
        return new self([], [], [], $namespace);
    }
}
