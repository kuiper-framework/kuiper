<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\exception\InvalidTokenException;
use kuiper\reflection\ReflectionClassInterface;
use kuiper\reflection\resolution\UseStatementCollector;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeVisitorAbstract;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * AST visitor to extract class information.
 */
class ClassNodeVisitor extends NodeVisitorAbstract
{
    private string $currentNamespace = '';
    private string $currentFile = '';
    /** 当前正在提取的类（self::class / static::class 的解析目标） */
    private string $currentClass = '';
    /** 当前类的父类（parent::class 的解析目标），无父类时为 null */
    private ?string $currentParent = null;
    /** @var ReflectionClassInterface[] */
    private array $classes = [];
    /** @var array<string, string> Map of alias => fully qualified name */
    private array $useStatements = [];
    private LoggerInterface $logger;

    public function __construct(string $fileName = '', ?LoggerInterface $logger = null)
    {
        $this->currentFile = $fileName;
        $this->logger = $logger ?? new NullLogger();
    }

    public function enterNode(Node $node): ?int
    {
        // Track namespace
        if ($node instanceof Namespace_) {
            $this->currentNamespace = $node->name ? $node->name->toString() : '';
            // Reset use statements for new namespace
            $this->useStatements = [];

            return null;
        }

        // Track use statements
        if ($node instanceof Use_) {
            $this->useStatements = array_merge($this->useStatements, UseStatementCollector::collect($node->uses));

            return null;
        }

        // Track group use statements (e.g., use Symfony\Component\Console\{Command, Output})
        if ($node instanceof GroupUse) {
            $this->useStatements = array_merge($this->useStatements, UseStatementCollector::collect($node->uses, $node->prefix->toString()));

            return null;
        }

        // Extract class metadata
        if ($node instanceof Class_ || $node instanceof Interface_ || $node instanceof Trait_) {
            $this->extractClassInfo($node);
        }

        return null;
    }

    /**
     * @return ReflectionClassInterface[]
     */
    public function getClasses(): array
    {
        return $this->classes;
    }

    /**
     * @param Class_|Interface_|Trait_ $node
     */
    private function extractClassInfo(Class_|Interface_|Trait_ $node): void
    {
        if (!$node->name) {
            return; // Anonymous class
        }

        $className = $node->name->toString();
        $fullyQualifiedName = $this->currentNamespace
            ? $this->currentNamespace.'\\'.$className
            : $className;

        // Determine type
        $type = $node instanceof Interface_ ? ClassMetadata::TYPE_INTERFACE
            : ($node instanceof Trait_ ? ClassMetadata::TYPE_TRAIT : ClassMetadata::TYPE_CLASS);

        // Extract parent class
        $parentClass = null;
        if ($node instanceof Class_ && $node->extends) {
            $parentClass = $this->resolveName($node->extends);
        }

        // Extract interfaces
        $interfaces = [];
        if ($node instanceof Class_ && $node->implements) {
            foreach ($node->implements as $interface) {
                $interfaces[] = $this->resolveName($interface);
            }
        } elseif ($node instanceof Interface_ && $node->extends) {
            foreach ($node->extends as $interface) {
                $interfaces[] = $this->resolveName($interface);
            }
        }

        // Extract traits from TraitUse statements
        $traits = [];
        if ($node instanceof Class_ || $node instanceof Trait_) {
            if (isset($node->stmts)) {
                foreach ($node->stmts as $stmt) {
                    if ($stmt instanceof TraitUse) {
                        foreach ($stmt->traits as $trait) {
                            $traits[] = $this->resolveName($trait);
                        }
                    }
                }
            }
        }

        // Extract modifiers
        $abstract = $node instanceof Class_ && $node->isAbstract();
        $final = $node instanceof Class_ && $node->isFinal();
        $readonly = $node instanceof Class_ && $node->isReadonly();

        // self::class / static::class / parent::class 的解析目标
        $this->currentClass = $fullyQualifiedName;
        $this->currentParent = $parentClass;

        // Extract attributes
        $attributes = [];
        if (isset($node->attrGroups)) {
            foreach ($node->attrGroups as $attrGroup) {
                foreach ($attrGroup->attrs as $attr) {
                    $attributes[] = $this->parseAttribute($attr);
                }
            }
        }

        $this->classes[] = new ClassMetadata(
            $fullyQualifiedName,
            $this->currentNamespace,
            $this->currentFile,
            $type,
            $parentClass,
            $interfaces,
            $traits,
            $abstract,
            $final,
            $readonly,
            $attributes
        );
    }

