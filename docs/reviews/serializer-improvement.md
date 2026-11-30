# Kuiper Serializer 改进实施计划

## 概述

本文档提供了 Kuiper Serializer 四个关键改进的详细实施计划，使用 PSR-16 标准接口实现持久化缓存，并提供 Valinor 适配器让用户可以自由选择。

---

## 落地状态（2026-11-30 核对）

本文档是**实施计划**，部分条目与当前代码已有出入，读时请以「落地状态」列为准：

| 计划条目 | 状态 | 当前实现 |
|---------|------|---------|
| `src/serializer/UnifiedSerializerInterface.php`（统一接口） | 已实现，**改了名** | 实际是 `serializer/src/SerializerInterface.php`，同样 `extends JsonSerializerInterface, NormalizerInterface`；`adapter/ValinorSerializerAdapter.php` 实现的是 `SerializerInterface` |
| `src/serializer/adapter/ValinorSerializerAdapter.php` | 已实现 | 路径不变 |
| `src/serializer/compiler/TypeValidationCodeGenerator.php` | 已实现 | 路径不变 |
| `src/serializer/compiler/CompiledTypeValidator.php` | 已实现 | 路径不变 |
| `src/serializer/compiler/CompilerCache.php`（编译缓存独立类） | **未落地** | 编译缓存直接内嵌在 `CompiledTypeValidator` 内（内存数组 + `sys_get_temp_dir()/kuiper_validator_cache`），没有独立的 `CompilerCache` 类 |
| `src/serializer/config/SerializerConfiguration.php` | 已实现，**路径不同** | 实际是 `serializer/src/SerializerConfiguration.php`（无 `config/` 子目录） |

> 下文正文保留了计划原文（含 `src/serializer/…` 路径与 `UnifiedSerializerInterface` /
> `CompilerCache` 等未落地的类名），仅作设计思路记录，不代表当前代码结构。

---

## 一、改进目标

基于对 Kuiper Serializer 和 Valinor 的对比分析，计划实施以下改进：

1. **添加持久化缓存支持** - 使用 PSR-16 接口，支持多级缓存
2. **实现类型检查编译优化** - 将类型检查编译为 PHP 代码
3. **增加结构化数组类型支持** - 支持 `{key: type}` 语法
4. **提供与 Valinor 的适配器** - 让用户自由选择序列化实现

---

## 二、实施优先级

| 阶段 | 功能 | 优先级 | 时间 | 风险 | 依赖 |
|------|------|--------|------|------|------|
| 一 | 持久化缓存（PSR-16） | 高 | 1-2天 | 低 | 无 |
| 二 | Valinor 适配器 | 高 | 2-3天 | 中 | cuyz/valinor |
| 三 | 类型检查编译优化 | 中 | 3-4天 | 中高 | 持久化缓存 |
| 四 | 结构化数组支持 | 低 | 2-3天 | 中 | 类型系统扩展 |

**总计**: 约 8-12 天完成所有改进

---

## 三、阶段一：添加持久化缓存支持（PSR-16）

### 3.1 设计目标

- 使用 PSR-16 (`Psr\SimpleCache\CacheInterface`) 标准接口
- 支持多级缓存：L1(内存) → L2(文件) → L3(Redis)
- 通过 `ChainedCache` 实现缓存层次
- 保持向后兼容，默认不启用

### 3.2 关键文件

- [serializer/src/ClassMetadataFactory.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/ClassMetadataFactory.php) - 需要修改
- [serializer/src/ClassMetadata.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/ClassMetadata.php) - 需要添加序列化支持
- [serializer/src/Field.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/Field.php) - 已支持 `__serialize()`/`__unserialize()`
- [cache/src/ArrayCache.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/cache/src/ArrayCache.php) - PSR-16 内存缓存（已有）
- [cache/src/ChainedCache.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/cache/src/ChainedCache.php) - PSR-16 链式缓存（已有）
- [cache/src/SimpleCache.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/cache/src/SimpleCache.php) - PSR-6 转 PSR-16 适配器（已有）

### 3.3 实现步骤

#### 步骤 1: 为 `ClassMetadata` 添加序列化支持

