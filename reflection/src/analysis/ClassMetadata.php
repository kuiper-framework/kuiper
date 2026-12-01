<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\exception\ClassNotFoundException;
use kuiper\reflection\ReflectionAttributeInterface;
use kuiper\reflection\ReflectionClassInterface;

/**
 * Lightweight class metadata extracted from AST.
 * Contains only basic information without executing class code.
 *
 * 例外：getAttributes(..., IS_INSTANCEOF) 会按需 autoload 属性类以判断
 * 继承关系（见 isInstanceOf）；isInstantiable 只对已加载类检查构造器
 * 可见性，不主动加载。
 */
class ClassMetadata implements ReflectionClassInterface
{
    public const TYPE_CLASS = 'class';
    public const TYPE_INTERFACE = 'interface';
    public const TYPE_TRAIT = 'trait';

    private string $className;
    private string $namespace;
    private string $fileName;
    /** @var self::TYPE_* */
    private string $type;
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
     * @param self::TYPE_*                        $type
     */
    public function __construct(
        string $className,
        string $namespace,
        string $fileName,
        string $type = self::TYPE_CLASS,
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

    /**
     * @deprecated 0.9 使用 {@see getName()}
     */
    public function getClassName(): string
    {
        return $this->getName();
    }

    public function getName(): string
    {
        return $this->className;
    }

    /**
     * @deprecated 0.9 使用 {@see getNamespaceName()}
     */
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

    /**
     * @return self::TYPE_*
     */
    public function getType(): string
    {
        return $this->type;
    }

    public function isInterface(): bool
    {
        return self::TYPE_INTERFACE === $this->type;
    }

    public function isTrait(): bool
    {
        return self::TYPE_TRAIT === $this->type;
    }

    public function getParentClass(): ?string
    {
        return $this->parentClass;
    }

    /**
     * @return string[]
     *
     * @deprecated 0.9 使用 {@see getInterfaceNames()}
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
     *
     * @deprecated 0.9 使用 {@see getTraitNames()}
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

        // 只对已加载的类补充构造器可见性检查（autoload=false），
        // 保持"静态分析不执行类代码"的承诺；未加载类的构造器可见性
        // 由调用方在 toReflectionClass() 之后判断
        $className = $this->getName();
        if (class_exists($className, false)) {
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
    /**
     * 判断属性类是否继承自指定类/实现指定接口.
     *
     * 注意：属性类未加载时会通过 autoload 加载（会执行类文件），
     * 这是 IS_INSTANCEOF 属性过滤的固有代价——继承链无法只靠当前
     * 类的 AST 元数据得知。调用方要求零加载时应避免使用 IS_INSTANCEOF。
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
            } catch (\ReflectionException $e) {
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
     *
     * @throws ClassNotFoundException 源文件未知（如 fromArray 兜底出空文件名）时
     */
    public function toReflectionClass(): \ReflectionClass
    {
        // Load the class file first
        if (!class_exists($this->className, false) && !interface_exists($this->className, false) && !trait_exists($this->className, false)) {
            if ('' === $this->fileName) {
                // require_once '' 会以当前文件为目标，静默"加载"错误的文件
                throw new ClassNotFoundException("Cannot load '{$this->className}': source file unknown");
            }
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
        $type = $data['type'] ?? self::TYPE_CLASS;
        $parentClass = $data['parentClass'] ?? null;
        $interfaces = $data['interfaces'] ?? [];
        $traits = $data['traits'] ?? [];

        return new self(
            is_string($className) ? $className : '',
            is_string($namespace) ? $namespace : '',
            is_string($fileName) ? $fileName : '',
            is_string($type) && in_array($type, [self::TYPE_CLASS, self::TYPE_INTERFACE, self::TYPE_TRAIT], true) ? $type : self::TYPE_CLASS,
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
