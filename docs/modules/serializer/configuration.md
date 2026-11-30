# 配置参考

本文档详细介绍 Kuiper Serializer 模块的配置选项，包括环境变量、元数据缓存和安全配置。

## 配置方式概述

Kuiper Serializer 支持三种配置方式，适用于不同的使用场景：

### 1. 环境变量配置（推荐）

适用于容器化部署和不同环境（开发、测试、生产）使用不同配置的场景。

**优点：**
- 无需修改代码即可调整配置
- 适合 Docker/Kubernetes 部署
- 敏感信息（如密钥）可以通过 Secrets 管理

**使用方式：**
```bash
export SERIALIZER_TYPE=kuiper
export CACHE_METADATA_ENABLED=true
```

### 2. 配置文件配置

适用于需要集中管理配置的项目，配置文件位于 `src/config.php`。

**优点：**
- 配置集中管理，易于维护
- 支持复杂的数据结构配置
- 可以添加注释说明

**使用方式：**
```php
return [
    'application' => [
        'serializer' => [
            'type' => 'kuiper',
        ],
        'cache' => [
            'metadata' => [
                'enabled' => true,
            ],
        ],
    ],
];
```

### 3. 配置类配置

适用于需要编程方式动态配置的场景，通过自定义配置类进行配置。

**优点：**
- 支持动态配置
- 可以基于运行时条件调整配置
- 适合框架扩展和插件开发

**使用方式：**

框架的 `SerializerConfiguration` 已经注册了 `SerializerInterface` Bean（按返回类型命名）。如需替换默认实现，可定义返回类型同为 `SerializerInterface` 的 Bean（后加载的配置会覆盖先加载的同名 Bean）：

```php
<?php

declare(strict_types=1);

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\serializer\Serializer;
use kuiper\serializer\SerializerInterface;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\normalizer\PhpEnumNormalizer;

#[Configuration]
class CustomSerializerConfiguration
{
    #[Bean]
    public function serializer(): SerializerInterface
    {
        // 覆盖框架默认注册后，内置 normalizer 需要自行补齐
        return new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                \UnitEnum::class => new PhpEnumNormalizer(),
            ],
        );
    }
}
```

### 配置优先级

`SerializerConfiguration` 通过 `mergeWhenAbsent` 写入默认值，因此优先级如下（高到低）：

1. **配置文件显式设置的键** - 最高优先级，`application.serializer.*` 中已有的键不会被覆盖
2. **环境变量** - 仅在配置文件未设置该键时作为默认值（如 `SERIALIZER_TYPE`）
3. **内置默认值** - 最低优先级

## 环境变量配置

### 核心配置

| 环境变量 | 默认值 | 说明 |
|---------|-------|------|
| `SERIALIZER_TYPE` | `kuiper` | 序列化器类型，可选 `kuiper` 或 `valinor` |
| `SERIALIZER_SECRET_KEY` | - | 内部签名密钥，传入编译类型验证器；生产环境必须设置 |

### 元数据缓存配置

Serializer 的元数据缓存通过 `application.cache.metadata` 配置：

| 环境变量 | 默认值 | 说明 |
|---------|-------|------|
| `CACHE_METADATA_ENABLED` | `true` | 是否启用元数据缓存（未启用时使用内存缓存） |
| `CACHE_METADATA_FILE_DIR` | `/tmp/kuiper-metadata-cache` | 文件缓存目录 |
| `CACHE_METADATA_FILE_TTL` | `3600` | 文件缓存 TTL（秒） |

### 安全配置

| 环境变量 | 默认值 | 说明 |
|---------|-------|------|
| `SERIALIZER_STRICT_MODE` | `false` | 是否启用严格模式（只允许白名单中的类） |
| `SERIALIZER_ALLOWED_CLASSES` | `''` | 允许反序列化的类白名单（逗号分隔） |

### Valinor 配置

