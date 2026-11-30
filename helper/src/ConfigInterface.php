<?php

declare(strict_types=1);

namespace kuiper\helper;

interface ConfigInterface
{
    /**
     * Finds an entry.
     *
     * @param string $key     identifier of the entry to look for
     * @param mixed  $default the default value
     *
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Set a value.
     *
     * @param string $key   identifier of the entry to set
     * @param mixed  $value the value to set
     */
    public function set(string $key, mixed $value): void;

    /**
     * Gets an integer value from the configuration.
     */
    public function getInt(string $key, int $default = 0): int;

    /**
     * Gets a float value from the configuration.
     */
    public function getFloat(string $key, float $default = 0.0): float;

    /**
     * Gets a boolean value from the configuration.
     */
    public function getBool(string $key, bool $default = false): bool;

    /**
     * Gets a string value from the configuration.
     */
    public function getString(string $key, string $default = ''): string;

    /**
     * Returns true if the entry exists.
     * Returns false otherwise.
     *
     * @param string $key identifier of the entry to look for
     */
    public function has(string $key): bool;

    /**
     * Merge other config, overwrite existing keys.
     *
     * @param array<mixed> $other
     */
    public function replace(array $other): void;

    /**
     * Merge other config, keep existing keys.
     *
     * @param array<mixed> $other
     */
    public function merge(array $other): void;

    /**
     * Merge other config when key not exists.
     *
     * @param array<mixed> $other
     */
    public function mergeWhenAbsent(array $other): void;
}