    private function resolveName(Name|Expr $name): string
    {
        if (!$name instanceof Name) {
            return '';
        }
        if ($name instanceof FullyQualified) {
            return $name->toString();
        }

        $nameStr = $name->toString();

        // Check if it's already fully qualified (starts with \)
        if (str_starts_with($nameStr, '\\')) {
            return substr($nameStr, 1); // Remove leading backslash
        }

        // Check for use statement alias (first part of the name)
        $parts = explode('\\', $nameStr);
        $firstPart = $parts[0];

        if (isset($this->useStatements[$firstPart])) {
            // Replace alias with fully qualified name
            $parts[0] = $this->useStatements[$firstPart];

            return implode('\\', $parts);
        }

        // For non-fully-qualified names without use statement, prepend current namespace
        return $this->currentNamespace
            ? $this->currentNamespace.'\\'.$nameStr
            : $nameStr;
    }

    /**
     * Parses a PHP-Parser Attribute node into AttributeMetadata.
     *
     * @return AttributeMetadata
     */
    private function parseAttribute(Node\Attribute $attrNode): AttributeMetadata
    {
        // Resolve attribute class name
        $name = $this->resolveName($attrNode->name);

        // Parse arguments
        $arguments = [];
        foreach ($attrNode->args as $index => $arg) {
            $arguments[] = $this->parseArgument($arg, $name, $index);
        }

        return new AttributeMetadata($name, $arguments);
    }

