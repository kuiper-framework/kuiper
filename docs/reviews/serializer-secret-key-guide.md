# 序列化器安全密钥配置指南

## 概述

为了防止缓存投毒攻击,序列化器使用 HMAC 签名来验证缓存数据的完整性。**密钥配置应该在 Configuration 层完成**,而不是在业务逻辑中。

## 设计理念

### ✅ 推荐做法:在配置层管理密钥

```php
#[Configuration]
class SerializerConfiguration
{
    private function getSecretKey(): string
    {
        // 配置层负责环境变量检测和密钥生成
        $secret = getenv('KUIPER_SERIALIZER_SECRET');
        // ...
    }

    #[Bean]
    public function classMetadataFactory(): ClassMetadataFactory
    {
        return new ClassMetadataFactory(
            $reflectionDocBlockFactory,
            $cache,
            'class_metadata_',
            $logger,
            $this->getSecretKey() // ✅ 在配置层设置
        );
    }
}
```

### ❌ 不推荐做法:在业务逻辑中检测环境变量

```php
// ClassMetadataFactory 不应该直接访问环境变量
class ClassMetadataFactory
{
    private function getSecretKey(): string
    {
        // ❌ 不要这样做
        return getenv('KUIPER_SERIALIZER_SECRET') ?: fallback;
    }
}
```

**原因**:
1. **可测试性差** - 单元测试需要模拟环境变量
2. **单一职责违反** - 工厂类应该只负责创建对象
3. **配置分散** - 难以统一管理所有配置

## 密钥配置优先级

系统按以下优先级查找签名密钥:

1. **环境变量 `KUIPER_SERIALIZER_SECRET`** (推荐用于生产)
2. **环境变量 `APP_SECRET` 或 `APP_KEY`** (复用应用密钥)
3. **开发环境默认密钥** (仅开发环境)
4. **生产环境强制要求** (生产环境必须有密钥)

## 配置方法

### 方法 1: 环境变量 (推荐)

```bash
# .env 文件
KUIPER_SERIALIZER_SECRET=your-secure-random-key-here

# 或使用应用密钥
APP_SECRET=your-app-secret
```

### 方法 2: 在 Configuration 类中配置

框架已经提供了 `SerializerConfiguration` 类,已经实现了正确的密钥管理:

```php
// src/serializer/config/SerializerConfiguration.php
#[Configuration]
class SerializerConfiguration
{
    private function getSecretKey(): string
    {
        // 1. 专用环境变量
        $secret = getenv('KUIPER_SERIALIZER_SECRET');
        if (false !== $secret && '' !== $secret) {
            return $secret;
        }

        // 2. 应用密钥
        $appSecret = getenv('APP_SECRET') ?: getenv('APP_KEY');
        if (false !== $appSecret && '' !== $appSecret) {
            return hash('sha256', 'serializer:'.$appSecret);
        }

        // 3. 开发环境默认密钥
        $env = getenv('APP_ENV') ?: 'dev';
        if ('prod' !== $env) {
            return 'dev-secret-key-'.gethostname();
        }

        // 4. 生产环境必须有密钥
        throw new \InvalidArgumentException(
            "KUIPER_SERIALIZER_SECRET must be set in production.\n"
            ."Generate using: openssl rand -base64 32"
        );
    }

    #[Bean(ClassMetadataFactory::class)]
    public function classMetadataFactory(
        ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory,
        ?CacheInterface $cache,
        ?LoggerInterface $logger,
    ): ClassMetadataFactory {
        return new ClassMetadataFactory(
            $reflectionDocBlockFactory,
            $cache,
            'class_metadata_',
            $logger,
            $this->getSecretKey() // ✅ 在配置层设置
        );
    }
}
```

### 方法 3: 直接使用(不推荐)

如果需要直接创建 Serializer(不通过 DI 容器):

```php
use kuiper\serializer\Serializer;

// ⚠️ 不推荐:直接使用默认密钥
$serializer = new Serializer();

// ✅ 更好:传递密钥
$secretKey = getenv('KUIPER_SERIALIZER_SECRET') ?: 'your-secret-key';
$serializer = new Serializer(
    null,  // reflectionDocBlockFactory
    [],    // normalizers
    null,  // cache
    false, // enableCompilation
    null,  // logger
    $secretKey // ✅ 传递密钥
);
```

## 生成安全的密钥

```bash
# 生成 256 位随机密钥
openssl rand -base64 32

# 或生成十六进制密钥
openssl rand -hex 32
```

## 环境配置示例

### Docker Compose

```yaml
# docker-compose.yml
version: '3.8'
services:
  app:
    image: your-app
    environment:
      - KUIPER_SERIALIZER_SECRET=${KUIPER_SERIALIZER_SECRET}
    env_file:
      - .env.production
```

```bash
# .env.production
KUIPER_SERIALIZER_SECRET=<生成的安全密钥>
```

### Kubernetes

```yaml
# secret.yaml
apiVersion: v1
kind: Secret
metadata:
  name: app-secrets
type: Opaque
stringData:
  serializer-secret: <base64-encoded-secret>
---
# deployment.yaml
env:
  - name: KUIPER_SERIALIZER_SECRET
    valueFrom:
      secretKeyRef:
        name: app-secrets
        key: serializer-secret
```

## 最佳实践总结

### ✅ DO (推荐做法)

1. **在 Configuration 类中管理密钥**
   - 集中配置,易于维护
   - 环境隔离(dev/staging/prod)
   - 便于测试

2. **使用环境变量**
   - 生产环境: `KUIPER_SERIALIZER_SECRET`
   - 开发环境: 可使用默认密钥

3. **密钥轮换**
   - 定期更换密钥
   - 轮换时清空缓存

4. **强随机密钥**
   - 使用 `openssl rand` 或 `random_bytes`
   - 至少 32 字节长度

### ❌ DON'T (避免做法)

1. **不要在 ClassMetadataFactory 中检测环境变量**
   - 保持组件简单和可测试

2. **不要硬编码密钥**
   ```php
   // ❌ 错误
   $factory = new ClassMetadataFactory(..., 'hardcoded-secret');
   ```

3. **不要使用弱密钥**
   ```php
   // ❌ 错误
   'secret', 'password', '123456'
   ```

4. **不要在生产环境使用默认密钥**

## 测试

### 单元测试

```php
use kuiper\serializer\ClassMetadataFactory;

class MyTest extends TestCase
{
    public function testMetadataFactory(): void
    {
        // ✅ 简单清晰,无需模拟环境变量
        $factory = new ClassMetadataFactory(
            $reflectionDocBlockFactory,
            null,
            'test_',
            null,
            'test-secret-key' // ✅ 传递测试密钥
        );

        $metadata = $factory->create(MyClass::class);
        $this->assertInstanceOf(ClassMetadata::class, $metadata);
    }
}
```

### 集成测试

```php
#[Configuration]
class TestSerializerConfiguration
{
    private function getSecretKey(): string
    {
        return 'test-secret-key'; // ✅ 测试环境使用固定密钥
    }

    // ... beans
}
```

## 监控

检查日志中的警告信息:

```
WARNING: KUIPER_SERIALIZER_SECRET must be set in production.
```

如果看到此警告,说明生产环境未配置密钥。

## 参考文档

- [SerializerConfiguration.php](https://github.com/kuiper-framework/kuiper/blob/v0.9/serializer/src/config/SerializerConfiguration.php)
- [docs/serializer-security-fixes.md](serializer-security-fixes.md)
- [OWASP Key Management](https://cheatsheetseries.owasp.org/cheatsheets/Key_Management_Cheat_Sheet.html)