```php
// serializer/src/ClassMetadata.php
class ClassMetadata implements \Serializable
{
    public function __serialize(): array
    {
        return [
            'className' => $this->className,
            'getters' => array_values($this->getters),
            'setters' => array_values($this->setters),
            'constructorArgs' => array_values($this->constructorArgs),
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->className = $data['className'];
        foreach ($data['getters'] as $field) {
            $this->getters[$field->getName()] = $field;
        }
        foreach ($data['setters'] as $field) {
            $this->setters[$field->getName()] = $field;
        }
        foreach ($data['constructorArgs'] as $field) {
            $this->constructorArgs[$field->getName()] = $field;
        }
    }
}
```

#### 步骤 2: 修改 `ClassMetadataFactory` 集成 PSR-16 缓存

```php
// serializer/src/ClassMetadataFactory.php
use Psr\SimpleCache\CacheInterface;

class ClassMetadataFactory
{
    private array $cache = [];
    private readonly string $cacheKeyPrefix = 'class_metadata_';

    public function __construct(
        private readonly ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory,
        private readonly ?CacheInterface $cache = null
    ) {
    }

    public function create(string $className): ClassMetadata
    {
        // 1. 检查内存缓存（L1）
        if ($this->isCacheHit($className)) {
            return $this->getCached($className);
        }

        // 2. 检查持久化缓存（L2/L3）
        if ($this->cache) {
            $cacheKey = $this->getCacheKey($className);
            $cachedData = $this->cache->get($cacheKey);
            if (null !== $cachedData) {
                $metadata = $this->unserializeMetadata($cachedData);
                return $this->save($className, $metadata);
            }
        }

        // 3. 创建新元数据
        $metadata = new ClassMetadata($className);
        $class = new \ReflectionClass($className);
        $this->parseConstructor($class, $metadata);
        $this->parseMethods($class, $metadata);
        $this->parseProperties($class, $metadata);

        // 4. 保存到持久化缓存
        if ($this->cache) {
            $cacheKey = $this->getCacheKey($className);
            $this->cache->set($cacheKey, $this->serializeMetadata($metadata), 3600);
        }

        return $this->save($className, $metadata);
    }

    private function getCacheKey(string $className): string
    {
        return $this->cacheKeyPrefix.str_replace('\\', '_', $className);
    }

    private function serializeMetadata(ClassMetadata $metadata): array
    {
        return $metadata->__serialize();
    }

    private function unserializeMetadata(array $data): ClassMetadata
    {
        $metadata = new ClassMetadata($data['className']);
        $metadata->__unserialize($data);
        return $metadata;
    }
}
```

#### 步骤 3: 创建缓存配置

```php
// serializer/src/SerializerConfiguration.php
use kuiper\di\attribute\Configuration;
use kuiper\di\attribute\Bean;
use kuiper\cache\ArrayCache;
use kuiper\cache\ChainedCache;
use Psr\SimpleCache\CacheInterface;

#[Configuration]
class SerializerConfiguration
{
    #[Bean(name: 'serializer.metadata_cache')]
    public function metadataCache(): ?CacheInterface
    {
        $enabled = $_ENV['SERIALIZER_METADATA_CACHE_ENABLED'] ?? 'false';
        if ('true' !== $enabled) {
            return null;
        }

        $cacheList = [];

        // L1: 内存缓存
        $cacheList[] = new ArrayCache(
            (int) ($_ENV['SERIALIZER_METADATA_CACHE_MEMORY_TTL'] ?? '60'),
            (int) ($_ENV['SERIALIZER_METADATA_CACHE_MEMORY_SIZE'] ?? '256')
        );

        // L2: 文件缓存
        if ('true' === ($_ENV['SERIALIZER_METADATA_CACHE_FILE_ENABLED'] ?? 'true')) {
            $fileDriver = new \kuiper\cache\stash\Driver\FileDriver([
                'dir' => $_ENV['SERIALIZER_METADATA_CACHE_DIR'] ?? sys_get_temp_dir().'/kuiper-serializer-cache',
                'ttl' => (int) ($_ENV['SERIALIZER_METADATA_CACHE_FILE_TTL'] ?? '3600'),
            ]);
            $cacheList[] = new \kuiper\cache\SimpleCache(
                new \kuiper\cache\stash\CacheItemPool($fileDriver)
            );
        }

        // L3: Redis 缓存（可选）
        if ('true' === ($_ENV['SERIALIZER_METADATA_CACHE_REDIS_ENABLED'] ?? 'false')) {
            $redisDriver = new \kuiper\cache\stash\Driver\RedisDriver([
                'server' => $_ENV['SERIALIZER_METADATA_CACHE_REDIS_SERVER'] ?? '127.0.0.1',
                'port' => (int) ($_ENV['SERIALIZER_METADATA_CACHE_REDIS_PORT'] ?? '6379'),
                'ttl' => (int) ($_ENV['SERIALIZER_METADATA_CACHE_REDIS_TTL'] ?? '7200'),
            ]);
            $cacheList[] = new \kuiper\cache\SimpleCache(
                new \kuiper\cache\stash\CacheItemPool($redisDriver)
            );
        }

        return new ChainedCache($cacheList);
    }

    #[Bean(name: ClassMetadataFactory::class)]
    public function classMetadataFactory(
        ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory,
        ?CacheInterface $metadataCache = null
    ): ClassMetadataFactory {
        return new ClassMetadataFactory($reflectionDocBlockFactory, $metadataCache);
    }
}
```

