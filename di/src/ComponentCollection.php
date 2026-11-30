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

namespace kuiper\di;

final class ComponentCollection
{
    /**
     * Singleton instance for backwards compatibility with static methods.
     */
    private static ?self $instance = null;

    /**
     * Instance-level component storage.
     *
     * @var array<string, array<string, Component>>
     */
    private array $components = [];

    /**
     * Instance-level cache for instanceof queries.
     *
     * @var array<string, Component[]>
     */
    private array $instanceOfCache = [];

    /**
     * Get the singleton instance (creates if doesn't exist).
     */
    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function setInstance(self $instance): void
    {
        self::$instance = $instance;
    }

    /**
     * Reset the singleton instance.
     * Useful for test isolation.
     */
    public static function clearInstance(): void
    {
        self::$instance = null;
    }

    public static function clear(?string $annotationClass = null): void
    {
        self::getInstance()->clearComponents($annotationClass);
    }

    public static function register(Component $component): void
    {
        self::getInstance()->addComponent($component);
    }

    /**
     * @return Component[] all annotation objects
     */
    public static function getComponents(string $componentClass, int $flags = 0): array
    {
        return self::getInstance()->get($componentClass, $flags);
    }

    /**
     * Instance method to add a component.
     */
    public function addComponent(Component $component): void
    {
        $this->components[get_class($component->getComponentAttribute())][$component->getComponentClass()->getName()] = $component;
        // Clear instance cache when a new component is added
        $this->instanceOfCache = [];
    }

    /**
     * @return array<mixed>
     */
    /**
     * @return Component[]
     */
    private function resolveInstanceOf(string $componentClass): array
    {
        if (isset($this->instanceOfCache[$componentClass])) {
            return $this->instanceOfCache[$componentClass];
        }
        $result = [];
        foreach ($this->components as $attributeClass => $components) {
            foreach ($components as $className => $component) {
                if ($component->getComponentAttribute() instanceof $componentClass) {
                    $result[] = $component;
                }
            }
        }

        return $this->instanceOfCache[$componentClass] = $result;
    }

    /**
     * get components by attribute class name.
     *
     * @return Component[]
     */
    public function get(string $componentClass, int $flags = 0): array
    {
        if (($flags & \ReflectionAttribute::IS_INSTANCEOF) !== 0) {
            return $this->resolveInstanceOf($componentClass);
        }

        $components = $this->components[$componentClass] ?? [];

        /** @var array<int, Component> $components */
        return array_values($components);
    }

    /**
     * Check if this instance has any components.
     */
    public function hasComponents(): bool
    {
        return !empty($this->components);
    }

    public function hasComponentsOf(string $componentClass, int $flags = 0): bool
    {
        if (($flags & \ReflectionAttribute::IS_INSTANCEOF) !== 0) {
            // Use cache for instanceof queries
            return !empty($this->resolveInstanceOf($componentClass));
        }

        return !empty($this->components[$componentClass]);
    }

    /**
     * Instance method to clear components.
     * Clears all components and cache, or only components for a specific annotation class.
     */
    public function clearComponents(?string $annotationClass = null): void
    {
        if (null === $annotationClass) {
            $this->components = [];
            $this->instanceOfCache = [];
        } else {
            unset($this->components[$annotationClass]);
            // Clear all instanceof cache when a specific class is cleared
            // as we don't know which cached entries might be affected
            $this->instanceOfCache = [];
        }
    }
}
