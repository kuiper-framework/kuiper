<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\ReflectionAttributeInterface;
use kuiper\reflection\ReflectionClassInterface;

/**
 * Lightweight class metadata extracted from AST.
 * Contains only basic information without executing class code.
 */
class ClassMetadata implements ReflectionClassInterface
{
    private string $className;
    private string $namespace;
    private string $fileName;
    private string $type; // 'class', 'interface', 'trait'
    private ?string $parentClass;
    /** @var string[] */
    private array $interfaces;
    /** @var string[] */
    private array $traits;
    private bool $abstract;
    private bool $final;
    private bool $readonly;
    /** @var ReflectionAttributeInterface[] */
    private array $attributes;

    /**
     * @param array<string>                       $traits
     * @param array<ReflectionAttributeInterface> $attributes
     * @param array<string>                       $interfaces
     */
    public function __construct(
        string $className,
        string $namespace,
        string $fileName,
        string $type = 'class',
        ?string $parentClass = null,
        array $interfaces = [],
        array $traits = [],
        bool $abstract = false,
        bool $final = false,
        bool $readonly = false,
        array $attributes = [],
    ) {
        $this->className = $className;
        $this->namespace = $namespace;
        $this->fileName = $fileName;
        $this->type = $type;
        $this->parentClass = $parentClass;
        $this->interfaces = $interfaces;
        $this->traits = $traits;
        $this->abstract = $abstract;
        $this->final = $final;
        $this->readonly = $readonly;
        $this->attributes = $attributes;
    }

    public function getClassName(): string
    {
        return $this->getName();
    }

    public function getName(): string
    {
        return $this->className;
    }

    public function getNamespace(): string
    {
        return $this->getNamespaceName();
    }

    public function getNamespaceName(): string
    {
        return $this->namespace;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function isInterface(): bool
    {
        return 'interface' === $this->type;
    }

    public function isTrait(): bool
    {
        return 'trait' === $this->type;
    }

    public function getParentClass(): ?string
    {
        return $this->parentClass;
    }

    /**
     * @return string[]
     */
    public function getInterfaces(): array
    {
        return $this->getInterfaceNames();
    }

    /**
     * @return string[]
     */
    public function getInterfaceNames(): array
    {
        return $this->interfaces;
    }

    /**
     * @return string[]
     */
    public function getTraits(): array
    {
        return $this->getTraitNames();
    }

    /**
     * @return string[]
     */
    public function getTraitNames(): array
    {
        return $this->traits;
    }

    public function isAbstract(): bool
    {
        return $this->abstract;
    }

    public function isFinal(): bool
    {
        return $this->final;
    }

    public function isReadOnly(): bool
    {
        return $this->readonly;
    }

    public function isInstantiable(): bool
    {
        if ($this->isInterface() || $this->isTrait() || $this->isAbstract()) {
            return false;
        }

        // 如果类已加载，检查构造函数是否为 public
        $className = $this->getName();
        if (class_exists($className)) {
            $reflection = new \ReflectionClass($className);
            $constructor = $reflection->getConstructor();
            if ($constructor && !$constructor->isPublic()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return ReflectionAttributeInterface[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        if (null === $name && 0 === $flags) {
            return $this->attributes;
        }

        $attributes = $this->attributes;

        // Filter by name if provided
        if (null !== $name) {
            $attributes = array_values(array_filter($attributes, function (ReflectionAttributeInterface $attr) use ($name, $flags) {
                if (($flags & \ReflectionAttribute::IS_INSTANCEOF) === 0) {
                    // Exact name match (default behavior)
                    return $attr->getName() === $name;
                }

                // Use instanceof checking
                return $this->isInstanceOf($attr->getName(), $name);
            }));
        }

        return $attributes;
    }

    /**
     * Checks if an attribute class is instance of a parent class/interface.
     *
     * @param string $attributeClassName The attribute class name
     * @param string $parentClassName    The parent class/interface name
     *
     * @return bool
     */
    private function isInstanceOf(string $attributeClassName, string $parentClassName): bool
    {
        // Direct name match
        if ($attributeClassName === $parentClassName) {
            return true;
        }

        // Check if we need to load the class for instanceof checking
        if (!class_exists($attributeClassName, false) && !interface_exists($attributeClassName, false)) {
            try {
                // Load the attribute class file
                $this->loadClass($attributeClassName);
            } catch (\Throwable $e) {
                // If we can't load it, we can't check instanceof
                return false;
            }
        }

        // Use instanceof check
        return is_subclass_of($attributeClassName, $parentClassName, true);
    }

    /**
     * Loads a class by its name.
     *
     * @param string $className
     *
     * @throws \ReflectionException
     */
    private function loadClass(string $className): void
    {
        if (class_exists($className, false) || interface_exists($className, false)) {
            return;
        }

        // Try to find the class file using autoload
        if (!class_exists($className, true) && !interface_exists($className, true)) {
            throw new \ReflectionException("Class '{$className}' not found");
        }
    }

    /**
     * Checks if class has a specific attribute.
     *
     * @param string $attributeName Fully qualified attribute class name
     *
     * @return bool true if the class has the attribute, false otherwise
     */
    public function hasAttribute(string $attributeName): bool
    {
        foreach ($this->attributes as $attr) {
            if ($attr->getName() === $attributeName) {
                return true;
            }
        }

        return false;
    }

    /**
     * Converts to ReflectionClass lazily.
     * This is the ONLY point where class is actually loaded.
     */
    public function toReflectionClass(): \ReflectionClass
    {
        // Load the class file first
        if (!class_exists($this->className, false) && !interface_exists($this->className, false) && !trait_exists($this->className, false)) {
            require_once $this->fileName;
        }

        /** @var class-string $className */
        $className = $this->className;

        return new \ReflectionClass($className);
    }

    /**
     * Serializes to array for caching.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'className' => $this->className,
            'namespace' => $this->namespace,
            'fileName' => $this->fileName,
            'type' => $this->type,
            'parentClass' => $this->parentClass,
            'interfaces' => $this->interfaces,
            'traits' => $this->traits,
            'abstract' => $this->abstract,
            'final' => $this->final,
            'readonly' => $this->readonly,
            'attributes' => array_map(fn (ReflectionAttributeInterface $attr) => $attr->toArray(), $this->attributes),
        ];
    }

    /**
     * Creates from cached array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $attributes = [];
        if (isset($data['attributes']) && is_array($data['attributes'])) {
            foreach ($data['attributes'] as $attrData) {
                if (is_array($attrData)) {
                    $attributes[] = AttributeMetadata::fromArray($attrData);
                }
            }
        }

        $className = $data['className'] ?? '';
        $namespace = $data['namespace'] ?? '';
        $fileName = $data['fileName'] ?? '';
        $type = $data['type'] ?? 'class';
        $parentClass = $data['parentClass'] ?? null;
        $interfaces = $data['interfaces'] ?? [];
        $traits = $data['traits'] ?? [];

        return new self(
            is_string($className) ? $className : '',
            is_string($namespace) ? $namespace : '',
            is_string($fileName) ? $fileName : '',
            is_string($type) ? $type : 'class',
            is_string($parentClass) ? $parentClass : null,
            is_array($interfaces) ? array_values(array_filter($interfaces, 'is_string')) : [],
            is_array($traits) ? array_values(array_filter($traits, 'is_string')) : [],
            true === ($data['abstract'] ?? false),
            true === ($data['final'] ?? false),
            true === ($data['readonly'] ?? false),
            $attributes
        );
    }
}