#### 步骤 4: 环境变量配置

```bash
# .env
# 是否启用序列化元数据缓存
SERIALIZER_METADATA_CACHE_ENABLED=true

# 内存缓存配置（L1）
SERIALIZER_METADATA_CACHE_MEMORY_TTL=60
SERIALIZER_METADATA_CACHE_MEMORY_SIZE=256

# 文件缓存配置（L2）
SERIALIZER_METADATA_CACHE_FILE_ENABLED=true
SERIALIZER_METADATA_CACHE_DIR=/tmp/kuiper-serializer-cache
SERIALIZER_METADATA_CACHE_FILE_TTL=3600

# Redis 缓存配置（L3，可选）
SERIALIZER_METADATA_CACHE_REDIS_ENABLED=false
SERIALIZER_METADATA_CACHE_REDIS_SERVER=127.0.0.1
SERIALIZER_METADATA_CACHE_REDIS_PORT=6379
SERIALIZER_METADATA_CACHE_REDIS_TTL=7200
```

### 3.4 架构优势

1. **接口标准化** - 使用 PSR-16，兼容所有 PSR-16 实现
2. **多级缓存** - L1(内存) → L2(文件) → L3(Redis) 缓存层次
3. **灵活配置** - 通过环境变量灵活配置各级缓存
4. **可插拔** - 可轻松替换缓存实现
5. **性能优化** - 内存缓存提供最快访问，文件缓存提供持久化
6. **向后兼容** - 默认不启用，通过配置开关控制

### 3.5 验证方式

- 运行序列化测试，确认缓存文件生成
- 重启应用，验证从持久化缓存加载
- 测试多级缓存层次
- 测试缓存过期和清理功能
- 性能对比测试

---

## 四、阶段二：提供与 Valinor 的适配器

### 4.1 设计目标

- 创建 Valinor 适配器，实现 Kuiper 接口
- 支持通过环境变量切换实现
- 保持 Kuiper 的 normalizer 功能
- 提供统一的接口抽象

### 4.2 关键文件

- [serializer/src/adapter/ValinorSerializerAdapter.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/adapter/ValinorSerializerAdapter.php) - 新建
- `serializer/src/UnifiedSerializerInterface.php` - 新建（**未落地**，实际实现为 `serializer/src/SerializerInterface.php`）
- [serializer/src/SerializerConfiguration.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/SerializerConfiguration.php) - 修改

### 4.3 实现步骤

#### 步骤 1: 创建统一接口

```php
// serializer/src/UnifiedSerializerInterface.php
namespace kuiper\serializer;

interface UnifiedSerializerInterface extends JsonSerializerInterface, NormalizerInterface
{
}
```

#### 步骤 2: 创建 Valinor 适配器

