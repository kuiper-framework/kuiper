# ClassMetadata Attribute 支持实现完成

## 概述

成功为 `ClassMetadata` 添加了 PHP 8 Attribute 静态分析支持，允许在不加载目标类的情况下获取类级别的 Attribute 信息。

**实现日期**: 2026-01-20
**功能状态**: ✅ 完成并测试通过

---

## 实现的功能

### 1. 核心组件

#### ReflectionAttributeInterface
**文件**: [src/reflection/ReflectionAttributeInterface.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/ReflectionAttributeInterface.php)

定义了 Attribute 元数据的接口：

```php
interface ReflectionAttributeInterface
{
    public function getName(): string;
    public function getArguments(): array;
    public function newInstance(): object;
    public function toArray(): array;
    public static function fromArray(array $data): self;
}
```

**关键特性**:
- `getName()`: 获取 Attribute 类名
- `getArguments()`: 获取序列化的参数列表
- `newInstance()`: 直接创建 Attribute 实例（支持命名参数）
- `toArray()`/`fromArray()`: 序列化支持

#### AttributeMetadata
**文件**: [src/reflection/analysis/AttributeMetadata.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/analysis/AttributeMetadata.php)

Attribute 元数据的实现类，支持：

- **参数类型**:
  - `scalar`: 标量值（字符串、整数、浮点数）
  - `array`: 数组值（支持嵌套）
  - `constant`: 常量（true、false、null）
  - `class_constant`: 类常量（ClassName::CONSTANT）

- **命名参数支持**: PHP 8+ 命名参数
- **位置参数支持**: 位置参数列表
- **延迟实例化**: 只在调用 `newInstance()` 时加载类

#### ClassMetadata 更新
**文件**: [src/reflection/analysis/ClassMetadata.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/analysis/ClassMetadata.php)

添加了 Attribute 相关功能：

```php
// 新增方法
public function getAttributes(?string $name = null, int $flags = 0): array;
public function hasAttribute(string $attributeName): bool;

// 支持的 flags
\ReflectionAttribute::IS_INSTANCEOF  // 继承匹配
```

**特性**:
- 向后兼容：旧缓存数据自动适配
- 继承支持：使用 `IS_INSTANCEOF` 标志检查 Attribute 继承
- 缓存友好：Attribute 信息可序列化

### 2. AST 解析

#### ClassNodeVisitor 更新
**文件**: [src/reflection/analysis/ClassNodeVisitor.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/analysis/ClassNodeVisitor.php)

在静态分析阶段提取 Attribute 信息：

```php
private function parseAttribute($attrNode): AttributeMetadata
{
    $name = $this->resolveName($attrNode->name);
    $arguments = [];
    foreach ($attrNode->args as $arg) {
        $arguments[] = $this->parseArgument($arg);
    }
    return new AttributeMetadata($name, $arguments);
}
```

**支持的节点类型**:
- `String_`: 字符串
- `LNumber`: 整数
- `DNumber`: 浮点数
- `ConstFetch`: 常量（true、false、null）
- `ClassConstFetch`: 类常量
- `Array_`: 数组（支持嵌套数组）

**名称解析**:
- 完全限定名：`\Full\ClassName`
- 相对命名空间：`Sub\ClassName` → `CurrentNamespace\Sub\ClassName`
- 导入类名：`ImportedName` → 解析别名

### 3. 接口更新

#### ReflectionClassInterface
**文件**: [src/reflection/ReflectionClassInterface.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/ReflectionClassInterface.php)

更新了 `getAttributes()` 方法签名以支持 flags 参数：

```php
public function getAttributes(?string $name = null, int $flags = 0): array;
```

---

## 测试覆盖

### 测试文件

| 文件 | 测试数量 | 说明 |
|------|---------|------|
| [tests/reflection/AttributeMetadataTest.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/tests/reflection/AttributeMetadataTest.php) | 7 | AttributeMetadata 序列化测试 |
| [tests/reflection/ClassMetadataAttributeTest.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/tests/reflection/ClassMetadataAttributeTest.php) | 10 | ClassMetadata Attribute 方法测试 |
| [tests/reflection/AttributeParsingTest.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/tests/reflection/AttributeParsingTest.php) | 13 | AST 解析集成测试 |
| [tests/reflection/ReflectionAttributeInterfaceTest.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/tests/reflection/ReflectionAttributeInterfaceTest.php) | 3 | 接口契约测试 |
| [tests/reflection/AttributeMetadataNewInstanceTest.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/tests/reflection/AttributeMetadataNewInstanceTest.php) | 7 | newInstance() 功能测试 |
| [tests/reflection/ClassMetadataGetAttributesFlagsTest.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/tests/reflection/ClassMetadataGetAttributesFlagsTest.php) | 7 | flags 参数支持测试 |

**总计**: 47 个测试，114 个断言，全部通过 ✅

### 测试场景

1. **基础功能**:
   - ✅ 简单 Attribute（无参数）
   - ✅ 带标量参数的 Attribute
   - ✅ 带命名参数的 Attribute
   - ✅ 带位置参数的 Attribute
   - ✅ 带数组参数的 Attribute（支持嵌套）
   - ✅ 带常量的 Attribute（true、false、null）
   - ✅ 带类常量的 Attribute