| 环境变量 | 默认值 | 说明 |
|---------|-------|------|
| `VALINOR_CACHE_ENABLED` | `false` | 是否启用 Valinor 缓存 |
| `VALINOR_CACHE_DIR` | `cache/valinor` | Valinor 缓存目录 |

### 环境变量配置示例

```bash
# 核心配置
export SERIALIZER_TYPE=kuiper
export SERIALIZER_SECRET_KEY=$(openssl rand -base64 32)

# 元数据缓存配置（通过 application.cache.metadata）
export CACHE_METADATA_ENABLED=true
export CACHE_METADATA_FILE_DIR=/var/cache/kuiper/metadata
export CACHE_METADATA_FILE_TTL=7200

# 安全配置
export SERIALIZER_STRICT_MODE=true
export SERIALIZER_ALLOWED_CLASSES="App\Entity\User,App\Entity\Order,App\Entity\Product"
```

## 配置文件示例

完整的 `src/config.php` 配置示例：

```php
<?php

declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'serializer' => [
            // 序列化器类型: kuiper 或 valinor
            'type' => env('SERIALIZER_TYPE', 'kuiper'),

            // 签名密钥（传入编译类型验证器）
            'secret_key' => env('SERIALIZER_SECRET_KEY'),

            // Valinor 适配器配置
            'valinor' => [
                'cache_enabled' => 'true' === env('VALINOR_CACHE_ENABLED', 'false'),
                'cache_dir' => env('VALINOR_CACHE_DIR', 'cache/valinor'),
            ],

            // 反序列化安全配置
            'security' => [
                // 是否启用严格模式（只允许白名单中的类）
                'strict_mode' => 'true' === env('SERIALIZER_STRICT_MODE', 'false'),
                // 允许反序列化的类白名单（逗号分隔）
                'allowed_classes' => env('SERIALIZER_ALLOWED_CLASSES', ''),
            ],
        ],
    ],
];
```

## 元数据缓存

Serializer 默认把类元数据写入文件缓存，避免重复解析。

### 缓存机制

- **启用文件缓存（默认）**：元数据持久化到磁盘，跨请求共享
- **未启用时**：回退到内存缓存（仅进程内共享）

缓存配置通过 `application.cache.metadata` 配置项管理，由 `cache` 模块的 `CacheConfiguration` 解析。

### 配置参数

| 参数 | 类型 | 默认值 | 说明 |
|-----|------|-------|------|
| `enabled` | bool | `true` | 是否启用文件缓存 |
| `dir` | string | `sys_get_temp_dir()/kuiper-metadata-cache` | 缓存目录路径 |
| `ttl` | int | 3600 | 缓存有效期（秒） |

### 配置文件示例

```php
// src/config.php
return [
    'application' => [
        'cache' => [
            'metadata' => [
                'enabled' => true,
                'dir' => '/var/cache/kuiper/metadata',
                'ttl' => 7200,  // 2 小时
            ],
        ],
    ],
];
```

### 环境变量配置

```bash
export CACHE_METADATA_ENABLED=true
export CACHE_METADATA_FILE_DIR=/var/cache/kuiper/metadata
export CACHE_METADATA_FILE_TTL=7200
```

### 目录权限

确保 Web 服务器用户有权限读写缓存目录：

```bash
# 创建缓存目录
mkdir -p /var/cache/kuiper/metadata

# 设置权限（根据实际用户调整）
chown -R www-data:www-data /var/cache/kuiper
chmod -R 755 /var/cache/kuiper
```

### 清理缓存

```bash
# 手动清理文件缓存
rm -rf /var/cache/kuiper/metadata/*
```

也可以从容器取出 `metadataCache` Bean 清理：

```php
/** @var \Psr\Container\ContainerInterface $container */
$cache = $container->get('metadataCache');
$cache->clear();
```

## 安全配置

Serializer 提供多种安全机制来保护反序列化操作，防止潜在的安全漏洞。

### 严格模式