```php
// serializer/src/adapter/ValinorSerializerAdapter.php
namespace kuiper\serializer\adapter;

use CuyZ\Valinor\Mapper\TreeMapper;
use CuyZ\Valinor\MapperBuilder;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\UnifiedSerializerInterface;
use kuiper\serializer\NormalizerInterface;

class ValinorSerializerAdapter implements UnifiedSerializerInterface
{
    private readonly TreeMapper $mapper;

    public function __construct(
        ?MapperBuilder $builder = null,
        private readonly array $normalizers = []
    ) {
        $builder = $builder ?? new MapperBuilder();

        // 注册 Kuiper 的 normalizers 作为 Valinor converters
        foreach ($this->normalizers as $className => $normalizer) {
            if ($normalizer instanceof NormalizerInterface) {
                $builder->registerConverter(
                    fn ($value, callable $next) => is_a($value, $className)
                        ? $normalizer->normalize($value)
                        : $next($value)
                );
            }
        }

        $this->mapper = $builder->mapper();
    }

    public function toJson(mixed $data, int $options = 0): string
    {
        try {
            if (is_object($data) || is_array($data)) {
                $normalized = $this->normalize($data);
                return json_encode($normalized, $options | JSON_THROW_ON_ERROR);
            }
            return json_encode($data, $options | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SerializeException('Failed to encode JSON', 0, $e);
        }
    }

    public function fromJson(string $jsonString, string|object $type): mixed
    {
        try {
            $data = json_decode($jsonString, true, 512, JSON_THROW_ON_ERROR);
            return $this->denormalize($data, $type);
        } catch (\JsonException $e) {
            throw new SerializeException('Failed to decode JSON', 0, $e);
        }
    }

    public function normalize(mixed $object): mixed
    {
        if (is_array($object)) {
            return array_map(fn($item) => $this->normalize($item), $object);
        }

        if (is_object($object)) {
            try {
                return $this->mapper->map('array', $object);
            } catch (\CuyZ\Valinor\Mapper\MappingError $e) {
                throw new SerializeException('Failed to normalize object', 0, $e);
            }
        }

        return $object;
    }

    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        try {
            $signature = $className instanceof ReflectionTypeInterface
                ? $this->typeToSignature($className)
                : $className;

            return $this->mapper->map($signature, $data);
        } catch (\CuyZ\Valinor\Mapper\MappingError $e) {
            throw new SerializeException(
                'Failed to map to '.$signature.': '.$e->getDescription(),
                0,
                $e
            );
        }
    }

    private function typeToSignature(ReflectionTypeInterface $type): string
    {
        if ($type->isArray()) {
            $elementType = $type->getValueType();
            return $elementType
                ? 'list<'.$this->typeToSignature($elementType).'>'
                : 'array';
        }

        if ($type->isComposite()) {
            return implode('|', array_map(
                fn($t) => $this->typeToSignature($t),
                $type->getTypes()
            ));
        }

        return $type->getName();
    }
}
```

#### 步骤 3: 配置序列化器工厂

```php
// serializer/src/SerializerConfiguration.php
#[Configuration]
class SerializerConfiguration
{
    #[Bean(name: 'serializer')]
    public function serializer(): UnifiedSerializerInterface
    {
        $type = $_ENV['SERIALIZER_TYPE'] ?? 'kuiper';

        return match ($type) {
            'valinor' => $this->valinorSerializer(),
            default => $this->kuiperSerializer(),
        };
    }

    #[Bean(name: 'kuiper.serializer')]
    public function kuiperSerializer(): Serializer
    {
        return new Serializer(null, $this->getNormalizers());
    }

    #[Bean(name: 'valinor.serializer')]
    public function valinorSerializer(): ValinorSerializerAdapter
    {
        $builder = new \CuyZ\Valinor\MapperBuilder();

        // 配置缓存
        if (($_ENV['VALINOR_CACHE_ENABLED'] ?? 'false') === 'true') {
            $cacheDir = $_ENV['VALINOR_CACHE_DIR'] ?? 'cache/valinor';
            $builder->withCache(new \CuyZ\Valinor\Cache\FileSystemCache($cacheDir));
        }

        return new ValinorSerializerAdapter($builder, $this->getNormalizers());
    }

    private function getNormalizers(): array
    {
        return [
            \DateTimeInterface::class => new \kuiper\serializer\normalizer\DateTimeNormalizer(),
            \UnitEnum::class => new \kuiper\serializer\normalizer\PhpEnumNormalizer(),
            \Exception::class => new \kuiper\serializer\normalizer\ExceptionNormalizer(),
        ];
    }
}
```

#### 步骤 4: 环境变量配置

```bash
# .env
SERIALIZER_TYPE=kuiper  # 'kuiper' or 'valinor'
VALINOR_CACHE_ENABLED=true
VALINOR_CACHE_DIR=cache/valinor
```

