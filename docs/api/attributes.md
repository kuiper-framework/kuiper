# 属性参考

> 本文档由脚本自动生成，请勿手动编辑

Kuiper 框架使用 PHP 8 Attribute（属性）进行声明式配置。

## 目录

### [依赖注入属性](#依赖注入属性)

### Service

**命名空间**: `kuiper\di\attribute`

**用法**:

```php
use kuiper\di\attribute\Service;

#[Service(
    ?string $value = NULL,
    ?string $description = NULL
)]
```

**示例**:

// 请参考模块文档查看示例

### Component

**命名空间**: `kuiper\di\attribute`

**用法**:

```php
use kuiper\di\attribute\Component;

#[Component(
    ?string $value = NULL
)]
```

**示例**:

```php
#[Component]
class UserService
{
    public function getUser(int $id): User
    {
        return User::find($id);
    }
}
```

### Configuration

**命名空间**: `kuiper\di\attribute`

**用法**:

```php
use kuiper\di\attribute\Configuration;

#[Configuration(
    array $dependsOn = array (
)
)]
```

**示例**:

```php
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function myService(): MyService
    {
        return new MyService();
    }
}
```

### Bean

**命名空间**: `kuiper\di\attribute`

**用法**:

```php
use kuiper\di\attribute\Bean;

#[Bean(
    ?string $name = NULL
)]
```

**示例**:

```php
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function myService(): MyService
    {
        return new MyService();
    }
}
```

### [Web 框架属性](#web-框架属性)

### Controller

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\Controller;

#[Controller(
    ?string $value = NULL
)]
```

**示例**:

```php
#[Controller]
class UserController
{
    #[GetMapping("/users")]
    public function list(): array
    {
        return ['users' => []];
    }
}
```

### GetMapping

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\GetMapping;

#[GetMapping(
    array|string $mapping,
    string $name = ''
)]
```

**示例**:

```php
#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function get(int $id): array
    {
        return ['id' => $id];
    }
}
```

### PostMapping

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\PostMapping;

#[PostMapping(
    array|string $mapping,
    string $name = ''
)]
```

**示例**:

// 请参考模块文档查看示例

### PutMapping

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\PutMapping;

#[PutMapping(
    array|string $mapping,
    string $name = ''
)]
```

**示例**:

// 请参考模块文档查看示例

### DeleteMapping

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\DeleteMapping;

#[DeleteMapping(
    array|string $mapping,
    string $name = ''
)]
```

**示例**:

// 请参考模块文档查看示例

### PatchMapping

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\PatchMapping;

#[PatchMapping(
    array|string $mapping,
    string $name = ''
)]
```

**示例**:

// 请参考模块文档查看示例

### RequestMapping

**命名空间**: `kuiper\web\attribute`

**用法**:

```php
use kuiper\web\attribute\RequestMapping;

#[RequestMapping(
    array|string $mapping,
    string $name = '',
    array $method = array (
)
)]
```

**示例**:

// 请参考模块文档查看示例

