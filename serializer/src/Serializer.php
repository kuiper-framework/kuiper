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

namespace kuiper\serializer;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\resolution\UseStatementCache;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\CompositeType;
use kuiper\reflection\type\MapType;
use kuiper\serializer\compiler\CompiledTypeValidator;
use kuiper\serializer\exception\MalformedJsonException;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\exception\TypeException;
use kuiper\serializer\exception\UnexpectedValueException;
use kuiper\serializer\normalizer\ObjectNormalizer;

class Serializer implements SerializerInterface
{
    private const MAX_RECURSION_DEPTH = 256;
    private const MAX_JSON_SIZE = 10485760; // 10MB

    /**
     * 兜底 ReflectionDocBlockFactory 的缓存大小，与 ReflectionConfiguration
     * 的 doc_block_cache_size 默认值保持一致（reflection 包未向 serializer
     * 暴露该常量，两处各自维护）.
     */
    public const DEFAULT_DOC_BLOCK_CACHE_SIZE = 1000;

    /**
     * @var ObjectNormalizer
     */
    private readonly ObjectNormalizer $objectNormalizer;

    /**
     * @var NormalizerInterface[]
     */
    private array $normalizers = [];

    /**
     * 反序列化类白名单.
     *
     * @var array<string, bool>
     */
    private array $allowedClasses = [];