### 4.4 验证方式

- 测试 Kuiper 和 Valinor 实现的接口一致性
- 验证 normalizer 注册和转换
- 测试两种实现的性能对比
- 确保错误处理一致性

---

## 五、阶段三：实现类型检查编译优化

### 5.1 设计目标

- 将类型检查逻辑编译为 PHP 代码
- 减少运行时反射和类型查找开销
- 支持编译结果持久化缓存
- 通过配置开关启用

### 5.2 关键文件

- [serializer/src/compiler/TypeValidationCodeGenerator.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/compiler/TypeValidationCodeGenerator.php) - 新建
- [serializer/src/compiler/CompiledTypeValidator.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/compiler/CompiledTypeValidator.php) - 新建
- `serializer/src/compiler/CompilerCache.php` - 新建（**未落地**，编译缓存内嵌在 `CompiledTypeValidator` 内）
- [serializer/src/Serializer.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/Serializer.php) - 需要修改

### 5.3 实现步骤

#### 步骤 1: 创建类型验证代码生成器

```php
// serializer/src/compiler/TypeValidationCodeGenerator.php
namespace kuiper\serializer\compiler;

use kuiper\reflection\ReflectionTypeInterface;

class TypeValidationCodeGenerator
{
    public function generate(ReflectionTypeInterface $type): string
    {
        if ($type->isScalar()) {
            return $this->generateScalarValidator($type);
        }

        if ($type->isArray()) {
            return $this->generateArrayValidator($type);
        }

        if ($type->isComposite()) {
            return $this->generateCompositeValidator($type);
        }

        if ($type->isClass()) {
            return $this->generateClassValidator($type);
        }

        return 'true';
    }

    private function generateScalarValidator(ReflectionTypeInterface $type): string
    {
        $typeName = $type->getName();
        return match ($typeName) {
            'int' => 'is_int($value) || (is_string($value) && preg_match("/^-?\d+$/", $value))',
            'float' => 'is_float($value) || is_numeric($value)',
            'string' => 'is_string($value)',
            'bool' => 'is_bool($value) || ($value === "1" || $value === "0" || $value === 1 || $value === 0)',
            default => 'true',
        };
    }

    private function generateArrayValidator(ReflectionTypeInterface $type): string
    {
        return 'is_array($value)';
    }

    private function generateCompositeValidator(ReflectionTypeInterface $type): string
    {
        $validators = [];
        foreach ($type->getTypes() as $subType) {
            $validators[] = $this->generate($subType);
        }
        return implode(' || ', $validators);
    }

    private function generateClassValidator(ReflectionTypeInterface $type): string
    {
        return '$value instanceof '.$type->getName();
    }
}
```

#### 步骤 2: 创建编译后的类型验证器

```php
// serializer/src/compiler/CompiledTypeValidator.php
namespace kuiper\serializer\compiler;

use kuiper\reflection\ReflectionTypeInterface;
use Psr\SimpleCache\CacheInterface;

class CompiledTypeValidator
{
    private array $compiledValidators = [];

    public function __construct(
        private readonly TypeValidationCodeGenerator $generator,
        private readonly ?CacheInterface $cache = null
    ) {}

    public function validate(ReflectionTypeInterface $type, mixed $value): bool
    {
        $cacheKey = $this->getCacheKey($type);
        $validator = $this->getValidator($cacheKey, $type);
        return $validator($value);
    }

    private function getValidator(string $cacheKey, ReflectionTypeInterface $type): callable
    {
        // 1. 检查内存缓存
        if (isset($this->compiledValidators[$cacheKey])) {
            return $this->compiledValidators[$cacheKey];
        }

        // 2. 检查持久化缓存
        if ($this->cache) {
            $cachedCode = $this->cache->get('compiled_validator_'.$cacheKey);
            if (null !== $cachedCode) {
                return $this->compiledValidators[$cacheKey] = eval('return '.$cachedCode.';');
            }
        }

        // 3. 生成并编译验证器
        $code = $this->generator->generate($type);
        $validator = $this->compileValidator($code);

        // 4. 保存到缓存
        $this->compiledValidators[$cacheKey] = $validator;
        if ($this->cache) {
            $this->cache->set('compiled_validator_'.$cacheKey, $code, 86400);
        }

        return $validator;
    }

    private function compileValidator(string $code): callable
    {
        $function = eval('return function($value) { return '.$code.'; };');
        if (false === $function) {
            throw new \RuntimeException('Failed to compile type validator');
        }
        return $function;
    }

    private function getCacheKey(ReflectionTypeInterface $type): string
    {
        return md5($type->getName());
    }
}
```

