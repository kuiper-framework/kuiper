<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\ReflectionAttributeInterface;

/**
 * Metadata for a PHP 8 Attribute.
 * Stores attribute information extracted during static analysis.
 */
class AttributeMetadata implements ReflectionAttributeInterface
{
    private string $name;
    /**
     * 每个参数至少含 type，其余键随 type 而定：
     * value（scalar/array/constant/expression）、name（命名参数名，位置参数为 null）、
     * class + constant（class_constant）.
     *
     * @var array<array<string, mixed>>
     */
    private array $arguments;

    /**
     * @param string                      $name      Fully qualified attribute class name
     * @param array<array<string, mixed>> $arguments Serialized arguments
     */
    public function __construct(string $name, array $arguments = [])
    {
        $this->name = $name;
        $this->arguments = $arguments;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    public function newInstance(): object
    {
        if (!class_exists($this->name)) {
            throw new \ReflectionException("Attribute class '{$this->name}' does not exist");
        }

        // Convert arguments to actual values（无法静态求值的参数显式报错）
        $args = $this->prepareConstructorArguments();

        // Use reflection to create instance with named parameters
        try {
            $reflectionClass = new \ReflectionClass($this->name);

            if (empty($args)) {
                return $reflectionClass->newInstance();
            }

            // Try to instantiate with named parameters (PHP 8+)
            return $this->createInstanceWithNamedParams($reflectionClass, $args);
        } catch (\Throwable $e) {
            throw new \ReflectionException("Failed to instantiate attribute '{$this->name}': ".$e->getMessage(), 0, $e);
        }
    }

    /**
     * Prepares constructor arguments from stored metadata.
     *
     * @return array<int|string, mixed>
     */
    private function prepareConstructorArguments(): array
    {
        $args = [];
        foreach ($this->arguments as $index => $arg) {
            $this->assertResolvable($arg, $index);
            $value = $this->convertArgumentValue($arg);
            $paramName = $arg['name'] ?? null;

            if (is_string($paramName) && '' !== $paramName) {
                // Named parameter
                $args[$paramName] = $value;
            } else {
                // Positional parameter - will be handled separately
                $args[] = $value;
            }
        }

        return $args;
    }

    /**
     * Creates instance with named parameters.
     *
     * @param \ReflectionClass<object> $reflectionClass
     * @param array<int|string, mixed> $args
     *
     * @return object
     */
    private function createInstanceWithNamedParams(\ReflectionClass $reflectionClass, array $args): object
    {
        // 统一按构造器参数名构建命名实参，避免「只写部分命名参数」时
        // 列表被当成位置参数而错位（如 #[RpcService(service: 'x')]）
        return $reflectionClass->newInstance(...$this->buildNamedArgsList($reflectionClass, $args));
    }

    /**
     * Builds named arguments list matching constructor signature.
     *
     * @param \ReflectionClass<object> $reflectionClass
     * @param array<int|string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function buildNamedArgsList(\ReflectionClass $reflectionClass, array $args): array
    {
        $constructor = $reflectionClass->getConstructor();
        if (null === $constructor) {
            return [];
        }

        $params = $constructor->getParameters();
        $argList = [];
        $position = 0;

        foreach ($params as $param) {
            $paramName = $param->getName();

            if ($param->isVariadic()) {
                $values = [];
                if (array_key_exists($paramName, $args)) {
                    $values = (array) $args[$paramName];
                }
                while (array_key_exists($position, $args)) {
                    $values[] = $args[$position];
                    ++$position;
                }
                if ([] !== $values) {
                    $argList[$paramName] = $values;
                }

                continue;
            }

            if (array_key_exists($paramName, $args)) {
                $argList[$paramName] = $args[$paramName];
                ++$position;
            } elseif (array_key_exists($position, $args)) {
                $argList[$paramName] = $args[$position];
                ++$position;
            } elseif (!$param->isOptional()) {
                throw new \ReflectionException("Missing required parameter '{$paramName}' for attribute '{$this->name}'");
            }
        }

        return $argList;
    }

    /**
     * 静态分析阶段无法求值的参数必须显式报错，不能把假值交给 attribute 构造器.
     *
     * 解析器（ClassNodeVisitor）会给这类参数打上 unresolved 标记；手工构造或
     * 旧缓存里没有标记的，按参数形态同样判定：表达式、true/false/null 之外的
     * 常量、类名为空的类常量。
     *
     * @param array<string, mixed> $arg
     *
     * @throws \ReflectionException
     */
    private function assertResolvable(array $arg, int $index): void
    {
        $reasons = [];
        $unresolved = $arg['unresolved'] ?? null;
        if (is_array($unresolved)) {
            foreach ($unresolved as $item) {
                if (!is_array($item) || !is_string($item['reason'] ?? null)) {
                    continue;
                }
                $path = is_string($item['path'] ?? null) ? $item['path'] : '';
                $reasons[] = '' === $path ? $item['reason'] : $path.': '.$item['reason'];
            }
        }

        $type = $arg['type'] ?? '';
        if ('expression' === $type) {
            $reasons[] = sprintf('expression of type %s cannot be evaluated statically', is_string($arg['expr_type'] ?? null) ? $arg['expr_type'] : 'unknown');
        } elseif ('constant' === $type) {
            $value = $arg['value'] ?? null;
            if (!is_string($value) || !in_array(strtolower($value), ['true', 'false', 'null'], true)) {
                $reasons[] = sprintf('global constant %s cannot be evaluated statically', is_scalar($value) ? (string) $value : get_debug_type($value));
            }
        } elseif ('class_constant' === $type) {
            $class = $arg['class'] ?? null;
            if (!is_string($class) || '' === $class) {
                $reasons[] = 'class name cannot be resolved statically';
            }
        }

        if ([] === $reasons) {
            return;
        }

        $name = $arg['name'] ?? null;
        $label = is_string($name) && '' !== $name ? $name : '#'.$index;

        throw new \ReflectionException(sprintf("Cannot resolve argument '%s' of attribute '%s' statically: %s", $label, $this->name, implode('; ', array_unique($reasons))));
    }

    /**
     * Converts stored argument value to actual value.
     *
     * @param array<string, mixed> $arg
     *
     * @return mixed
     */
    private function convertArgumentValue(array $arg): mixed
    {
        return match ($arg['type'] ?? '') {
            'scalar', 'array' => $arg['value'] ?? null,
            'constant' => match ($arg['value'] ?? null) {
                'true', 'TRUE' => true,
                'false', 'FALSE' => false,
                'null', 'NULL' => null,
                default => $arg['value'] ?? null,
            },
            // ClassConstFetch 使用 class + constant 两个字段，注意 ::class 不是常量
            'class_constant' => $this->resolveClassConstant($arg),
            default => $arg['value'] ?? null,
        };
    }

    /**
     * @param array<string, mixed> $arg
     */
    private function resolveClassConstant(array $arg): mixed
    {
        $class = $arg['class'] ?? null;
        $constant = $arg['constant'] ?? null;
        if (!is_string($class) || !is_string($constant) || '' === $class || '' === $constant) {
            return null;
        }
        if ('class' === $constant) {
            return $class;
        }

        return constant($class.'::'.$constant);
    }

    /**
     * Serializes to array for caching.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'arguments' => $this->arguments,
        ];
    }

    /**
     * Creates from cached array.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $name = $data['name'] ?? '';
        $arguments = $data['arguments'] ?? [];

        // 原样保留每个参数：位置参数的 name 必须保持 null，
        // class_constant 依赖 class/constant 两个字段，不能改写成固定形状
        $normalized = [];
        if (is_array($arguments)) {
            foreach ($arguments as $argument) {
                if (!is_array($argument) || !isset($argument['type']) || !is_string($argument['type'])) {
                    continue;
                }
                // 参数字段名（type/value/name/class/constant/expr_type）均为字符串键，
                // 非字符串键属于损坏的缓存数据，跳过
                $normalizedArgument = [];
                foreach ($argument as $key => $value) {
                    if (is_string($key)) {
                        $normalizedArgument[$key] = $value;
                    }
                }
                $normalized[] = $normalizedArgument;
            }
        }

        return new self(
            is_string($name) ? $name : '',
            $normalized
        );
    }
}