    /**
     * Parses attribute argument from AST node.
     *
     * 无法静态求值的参数（表达式、全局常量、数组内的类常量、无法解析的类名）
     * 一律标记 unresolved 并显式告警，AttributeMetadata::newInstance() 会显式
     * 报错，而不是把常量名 / 类型名 / "Ns\self" 之类的假值交给 attribute 构造器。
     *
     * @param Arg $arg
     *
     * @return array{type: string, value?: mixed, name: string|null, class?: string, constant?: string, expr_type?: string, unresolved?: list<array{path: string, reason: string}>}
     */
    private function parseArgument(Arg $arg, string $attributeName, int $index): array
    {
        $value = $arg->value;
        $paramName = $arg->name ? $arg->name->toString() : null;

        // Handle scalar values (string, int, float, bool)
        if ($value instanceof String_ || $value instanceof Int_ || $value instanceof Float_) {
            return [
                'type' => 'scalar',
                'value' => $value->value,
                'name' => $paramName,
            ];
        }

        // Handle arrays
        if ($value instanceof Array_) {
            $unresolved = [];
            $result = [
                'type' => 'array',
                'value' => $this->parseArray($value, $unresolved, ''),
                'name' => $paramName,
            ];
            if ([] !== $unresolved) {
                $result['unresolved'] = $unresolved;
            }
            $this->logUnresolved($attributeName, $paramName, $index, $unresolved);

            return $result;
        }

        // Handle constants (true, false, null)
        if ($value instanceof ConstFetch) {
            $constName = $value->name->toString();
            $unresolved = [];
            if (!self::isLiteralConstant($constName)) {
                $unresolved[] = [
                    'path' => '',
                    'reason' => sprintf('global constant %s cannot be evaluated statically', $constName),
                ];
            }
            $this->logUnresolved($attributeName, $paramName, $index, $unresolved);

            $result = [
                'type' => 'constant',
                'value' => $constName,
                'name' => $paramName,
            ];
            if ([] !== $unresolved) {
                $result['unresolved'] = $unresolved;
            }

            return $result;
        }

        // Handle class constants (ClassName::CONSTANT)
        if ($value instanceof ClassConstFetch) {
            $class = $this->resolveClassName($value->class);
            $unresolved = [];
            if (null === $class) {
                $unresolved[] = [
                    'path' => '',
                    'reason' => sprintf('%s::%s: class name cannot be resolved statically', $this->describeClassNode($value->class), $this->resolveConstName($value->name)),
                ];
            }
            $this->logUnresolved($attributeName, $paramName, $index, $unresolved);

            $result = [
                'type' => 'class_constant',
                'class' => $class ?? '',
                'constant' => $this->resolveConstName($value->name),
                'name' => $paramName,
            ];
            if ([] !== $unresolved) {
                $result['unresolved'] = $unresolved;
            }

            return $result;
        }

        // For complex expressions we can't evaluate statically
        $unresolved = [[
            'path' => '',
            'reason' => sprintf('expression of type %s cannot be evaluated statically', $value->getType()),
        ]];
        $this->logUnresolved($attributeName, $paramName, $index, $unresolved);

        return [
            'type' => 'expression',
            'expr_type' => $value->getType(),
            'name' => $paramName,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * 解析 ::class / 类常量左侧的类名；无法静态解析时返回 null.
     *
     * self / static 还原为当前类，parent 还原为父类（无父类时不可解析），
     * 其余走 {@see resolveName()}（use 别名、相对命名空间、完全限定名）。
     */
    private function resolveClassName(Name|Expr $class): ?string
    {
        if (!$class instanceof Name) {
            return null;
        }

        $name = strtolower($class->toString());
        if ('self' === $name || 'static' === $name) {
            return '' !== $this->currentClass ? $this->currentClass : null;
        }
        if ('parent' === $name) {
            return $this->currentParent;
        }

        return $this->resolveName($class);
    }

    private function describeClassNode(Node $class): string
    {
        return $class instanceof Name ? $class->toString() : $class->getType();
    }

    private static function isLiteralConstant(string $name): bool
    {
        return in_array(strtolower($name), ['true', 'false', 'null'], true);
    }

    /**
     * @param list<array{path: string, reason: string}> $unresolved
     */
    private function logUnresolved(string $attributeName, ?string $paramName, int $index, array $unresolved): void
    {
        foreach ($unresolved as $item) {
            $context = [
                'file' => $this->currentFile,
                'class' => $this->currentClass,
                'attribute' => $attributeName,
                'argument' => $paramName ?? '#'.$index,
                'reason' => $item['reason'],
            ];
            if ('' !== $item['path']) {
                $context['path'] = $item['path'];
            }
            $this->logger->warning('Cannot resolve attribute argument statically', $context);
        }
    }

    private function resolveConstName(Node $name): string
    {
        if ($name instanceof Node\Identifier) {
            return $name->toString();
        }
        throw new InvalidTokenException('Unsupported constant name type: '.$name->getType());
    }

    /**
     * Parses array node into PHP array.
     *
     * @param Array_                                    $array
     * @param list<array{path: string, reason: string}> $unresolved 无法静态求值的项（path 为数组内路径）
     *
     * @return array<mixed> 仅支持标量键，非标量键的数组项被跳过
     */
    private function parseArray(Array_ $array, array &$unresolved, string $path): array
    {
        $result = [];
        foreach ($array->items as $index => $item) {
            if (null === $item) {
                continue;
            }

            $itemPath = '' === $path ? (string) $index : $path.'.'.$index;
            $value = $this->parseArrayValue($item->value, $unresolved, $itemPath);

            if (null === $item->key) {
                // Indexed array item
                $result[] = $value;
            } else {
                $key = $this->parseArrayValue($item->key, $unresolved, $itemPath.'.<key>');
                if (!is_int($key) && !is_string($key)) {
                    continue;
                }
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Parses a value from an array item.
     *
     * ::class 按 PHP 语义还原为真实 FQCN（use 别名、相对命名空间、self /
     * static / parent 均处理）；无法静态求值的项记入 $unresolved 并返回 null，
     * 不用 "X::CONST" / "X::class" / 类型名之类的假值填充。
     *
     * @param list<array{path: string, reason: string}> $unresolved
     */
    private function parseArrayValue(Expr $value, array &$unresolved, string $path): mixed
    {
        // Handle scalar values
        if ($value instanceof String_ || $value instanceof Int_ || $value instanceof Float_) {
            return $value->value;
        }

        // Handle nested arrays
        if ($value instanceof Array_) {
            return $this->parseArray($value, $unresolved, $path);
        }

        // Handle constants
        if ($value instanceof ConstFetch) {
            $constName = $value->name->toString();
            if (self::isLiteralConstant($constName)) {
                return match (strtolower($constName)) {
                    'true' => true,
                    'false' => false,
                    default => null,
                };
            }

            $unresolved[] = [
                'path' => $path,
                'reason' => sprintf('global constant %s cannot be evaluated statically', $constName),
            ];

            return null;
        }

        // Handle class constants
        if ($value instanceof ClassConstFetch) {
            $class = $this->resolveClassName($value->class);
            $constant = $this->resolveConstName($value->name);
            if (null !== $class && 'class' === strtolower($constant)) {
                return $class;
            }

            $unresolved[] = [
                'path' => $path,
                'reason' => null === $class
                    ? sprintf('%s::%s: class name cannot be resolved statically', $this->describeClassNode($value->class), $constant)
                    : sprintf('class constant %s::%s cannot be evaluated statically', $class, $constant),
            ];

            return null;
        }

        // For other types, record as unresolved
        $unresolved[] = [
            'path' => $path,
            'reason' => sprintf('expression of type %s cannot be evaluated statically', $value->getType()),
        ];

        return null;
    }
}