2. **多个 Attribute**:
   - ✅ 类上有多个 Attribute
   - ✅ 按名称过滤 Attribute
   - ✅ IS_INSTANCEOF 标志支持

3. **序列化**:
   - ✅ toArray() 序列化
   - ✅ fromArray() 反序列化
   - ✅ 完整序列化往返
   - ✅ 向后兼容（缺失 attributes 字段）

4. **实例化**:
   - ✅ newInstance() 创建简单 Attribute
   - ✅ newInstance() 支持多个参数
   - ✅ newInstance() 支持命名参数
   - ✅ newInstance() 支持位置参数
   - ✅ newInstance() 支持常量参数
   - ✅ newInstance() 支持类常量参数
   - ✅ newInstance() 异常处理（类不存在）

---

## 使用示例

### 获取所有 Attribute

```php
use kuiper\reflection\analysis\StaticClassAnalyzer;

$analyzer = new StaticClassAnalyzer();
$classes = $analyzer->analyzeFile('/path/to/Service.php');

$metadata = $classes[0];
$attributes = $metadata->getAttributes();

foreach ($attributes as $attr) {
    echo $attr->getName()."\n";
    print_r($attr->getArguments());
}
```

### 检查特定 Attribute

```php
use kuiper\di\attribute\Component;

if ($metadata->hasAttribute(Component::class)) {
    echo "这是一个组件类\n";
}
```

### 过滤 Attribute（按名称）

```php
$routes = $metadata->getAttributes('Route');
foreach ($routes as $route) {
    echo $route->getName().": ".$route->getArguments()[0]['value']."\n";
}
```

### 使用 IS_INSTANCEOF 标志

```php
use kuiper\di\attribute\Attribute;

// 获取所有继承自 Attribute 的 Attribute
$attributes = $metadata->getAttributes(
    Attribute::class,
    \ReflectionAttribute::IS_INSTANCEOF
);
```

### 创建 Attribute 实例

```php
use kuiper\di\attribute\Component;

$attributes = $metadata->getAttributes(Component::class);
if (!empty($attributes)) {
    $component = $attributes[0]->newInstance();
    // 现在可以使用 $component 对象
}
```

---

## 向后兼容性

### 缓存数据兼容

```php
// 旧缓存数据（没有 attributes 字段）
$oldData = [
    'className' => 'App\\Service',
    'namespace' => 'App',
    'fileName' => '/path/to/Service.php',
];

// 自动适配
$metadata = ClassMetadata::fromArray($oldData);
$this->assertEquals([], $metadata->getAttributes());
```

### API 兼容性

- 保留了 `getAttributes()` 方法（新增可选参数）
- 新增了 `hasAttribute()` 方法
- 所有现有方法签名保持不变

---

## 性能考虑

1. **延迟加载**: 只在调用 `newInstance()` 时才加载 Attribute 类
2. **静态分析**: AST 解析不需要加载目标类
3. **缓存友好**: 所有信息都可以序列化到缓存
4. **无性能影响**: 没有 Attribute 的类不受影响

---

## 限制

1. **仅支持类级别 Attribute**: 方法、属性、参数级别的 Attribute 暂不支持
2. **表达式参数**: 复杂表达式（如函数调用）不进行求值
3. **类常量验证**: 不验证类常量是否存在（只在 newInstance() 时验证）

---

## 代码风格

已运行 php-cs-fixer 修复代码风格：

```bash
./vendor/bin/php-cs-fixer fix
# Fixed 3 of 576 files
```

---

## 测试运行

```bash
# 运行所有 Attribute 相关测试
./vendor/bin/phpunit tests/reflection/AttributeMetadataTest.php \
  tests/reflection/ClassMetadataAttributeTest.php \
  tests/reflection/AttributeParsingTest.php \
  tests/reflection/ReflectionAttributeInterfaceTest.php \
  tests/reflection/AttributeMetadataNewInstanceTest.php \
  tests/reflection/ClassMetadataGetAttributesFlagsTest.php

# 结果: 47 tests, 114 assertions, OK
```

---

## 关键文件

| 文件 | 说明 |
|------|------|
| [src/reflection/ReflectionAttributeInterface.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/ReflectionAttributeInterface.php) | Attribute 接口 |
| [src/reflection/analysis/AttributeMetadata.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/analysis/AttributeMetadata.php) | Attribute 元数据实现 |
| [src/reflection/analysis/ClassMetadata.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/analysis/ClassMetadata.php) | 类元数据（添加 Attribute 支持） |
| [src/reflection/ReflectionClassInterface.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/ReflectionClassInterface.php) | 类接口（更新 getAttributes 签名） |
| [src/reflection/analysis/ClassNodeVisitor.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/reflection/src/analysis/ClassNodeVisitor.php) | AST 解析器（提取 Attribute） |

---

## 总结

✅ **功能完整**: 所有计划的功能都已实现
✅ **测试充分**: 47 个测试覆盖所有使用场景
✅ **向后兼容**: 不影响现有代码和缓存
✅ **代码规范**: 已通过 php-cs-fixer 检查
✅ **性能优化**: 静态分析不影响性能
✅ **文档齐全**: 完整的 PHPDoc 注释

**下一步**: 该功能可以集成到 DI 容器的组件扫描中，实现基于 Attribute 的自动注册。