#### 步骤 3: 集成到 Serializer

```php
// serializer/src/Serializer.php
use kuiper\serializer\compiler\CompiledTypeValidator;
use kuiper\serializer\compiler\TypeValidationCodeGenerator;

class Serializer implements NormalizerInterface, JsonSerializerInterface
{
    private ?CompiledTypeValidator $compiledValidator = null;

    public function __construct(
        private readonly ClassMetadataFactoryInterface $classMetadataFactory,
        private readonly array $normalizers = [],
        ?CacheInterface $cache = null,
        ?bool $enableCompilation = null
    ) {
        if ($enableCompilation ?? $this->isCompilationEnabled()) {
            $this->compiledValidator = new CompiledTypeValidator(
                new TypeValidationCodeGenerator(),
                $cache
            );
        }
    }

    private function toType(mixed $value, ReflectionTypeInterface $type): mixed
    {
        // 使用编译后的验证器
        if ($this->compiledValidator && !$this->compiledValidator->validate($type, $value)) {
            throw new TypeException('Value does not match type '.$type->getName());
        }

        // 现有的类型转换逻辑...
    }

    private function isCompilationEnabled(): bool
    {
        return ($_ENV['SERIALIZER_COMPILATION_ENABLED'] ?? 'false') === 'true';
    }
}
```

#### 步骤 4: 环境变量配置

```bash
# .env
SERIALIZER_COMPILATION_ENABLED=true
```

### 5.4 验证方式

- 运行性能基准测试，对比编译前后的性能差异
- 测试各种类型的验证准确性
- 验证编译结果缓存正确性

---

## 六、阶段四：增加结构化数组类型支持

### 6.1 设计目标

- 支持 `{key: type, key2: type}` 语法
- 扩展类型系统添加 `ShapedArrayType`
- 支持嵌套结构化数组
- 与现有类型系统无缝集成

### 6.2 关键文件

- [reflection/src/type/ShapedArrayType.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/type/ShapedArrayType.php) - 新建
- [reflection/src/parser/PhpstanTypeParser.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/parser/PhpstanTypeParser.php) - 需要修改
- [serializer/src/Serializer.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/Serializer.php) - 需要修改

### 6.3 实现步骤

#### 步骤 1: 创建结构化数组类型

```php
// reflection/src/type/ShapedArrayType.php
namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionTypeInterface;

class ShapedArrayType implements ReflectionTypeInterface
{
    public function __construct(
        private readonly array $fields,
        private readonly bool $allowsExtraFields = false
    ) {}

    public function getFields(): array
    {
        return $this->fields;
    }

    public function allowsExtraFields(): bool
    {
        return $this->allowsExtraFields;
    }

    public function getName(): string
    {
        $fields = [];
        foreach ($this->fields as $name => $type) {
            $fields[] = $name.': '.$type->getName();
        }
        return '{'.implode(', ', $fields).'}';
    }

    public function isValid(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        foreach ($this->fields as $name => $type) {
            if (!array_key_exists($name, $value)) {
                return false;
            }
            if (!$type->isValid($value[$name])) {
                return false;
            }
        }

        return true;
    }

    // 实现其他必需的方法...
}
```

#### 步骤 2: 扩展类型解析器

```php
// reflection/src/parser/PhpstanTypeParser.php
class PhpstanTypeParser
{
    public function parse(string $typeString): ReflectionTypeInterface
    {
        // 检查是否为结构化数组
        if (preg_match('/^\{(.+)\}$/', $typeString, $matches)) {
            return $this->parseShapedArray($matches[1]);
        }

        // 现有解析逻辑...
    }

    private function parseShapedArray(string $fieldsString): ShapedArrayType
    {
        $fields = [];
        $allowsExtra = false;
        $parts = $this->splitFields($fieldsString);

        foreach ($parts as $part) {
            if (trim($part) === '...') {
                $allowsExtra = true;
                continue;
            }

            [$name, $typeString] = explode(':', trim($part), 2);
            $fields[trim($name)] = $this->parse(trim($typeString));
        }

        return new ShapedArrayType($fields, $allowsExtra);
    }

    private function splitFields(string $fieldsString): array
    {
        $parts = [];
        $current = '';
        $depth = 0;

        foreach (str_split($fieldsString) as $char) {
            if ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
            } else {
                if ($char === '{' || $char === '<') ++$depth;
                elseif ($char === '}' || $char === '>') --$depth;
                $current .= $char;
            }
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }
}
```