严格模式下，只允许反序列化白名单中指定的类，有效防止反序列化漏洞攻击。白名单非空即视为启用严格模式，`strict_mode` 仅用于在启动时校验白名单是否为空。

#### 启用严格模式

```php
// src/config.php
return [
    'application' => [
        'serializer' => [
            'security' => [
                'strict_mode' => true,
                // 必须是逗号分隔的字符串
                'allowed_classes' => 'App\Entity\User,App\Entity\Order,App\Entity\Product',
            ],
        ],
    ],
];
```

::: warning allowed_classes 必须是字符串
`SerializerConfiguration` 只在 `allowed_classes` 为字符串时执行 `explode(',')`。写成数组会被忽略，白名单为空；此时开启 `strict_mode` 会在启动时抛出「Strict mode is enabled but no allowed classes are configured」。
:::

#### 环境变量配置

```bash
export SERIALIZER_STRICT_MODE=true
export SERIALIZER_ALLOWED_CLASSES="App\Entity\User,App\Entity\Order,App\Entity\Product"
```

### 白名单配置

白名单是逗号分隔的类名字符串，支持以下形式：

```text
# 完整类名
App\Entity\User

# 命名空间后缀通配符（匹配该命名空间下的所有类）
App\Entity\*

# 多个类（逗号分隔）
App\Entity\User,App\Entity\Order
```

### 危险类黑名单

未启用严格模式（白名单为空）时，Serializer 会拦截以下已知危险类：

- **反射类**：`ReflectionClass`, `ReflectionFunction`, `ReflectionMethod`, `ReflectionProperty`
- **网络/XML 类**：`SoapClient`, `SimpleXMLElement`, `DOMDocument`
- **文件写入风险类**：`GuzzleHttp\Cookie\FileCookieJar`, `Monolog\Handler\RotatingFileHandler`, `Swift_KeyCache_DiskKeyCache`
- **其他**：`SplObjectStorage`

::: tip 严格模式优先
配置了白名单后只检查白名单，不再检查黑名单。两者不是叠加关系。
:::

### 安全最佳实践

1. **生产环境启用严格模式**
   ```bash
   export SERIALIZER_STRICT_MODE=true
   export SERIALIZER_ALLOWED_CLASSES="App\Entity\*"
   ```

2. **设置签名密钥**
   ```bash
   # 生成随机密钥
   export SERIALIZER_SECRET_KEY=$(openssl rand -base64 32)
   ```

3. **限制 JSON 大小**
   `fromJson()` 的输入上限固定为 10MB（`Serializer::MAX_JSON_SIZE`），不可配置。若需要更严格的限制，应在 Web/网关层限制请求体大小。

4. **监控反序列化异常**
   ```php
   use kuiper\serializer\exception\ClassNotFoundException;
   use kuiper\serializer\exception\NotSerializableException;
   use kuiper\serializer\exception\SerializeException;

   try {
       $object = $serializer->fromJson($json, $className);
   } catch (ClassNotFoundException $e) {
       // 记录安全日志
       $logger->warning('Attempt to deserialize non-existent class', [
           'message' => $e->getMessage(),
       ]);
   } catch (NotSerializableException $e) {
       // 记录安全日志
       $logger->warning('Attempt to deserialize non-serializable class', [
           'message' => $e->getMessage(),
       ]);
   } catch (SerializeException $e) {
       // 白名单/黑名单拦截也在这里
       $logger->warning('Deserialization rejected', [
           'message' => $e->getMessage(),
       ]);
   }
   ```

5. **定期更新白名单**
   - 定期审查白名单中的类
   - 移除不再使用的类
   - 添加新需要的类

## Valinor 适配器

Kuiper 支持使用 CuyZ/Valinor 作为底层序列化引擎，提供更强大的类型推断和错误报告功能。

### 切换到 Valinor

#### 通过环境变量

```bash
export SERIALIZER_TYPE=valinor
```

#### 通过配置文件

