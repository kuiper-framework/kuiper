# 序列化器安全密钥配置指南

## 概述

为了防止缓存投毒攻击,序列化器使用 HMAC 签名来验证缓存数据的完整性。签名密钥的安全性至关重要。

## 密钥配置优先级

系统按以下优先级查找签名密钥:

1. **构造函数传入** (最安全,推荐用于应用程序)
2. **环境变量 `KUIPER_SERIALIZER_SECRET`** (推荐用于生产环境)
3. **环境变量 `APP_SECRET` 或 `APP_KEY`** (如果已设置)
4. **基于服务器特征的回退密钥** (不推荐,仅用于开发)

## 配置方法

### 方法 1: 通过构造函数传入 (推荐)

```php
use kuiper\serializer\Serializer;

// 生成强随机密钥 (应从安全配置中读取)
$secretKey = 'your-secure-random-key-here';

$serializer = new Serializer(
    null,  // ReflectionDocBlockFactory
    [],    // normalizers
    null,  // cache
    false, // enableCompilation
    null,  // logger
    $secretKey  // ✅ 直接传入密钥
);
```

### 方法 2: 通过环境变量配置 (推荐用于生产环境)

```bash
# 在 .env 文件中
KUIPER_SERIALIZER_SECRET=your-secure-random-key-here

# 或使用现有的应用密钥
APP_SECRET=your-app-secret
```

### 方法 3: 依赖注入容器配置

```php
// container.php
return [
    'serializer' => [
        'secret_key' => getenv('KUIPER_SERIALIZER_SECRET'),
    ],
];
```

## 生成安全的密钥

### 使用 OpenSSL 生成随机密钥

```bash
# 生成 256 位 (32 字节) 随机密钥
openssl rand -base64 32

# 或生成十六进制密钥
openssl rand -hex 32
```

### 使用 PHP 生成密钥

```php
// 生成强随机密钥
$secretKey = bin2hex(random_bytes(32));

// 输出并保存到安全位置
echo $secretKey;
```

## 安全最佳实践

### ✅ 推荐做法

1. **使用强随机密钥**
   - 长度至少 32 字节 (256 位)
   - 使用加密安全的随机数生成器
   - 包含大小写字母、数字和特殊字符

2. **环境隔离**
   ```bash
   # 开发环境
   KUIPER_SERIALIZER_SECRET=dev-secret-key-123

   # 生产环境
   KUIPER_SERIALIZER_SECRET=prod-secure-random-key-xyz
   ```

3. **定期轮换密钥**
   - 每季度或半年更换一次密钥
   - 轮换时需要清空缓存

4. **密钥存储**
   - 使用密钥管理服务 (AWS KMS, HashiCorp Vault)
   - 或存储在环境变量中
   - **切勿**将密钥硬编码在代码中
   - **切勿**将密钥提交到版本控制系统

### ❌ 避免的做法

1. **不要使用弱密钥**
   ```php
   // ❌ 错误示例
   $serializer = new Serializer(null, [], null, false, null, 'password');
   $serializer = new Serializer(null, [], null, false, null, '123456');
   $serializer = new Serializer(null, [], null, false, null, 'secret');
   ```

2. **不要在代码中硬编码密钥**
   ```php
   // ❌ 错误
   class MyClass {
       private const SECRET = 'hardcoded-secret';
   }
   ```

3. **不要在 .env 文件中提交密钥到仓库**
   ```bash
   # .gitignore
   .env
   .env.local
   .env.*.local
   ```

4. **不要在不同环境使用相同密钥**

## 密钥轮换流程

### 步骤 1: 生成新密钥

```bash
# 生成新密钥
NEW_SECRET=$(openssl rand -base64 32)
echo "New secret: $NEW_SECRET"
```

### 步骤 2: 更新配置

```bash
# 更新环境变量
export KUIPER_SERIALIZER_SECRET="$NEW_SECRET"
```

### 步骤 3: 清空旧缓存

```bash
# 清空 Redis 缓存
redis-cli FLUSHDB

# 或清空文件缓存
rm -rf cache/serializer/*
```

### 步骤 4: 重启应用

```bash
# 重启 PHP-FPM
sudo systemctl restart php-fpm

# 或重启 Swoole 服务
bin/console restart
```

## 验证密钥配置

### 检查是否使用了回退密钥

如果看到以下警告日志,说明密钥未正确配置:

```
WARNING: Using fallback secret key for metadata signature.
Please set KUIPER_SERIALIZER_SECRET environment variable for better security.
```

### 测试密钥配置

```php
use kuiper\serializer\Serializer;

// 配置日志以查看警告
$logger = new \Monolog\Logger('test');
$logger->pushHandler(new \Monolog\Handler\StreamHandler('php://stdout'));

$serializer = new Serializer(
    null,
    [],
    null,
    false,
    $logger
);

// 如果看到警告,说明密钥未正确配置
```

## 生产环境配置示例

### Docker / Docker Compose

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
  name: serializer-secret
type: Opaque
stringData:
  secret-key: <base64-encoded-secret>
---
# deployment.yaml
apiVersion: apps/v1
kind: Deployment
spec:
  template:
    spec:
      containers:
        - name: app
          env:
            - name: KUIPER_SERIALIZER_SECRET
              valueFrom:
                secretKeyRef:
                  name: serializer-secret
                  key: secret-key
```

### AWS ECS / Fargate

```bash
# 在 ECS 任务定义中设置环境变量
aws ecs register-task-definition \
  --family my-app \
  --container-definitions '[{
    "name": "app",
    "environment": [
      {
        "name": "KUIPER_SERIALIZER_SECRET",
        "value": "your-secret-key"
      }
    ]
  }]'
```

## 监控和审计

### 日志监控

监控以下日志:
- 密钥回退警告 (WARNING 级别)
- 签名验证失败 (WARNING 级别)
- 缓存读写失败 (WARNING 级别)

### 安全审计

定期检查:
1. 密钥是否定期轮换
2. 是否使用回退密钥
3. 环境变量是否正确设置
4. 密钥强度是否符合要求

## 故障排查

### 问题: 签名验证失败

**症状**: `Metadata signature verification failed`

**原因**:
- 密钥不匹配
- 缓存数据使用了旧密钥
- 缓存数据被篡改

**解决方案**:
1. 验证密钥配置是否一致
2. 清空缓存: `redis-cli FLUSHDB` 或删除缓存文件
3. 检查日志确认使用的是哪个密钥

### 问题: 使用了回退密钥

**症状**: 看到 "Using fallback secret key" 警告

**解决方案**:
1. 设置 `KUIPER_SERIALIZER_SECRET` 环境变量
2. 或在构造函数中传入密钥
3. 重启应用

## 参考资源

- [OWASP Key Management Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Key_Management_Cheat_Sheet.html)
- [NIST Random Number Generation Recommendations](https://csrc.nist.gov/publications/detail/sp/800-90a/rev-1/final)
- [PHP random_bytes() Documentation](https://www.php.net/manual/en/function.random-bytes.php)

## 总结

- ✅ 使用强随机密钥 (至少 32 字节)
- ✅ 通过环境变量或构造函数配置
- ✅ 定期轮换密钥
- ✅ 不同环境使用不同密钥
- ❌ 不要硬编码密钥
- ❌ 不要使用弱密钥
- ❌ 不要在版本控制中存储密钥