#### 步骤 3: 集成到 Serializer

```php
// serializer/src/Serializer.php
use kuiper\reflection\type\ShapedArrayType;

class Serializer
{
    protected function denormalize(mixed $data, ReflectionTypeInterface $type): mixed
    {
        if ($type instanceof ShapedArrayType) {
            return $this->denormalizeShapedArray($data, $type);
        }

        // 现有逻辑...
    }

    private function denormalizeShapedArray(array $data, ShapedArrayType $type): array
    {
        $result = [];

        foreach ($type->getFields() as $name => $fieldType) {
            if (!array_key_exists($name, $data)) {
                throw new UnexpectedValueException("Missing field: $name");
            }
            $result[$name] = $this->denormalize($data[$name], $fieldType);
        }

        if ($type->allowsExtraFields()) {
            foreach ($data as $key => $value) {
                if (!isset($result[$key])) {
                    $result[$key] = $value;
                }
            }
        }

        return $result;
    }
}
```

### 6.4 使用示例

```php
class UserDto
{
    /**
     * @param array{name: string, age: int, email: string} $data
     */
    public static function fromArray(array $data): self
    {
        // ...
    }
}
```

### 6.5 验证方式

- 测试结构化数组类型的解析
- 验证序列化和反序列化
- 测试嵌套结构化数组

---

## 七、测试策略

### 7.1 单元测试

```php
// serializer/tests/ClassMetadataFactoryCacheTest.php
class ClassMetadataFactoryCacheTest extends TestCase
{
    public function testCacheToFile()
    {
        $cache = new ArrayCache();
        $factory = new ClassMetadataFactory(
            $this->createMockReflectionDocBlockFactory(),
            $cache
        );

        $metadata = $factory->create(TestClass::class);
        $this->assertNotNull($cache->get('class_metadata_'.TestClass::class));
    }

    public function testLoadFromCache()
    {
        // 测试从缓存加载
    }
}
```

### 7.2 性能基准测试

```php
// tests/benchmark/SerializerBenchmark.php
class SerializerBenchmark
{
    public function benchmarkWithoutCompilation()
    {
        $serializer = new Serializer($factory, [], null, false);
        $this->runBenchmark($serializer, 'Without Compilation');
    }

    public function benchmarkWithCompilation()
    {
        $serializer = new Serializer($factory, [], null, true);
        $this->runBenchmark($serializer, 'With Compilation');
    }

    public function benchmarkValinor()
    {
        $adapter = new ValinorSerializerAdapter();
        $this->runBenchmark($adapter, 'Valinor');
    }
}
```

### 7.3 集成测试

```php
// tests/integration/SerializerIntegrationTest.php
class SerializerIntegrationTest extends TestCase
{
    public function testSwitchBetweenImplementations()
    {
        $kuiper = $container->get('kuiper.serializer');
        $valinor = $container->get('valinor.serializer');

        $object = new TestObject('test', 123);

        $kuiperJson = $kuiper->toJson($object);
        $valinorJson = $valinor->toJson($object);

        $this->assertJsonStringEqualsJsonString($kuiperJson, $valinorJson);
    }
}
```

---

## 八、总结

本实施计划提供了四个关键改进的详细实现方案：

1. **持久化缓存（PSR-16）** - 立即提升性能，低风险，使用标准接口
2. **Valinor 适配器** - 用户自由选择，渐进式迁移
3. **类型检查编译优化** - 显著性能提升
4. **结构化数组支持** - 增强类型表达力

通过分阶段实施，可以逐步提升 Kuiper Serializer 的性能和功能，同时保持向后兼容性和稳定性。

**建议优先级**:
1. 阶段一（持久化缓存）- 风险低，收益高
2. 阶段二（Valinor 适配器）- 给用户更多选择
3. 阶段三（编译优化）- 性能提升显著
4. 阶段四（结构化数组）- 功能增强