```php
// src/config.php
return [
    'application' => [
        'serializer' => [
            'type' => 'valinor',
            'valinor' => [
                'cache_enabled' => true,
                'cache_dir' => 'cache/valinor',
            ],
        ],
    ],
];
```

### Valinor 配置选项

| 选项 | 类型 | 默认值 | 说明 |
|-----|------|-------|------|
| `cache_enabled` | bool | false | 是否启用 Valinor 编译缓存 |
| `cache_dir` | string | `cache/valinor` | 缓存目录路径 |

### Valinor 与 Kuiper 序列化器对比

| 特性 | Kuiper Serializer | Valinor Adapter |
|-----|-------------------|-----------------|
| **性能** | 优秀（内置元数据缓存） | 优秀（编译缓存） |
| **类型支持** | PHP 8 + PHPDoc | PHP 8 + 高级类型推断 |
| **错误报告** | 标准异常 | 映射错误被包装为 `SerializeException`，原始 `MappingError` 可从 `getPrevious()` 获取 |
| **配置复杂度** | 简单 | 中等 |
| **框架集成** | 深度集成 | 适配器模式 |
| **学习曲线** | 低 | 中等 |
| **适用场景** | 通用场景 | 复杂类型映射 |

### 选择建议

**使用 Kuiper Serializer：**
- 需要深度框架集成
- 使用框架内置的 Normalizer 系统
- 配置简单，开箱即用
- 大多数常规场景

**使用 Valinor Adapter：**
- 需要处理复杂的类型映射
- 需要详细的验证错误信息
- 已有 Valinor 使用经验
- 复杂的领域模型映射

### Valinor 使用示例

```php
use CuyZ\Valinor\Mapper\MappingError;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\SerializerInterface;

class OrderController
{
    public function __construct(
        private readonly SerializerInterface $serializer
    ) {}

    public function createOrder(Request $request): Response
    {
        try {
            $order = $this->serializer->fromJson(
                $request->getBody()->getContents(),
                Order::class
            );
        } catch (SerializeException $error) {
            // 适配器统一把 Valinor 的映射错误包装成 SerializeException
            $previous = $error->getPrevious();
            $messages = $previous instanceof MappingError
                ? array_map(
                    static fn ($message) => $message->body(),
                    iterator_to_array($previous->messages())
                )
                : [$error->getMessage()];

            return $this->json(['errors' => $messages], 400);
        }

        // 处理订单...
    }
}
```

### 安装 Valinor

`kuiper/serializer` 已把 `cuyz/valinor` 声明为依赖，使用该组件时通常无需单独安装。如果项目单独引用 Valinor：

```bash
composer require cuyz/valinor
```

## 配置检查清单

部署到生产环境前，请检查以下配置：

- 设置了 `SERIALIZER_SECRET_KEY` 环境变量
- 启用了元数据缓存（`CACHE_METADATA_ENABLED=true`）
- 配置了合适的缓存目录（`CACHE_METADATA_FILE_DIR`）
- 生产环境启用严格模式（`SERIALIZER_STRICT_MODE=true`）
- 配置了允许反序列化的类白名单
- 缓存目录有正确的读写权限

## 常见问题

### Q: 缓存不生效怎么办？

检查以下几点：
1. 确认 `CACHE_METADATA_ENABLED` 设置为 `true`
2. 检查缓存目录是否存在且有写权限
3. 查看日志中是否有缓存相关错误

### Q: 如何清理缓存？

```bash
# 清理元数据文件缓存（目录取 CACHE_METADATA_FILE_DIR）
rm -rf /var/cache/kuiper/metadata/*

# 如果启用了 Valinor 缓存，同时清理其缓存目录
rm -rf /var/cache/kuiper/valinor/*
```

### Q: 严格模式下反序列化失败？

检查 `SERIALIZER_ALLOWED_CLASSES` 是否包含了需要反序列化的所有类。

### Q: Valinor 和 Kuiper 序列化器可以共存吗？

可以，通过配置可以切换，但同一时刻只能使用一种实现。