    /**
     * @param array<mixed>  $normalizers
     * @param array<string> $allowedClasses
     */
    public function __construct(
        ?ClassMetadataFactory $classMetadataFactory = null,
        array $normalizers = [],
        private readonly ?CompiledTypeValidator $typeValidator = null,
        array $allowedClasses = [],
    ) {
        $this->allowedClasses = array_fill_keys($allowedClasses, true);

        // 如果没有提供 ClassMetadataFactory，创建一个默认的
        if (null === $classMetadataFactory) {
            $classMetadataFactory = new ClassMetadataFactory(
                new ReflectionDocBlockFactory(self::DEFAULT_DOC_BLOCK_CACHE_SIZE, new UseStatementCache()),
            );
        }

        $this->objectNormalizer = new ObjectNormalizer($classMetadataFactory, $this);
        foreach ($normalizers as $className => $normalizer) {
            // 注入配置错误静默 continue 会让 normalizer 悄悄失效，显式报错
            if (!is_string($className)) {
                throw new \InvalidArgumentException(sprintf('Normalizer map key must be a class name string, got %s', get_debug_type($className)));
            }
            if (!$normalizer instanceof NormalizerInterface) {
                throw new \InvalidArgumentException(sprintf('Normalizer for "%s" must implement NormalizerInterface', $className));
            }
            $this->addObjectNormalizer($className, $normalizer);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function toJson($data, int $options = 0): string
    {
        // 编码失败（非法 UTF-8、INF/NAN 等）静默返回 '' 是数据丢失，
        // 接口契约要求抛 SerializeException
        try {
            return json_encode($this->normalize($data), $options | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SerializeException('Failed to encode JSON', 0, $e);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function fromJson(string $jsonString, string|object $type): mixed
    {
        // 输入验证
        if (empty($jsonString)) {
            throw new MalformedJsonException('JSON string cannot be empty');
        }

        if (strlen($jsonString) > self::MAX_JSON_SIZE) {
            throw new MalformedJsonException('JSON string exceeds maximum size of '.self::MAX_JSON_SIZE.' bytes');
        }

        return $this->denormalize(self::decodeJson($jsonString), self::normalizeDataType($type));
    }

    /**
     * {@inheritdoc}
     */
    public function normalize(mixed $object): mixed
    {
        return $this->normalizeWithDepth($object, 0);
    }

    /**
     * @param int<0, max> $depth
     */
    private function normalizeWithDepth(mixed $object, int $depth): mixed
    {
        if ($depth > self::MAX_RECURSION_DEPTH) {
            throw new SerializeException('Maximum recursion depth ('.self::MAX_RECURSION_DEPTH.') exceeded');
        }

        if (is_array($object)) {
            $ret = [];
            foreach ($object as $key => $val) {
                $ret[$key] = $this->normalizeWithDepth($val, $depth + 1);
            }

            return $ret;
        }

        if (is_object($object)) {
            return $this->normalizeObjectWithDepth($object, $depth + 1);
        }

        return $object;
    }

    /**
     * {@inheritdoc}
     */
    public function denormalize(mixed $data, string|ReflectionTypeInterface $dataType): mixed
    {
        if ($dataType instanceof ReflectionTypeInterface) {
            return $this->toType($data, $dataType);
        }

        return $this->toType($data, ReflectionType::parse($dataType));
    }

    /**
     * 规范化目标类型：类型对象原样使用，普通对象按其类名反序列化.
     */
    private static function normalizeDataType(string|object $type): string|ReflectionTypeInterface
    {
        if ($type instanceof ReflectionTypeInterface || is_string($type)) {
            return $type;
        }

        return ReflectionType::parse(get_class($type));
    }

    /**
     * Converts value to the type.
     */
    private function toType(mixed $value, ReflectionTypeInterface $type): mixed
    {
        if (!isset($value)) {
            // For composite types, check if null is one of the allowed types
            if ($type->isComposite()) {
                /** @var CompositeType $type */
                $compositeType = $type;
                foreach ($compositeType->getTypes() as $subtype) {
                    if ($subtype->isNull()) {
                        return null;
                    }
                }
            }
            if (!$type->allowsNull()) {
                throw new TypeException('Type '.$type->getName().' does not allow null value');
            }

            return null;
        }

        // 使用编译后的验证器进行类型检查（跳过类类型，由反序列化过程验证）
        if (!$type->isClass()) {
            if (null !== $this->typeValidator) {
                $valid = $this->typeValidator->validate($type, $value);
            } else {
                // validator 缺席（如 new Serializer() 直接实例化的调用方）时
                // 回退 reflection filter 校验；不回退的话下方标量分支的
                // sanitize 会把不匹配值静默强转（string filter 把数组变 ''）
                $valid = $this->isValidFallback($type, $value);
            }
            if (!$valid) {
                throw new TypeException('Value does not match type '.$type->getName());
            }
        }

        if ($type->isClass()) {
            $className = $type->getName();
            if (!class_exists($className) && !interface_exists($className)) {
                throw new SerializeException("Class '$className' does not exist");
            }

            return $this->denormalizeObject($value, $className);
        }

        if ($type instanceof CompositeType) {
            return $this->toCompositeType($value, $type);
        }

        if ($type->isArray()) {
            if (!is_array($value)) {
                throw new UnexpectedValueException('Expects array, got '.ReflectionType::describe($value));
            }
            if ($type instanceof ArrayType) {
                return $this->toArrayType($value, $type->getValueType(), $type->getDimension());
            }
            if ($type instanceof MapType) {
                $result = [];
                foreach ($value as $key => $item) {
                    $result[$key] = $this->toType($item, $type->getValueType());
                }

                return $result;
            }
        }

        if ($type->isScalar()) {
            return $type->sanitize($value);
        }

        // Handle mixed and other pseudo types - accept any value
        if ($type->isPseudo()) {
            return $value;
        }

        throw new UnexpectedValueException("Expects '$type', got ".ReflectionType::describe($value));
    }

    /**
     * 联合类型逐成员尝试：成员严格校验失败时回退到其余成员.
     *
     * 成员的宽松 isValid 只做预筛（与旧行为一致，明显不匹配的成员直接跳过），
     * 真正的校验在 toType 里由严格 validator 完成。宽松 isValid 会让 int 成员
     * 「匹配」布尔值（filter_var(true, FILTER_VALIDATE_INT) === 1），旧的实现
     * 选中首个宽松匹配的成员后失败即抛，int|bool 这类 union 实际不可用。
     *
     * 回退只吞「值不匹配该成员」的类型错误（TypeException /
     * UnexpectedValueException）；其他异常（类不存在、白名单拦截、normalizer
     * 内部错误等）照常抛出。全部成员都失败时仍抛类型错误，不会因为回退而
     * 静默接受不匹配的值。
     */
    private function toCompositeType(mixed $value, CompositeType $type): mixed
    {
        $firstError = null;
        foreach ($type->getTypes() as $subtype) {
            if (!($subtype->isArray() && is_array($value)) && !$subtype->isValid($value)) {
                continue;
            }

            try {
                return $this->toType($value, $subtype);
            } catch (TypeException|UnexpectedValueException $e) {
                $firstError ??= $e;
            }
        }

        if (null !== $firstError) {
            throw new TypeException('Value does not match type '.$type->getName(), 0, $firstError);
        }

        throw new UnexpectedValueException("Expects '$type', got ".ReflectionType::describe($value));
    }

    /**
     * validator 缺席时的回退校验，与编译验证器（TypeValidationCodeGenerator
     * ::generateValidator）语义对齐：数组元素是类类型或 mixed 时，元素结构
     * 由 denormalize 阶段验证——原始 JSON 元素是 array 而不是对象实例，
     * 直接走 reflection filter 会把合法载荷误杀（ClassType::isValid 只认实例）.
     */
    private function isValidFallback(ReflectionTypeInterface $type, mixed $value): bool
    {
        if ($type instanceof CompositeType) {
            // 联合类型的语义是「任一成员匹配」：成员必须递归走 isValidFallback，
            // 否则 Foo[]|Bar[] 这类 composite 会落到 CompositeTypeFilter 的
            // 成员 isValid——原始 JSON 元素是 array 而不是对象实例，合法载荷被误杀
            foreach ($type->getTypes() as $subType) {
                if ($this->isValidFallback($subType, $value)) {
                    return true;
                }
            }

            return false;
        }

        if ($type->isArray() && is_array($value)
            && ($type instanceof ArrayType || $type instanceof MapType)) {
            $elementType = $type->getValueType();
            if ($elementType->isClass() || $elementType->isUnknown()) {
                return true;
            }
        }

        return $type->isValid($value);
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function toArrayType(array $value, ReflectionTypeInterface $valueType, int $dimension): array
    {
        $result = [];
        if (1 === $dimension) {
            foreach ($value as $item) {
                $result[] = $this->toType($item, $valueType);
            }
        } else {
            foreach ($value as $item) {
                $result[] = is_array($item) ? $this->toArrayType($item, $valueType, $dimension - 1) : $this->toType($item, $valueType);
            }
        }

        return $result;
    }

    /**
     * @param int<0, max> $depth
     */
    private function normalizeObjectWithDepth(object $object, int $depth): mixed
    {
        if ($depth > self::MAX_RECURSION_DEPTH) {
            throw new SerializeException('Maximum recursion depth ('.self::MAX_RECURSION_DEPTH.') exceeded');
        }

        if ($object instanceof \JsonSerializable) {
            // jsonSerialize() 的产物仍可能包含嵌套对象（DateTime 等），
            // 原样返回会让它们绕过 normalizer（DateTime 变成
            // {"date":...,"timezone_type":...} 而非 RFC3339）
            return $this->normalizeWithDepth($object->jsonSerialize(), $depth + 1);
        }
        foreach ($this->normalizers as $className => $normalizer) {
            if (is_string($className) && $object instanceof $className) {
                return $normalizer->normalize($object);
            }
        }

        return $this->objectNormalizer->normalize($object);
    }

    private function denormalizeObject(mixed $data, string $className): mixed
    {
        // 检查反序列化白名单
        $this->checkClassAllowed($className);

        foreach ($this->normalizers as $typeClass => $normalizer) {
            if (is_a($className, $typeClass, true)) {
                return $normalizer->denormalize($data, $className);
            }
        }

        return $this->objectNormalizer->denormalize($data, $className);
    }

    /**
     * 检查类是否允许反序列化.
     *
     * @throws SerializeException
     */
    private function checkClassAllowed(string $className): void
    {
        // 如果启用了严格模式，只允许白名单中的类
        if ($this->allowedClasses) {
            if (isset($this->allowedClasses[$className])) {
                return;
            }
            // 检查通配符匹配
            if ($this->matchWildcard($className)) {
                return;
            }
            throw new SerializeException("Class '{$className}' is not in the deserialization whitelist. ".'Add it to the allowed classes list or disable strict mode.');
        }

        // 在非严格模式下，检查黑名单（已知的危险类）
        if ($this->isDangerousClass($className)) {
            throw new SerializeException("Class '{$className}' is blacklisted and cannot be deserialized due to security reasons.");
        }
    }

    /**
     * 检查类名是否匹配白名单中的通配符.
     */
    private function matchWildcard(string $className): bool
    {
        foreach ($this->allowedClasses as $allowed => $flag) {
            // 通配符格式: App\Entity\* (最后的 \* 是两个字符)
            if (strlen($allowed) >= 2 && str_ends_with($allowed, '*')) {
                $namespace = substr($allowed, 0, -2); // 去掉最后的 \*
                if (str_starts_with($className, $namespace.'\\')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 检查是否为已知危险类.
     */
    private function isDangerousClass(string $className): bool
    {
        // 已知的危险类黑名单（可根据需要扩展）
        $dangerousClasses = [
            // PHP 原生危险类
            'ReflectionClass',
            'ReflectionFunction',
            'ReflectionMethod',
            'ReflectionProperty',
            'SoapClient',
            'SimpleXMLElement',
            'DOMDocument',
            'SplObjectStorage',
            // 常见危险模式类
            'GuzzleHttp\Cookie\FileCookieJar', // 可能导致任意文件写入
            'Monolog\Handler\RotatingFileHandler', // 可能导致任意文件写入
            'Swift_KeyCache_DiskKeyCache', // 可能导致任意文件写入
        ];

        foreach ($dangerousClasses as $dangerousClass) {
            if ($className === $dangerousClass || is_a($className, $dangerousClass, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws MalformedJsonException
     */
    public static function decodeJson(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // 包内异常词汇统一：调用方无需 catch 全局 \JsonException
            throw new MalformedJsonException('Malformed JSON: '.$e->getMessage(), 0, $e);
        }
    }

    public static function getMaxJsonSize(): int
    {
        return self::MAX_JSON_SIZE;
    }

    public static function getMaxRecursionDepth(): int
    {
        return self::MAX_RECURSION_DEPTH;
    }

    public function addObjectNormalizer(string $className, NormalizerInterface $normalizer): void
    {
        $this->normalizers[$className] = $normalizer;
    }

    /**
     * 获取当前的白名单.
     *
     * @return string[]
     */
    public function getAllowedClasses(): array
    {
        return array_keys($this->allowedClasses);
    }

    /**
     * 是否处于严格模式（配置了白名单，只允许白名单类反序列化）.
     */
    public function isStrictMode(): bool
    {
        return [] !== $this->allowedClasses;
    }

    /**
     * 添加白名单类.
     *
     * @param string[] $classes
     */
    public function addAllowedClasses(array $classes): void
    {
        foreach ($classes as $class) {
            $this->allowedClasses[$class] = true;
        }
    }

    /**
     * 移除白名单类.
     *
     * @param string[] $classes
     */
    public function removeAllowedClasses(array $classes): void
    {
        foreach ($classes as $class) {
            unset($this->allowedClasses[$class]);
        }
    }
}
