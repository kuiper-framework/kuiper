# 路由定义

路由是将 URL 请求映射到控制器处理器的机制。Kuiper Web 模块使用 PHP 8 Attribute 提供简洁而强大的路由定义方式。

## 路由属性

### 基本路由属性

Web 模块为每个 HTTP 方法提供了专用的路由属性：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\PatchMapping;
use kuiper\web\attribute\OptionsMapping;
use kuiper\web\attribute\Controller;

#[Controller]
class RouteController
{
    #[GetMapping("/users")]
    public function listUsers(): array
    {
        return ['users' => []];
    }

    #[PostMapping("/users")]
    public function createUser(): array
    {
        return ['id' => 1, 'name' => 'New User'];
    }

    #[PutMapping("/users/{id}")]
    public function updateUser(int $id): array
    {
        return ['id' => $id, 'name' => 'Updated'];
    }

    #[DeleteMapping("/users/{id}")]
    public function deleteUser(int $id): array
    {
        return ['deleted' => true, 'id' => $id];
    }
}
```

### RequestMapping 通用属性

`#[RequestMapping]` 可以处理多种 HTTP 方法或自定义方法组合：

```php
<?php
use kuiper\web\attribute\RequestMapping;

#[Controller]
class MultiMethodController
{
    // 同时响应 GET 和 POST
    #[RequestMapping(mapping: "/contact", method: ["GET", "POST"])]
    public function contact(): array
    {
        return ['message' => 'Contact page'];
    }

    // 自定义方法组合
    #[RequestMapping(mapping: "/api/resource", method: ["GET", "HEAD", "OPTIONS"])]
    public function resource(): array
    {
        return ['data' => 'resource'];
    }
}
```

> **注意**：`RequestMapping` 的构造参数名是 `mapping`（路径）、`name`（路由名）、
> `method`（HTTP 方法，**单数**）——写成 `path:` / `methods:` 会抛
> `Error: Unknown named parameter $path`。

## 路径参数

### 基本参数

路径参数使用 `{参数名}` 语法定义，会自动注入到控制器方法：

```php
<?php
#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // $id 自动从路径中提取
        return ['user_id' => $id];
    }

    #[GetMapping("/posts/{postId}/comments/{commentId}")]
    public function showComment(int $postId, int $commentId): array
    {
        return ['post' => $postId, 'comment' => $commentId];
    }
}
```

访问 `/users/123` 时，`$id` 的值为 `123`。

### 可选参数

路径参数可以设置为可选，使用 `{参数名?}` 语法：

```php
<?php
#[Controller]
class OptionalParamController
{
    #[GetMapping("/posts/{category?}/{id?}")]
    public function posts(?string $category = null, ?int $id = null): array
    {
        return [
            'category' => $category ?? 'all',
            'id' => $id ?? 0,
        ];
    }
}
```

::: tip 可选参数注意事项
- 可选参数必须放在路径末尾
- 可选参数需要有默认值（通常为 `null`）
- 路径段之间的参数不能可选
:::

### 参数类型转换

路径参数会自动转换为方法参数声明的类型：

```php
<?php
#[Controller]
class TypeConversionController
{
    #[GetMapping("/users/{id}")]
    public function getUser(int $id): array  // 自动转换为 int
    {
        return ['id' => $id, 'type' => gettype($id)];
    }

    #[GetMapping("/articles/{slug}")]
    public function getArticle(string $slug): array  // 保持为 string
    {
        return ['slug' => $slug];
    }

    #[GetMapping("/dates/{date}")]
    public function getByDate(\DateTimeImmutable $date): array
    {
        // 需要自定义类型转换器
        return ['date' => $date->format('Y-m-d')];
    }
}
```

::: details 支持的类型
- `int`: 整数类型
- `float`: 浮点数类型
- `string`: 字符串类型
- `bool`: 布尔值（"true"/"false" 转换）
- 自定义类型：需要实现类型转换器
:::

## 路由命名

### 命名路由

为路由指定名称，便于在应用中引用：

```php
<?php
#[Controller]
class NamedRouteController
{
    #[GetMapping("/users", name: "user.list")]
    public function list(): array
    {
        return ['users' => []];
    }

    #[GetMapping("/users/{id}", name: "user.show")]
    public function show(int $id): array
    {
        return ['user' => $id];
    }

    #[PostMapping("/users", name: "user.create")]
    public function create(): array
    {
        return ['created' => true];
    }
}
```

::: warning 路由命名限制
- 一个方法不能有多个路由时使用 `name` 参数
- 路由名称在应用中必须唯一
:::

### 使用路由名称

在视图或其他地方使用路由名称生成 URL：

```php
<?php
// 生成 URL
$url = $routeParser->urlFor('user.show', ['id' => 123]);
// 结果: /users/123
```

在 Twig 模板中：

```twig
{{ url_for('user.show', {id: user.id}) }}
```

## 路由分组

### 控制器级别路由前缀

在控制器类上使用 `#[RequestMapping]` 为所有方法添加路由前缀：

```php
<?php
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\attribute\GetMapping;

#[Controller]
#[RequestMapping("/api/v1")]  // 所有路由的前缀
class ApiV1Controller
{
    #[GetMapping("/users")]
    public function listUsers(): array
    {
        // 实际路由: /api/v1/users
        return [];
    }

    #[GetMapping("/users/{id}")]
    public function getUser(int $id): array
    {
        // 实际路由: /api/v1/users/{id}
        return ['id' => $id];
    }

    #[GetMapping("/posts")]
    public function listPosts(): array
    {
        // 实际路由: /api/v1/posts
        return [];
    }
}
```

### 嵌套控制器分组

通过继承实现更复杂的路由分组：

```php
<?php
#[Controller]
#[RequestMapping("/admin")]
abstract class AdminController
{
    // 所有管理员控制器的基类
}

#[Controller]
class AdminUserController extends AdminController
{
    #[GetMapping("/users")]
    public function list(): array
    {
        // 实际路由: /admin/users
        return [];
    }

    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // 实际路由: /admin/users/{id}
        return ['id' => $id];
    }
}
```

## 路由约束

### 正则表达式约束

使用正则表达式限制参数格式：

```php
<?php
#[Controller]
class ConstrainedRouteController
{
    #[GetMapping("/users/{id:[0-9]+}")]
    public function getUser(int $id): array
    {
        // id 只能是数字
        return ['id' => $id];
    }

    #[GetMapping("/posts/{slug:[a-z0-9-]+}")]
    public function getPost(string $slug): array
    {
        // slug 只能是小写字母、数字和连字符
        return ['slug' => $slug];
    }

    #[GetMapping("/dates/{date:[0-9]{4}-[0-9]{2}-[0-9]{2}}")]
    public function getByDate(string $date): array
    {
        // date 必须是 YYYY-MM-DD 格式
        return ['date' => $date];
    }
}
```

::: tip 正则表达式约束
- 约束放在参数名后面的方括号中
- 约束不匹配时，路由不会被匹配
- 约束仅用于路由匹配，不验证参数值
:::

## 完整示例

下面是一个完整的用户管理控制器示例：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use App\service\UserService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\RequestMapping;

#[Controller]
#[RequestMapping("/api/v1/users")]
class UserController
{
    public function __construct(
        private UserService $userService
    ) {}

    /**
     * 列出所有用户
     * 路由: GET /api/v1/users
     */
    #[GetMapping("/", name: "user.list")]
    public function index(): array
    {
        return $this->userService->findAll();
    }

    /**
     * 显示单个用户
     * 路由: GET /api/v1/users/{id}
     */
    #[GetMapping("/{id:[0-9]+}", name: "user.show")]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }

    /**
     * 创建新用户
     * 路由: POST /api/v1/users
     */
    #[PostMapping("/", name: "user.create")]
    public function create(): array
    {
        return $this->userService->create();
    }

    /**
     * 更新用户
     * 路由: PUT /api/v1/users/{id}
     */
    #[PutMapping("/{id:[0-9]+}", name: "user.update")]
    public function update(int $id): array
    {
        return $this->userService->update($id);
    }

    /**
     * 删除用户
     * 路由: DELETE /api/v1/users/{id}
     */
    #[DeleteMapping("/{id:[0-9]+}", name: "user.delete")]
    public function delete(int $id): array
    {
        return $this->userService->delete($id);
    }

    /**
     * 用户操作
     * 路由: POST /api/v1/users/{id}/activate
     */
    #[PostMapping("/{id:[0-9]+}/activate", name: "user.activate")]
    public function activate(int $id): array
    {
        return $this->userService->activate($id);
    }
}
```

## RESTful 路由设计

遵循 REST 原则设计 API 路由：

| 方法 | 路径 | 描述 | 示例 |
|------|------|------|------|
| GET | `/users` | 列出资源 | 获取用户列表 |
| GET | `/users/{id}` | 获取单个资源 | 获取指定用户 |
| POST | `/users` | 创建资源 | 创建新用户 |
| PUT | `/users/{id}` | 完整更新资源 | 更新用户全部信息 |
| PATCH | `/users/{id}` | 部分更新资源 | 更新用户部分信息 |
| DELETE | `/users/{id}` | 删除资源 | 删除指定用户 |

::: tip RESTful 最佳实践
- 使用名词而非动词：`/users` 而非 `/getUsers`
- 使用复数形式：`/users` 而非 `/user`
- 使用嵌套资源表示关系：`/users/{id}/posts`
- 使用查询参数过滤和排序：`/users?status=active&sort=name`
:::

## 路由缓存

### 启用路由缓存

在生产环境中启用路由缓存以提高性能：

```php
// src/config.php
return [
    'web' => [
        'router_cache_path' => __DIR__ . '/../runtime/router',
    ],
];
```

### 清除路由缓存

添加新路由后需要清除缓存：

```bash
# 删除路由缓存文件
rm -f runtime/router/*
```

::: warning 开发环境建议
在开发环境中禁用路由缓存，以便自动检测路由变化。
:::

## 故障排查

### 路由不匹配

**问题**: 访问路由时返回 404

**可能原因**:
1. 路由定义不正确
2. 路由约束不匹配
3. 控制器未注册到容器
4. 组件扫描配置错误

**解决方案**:
```bash
# 检查控制器是否使用 #[Controller]
# 检查 container.php 中的 component_scan 配置
# 检查路由路径是否正确
```

### 参数未传递

**问题**: 路径参数未注入到方法

**可能原因**:
1. 参数名称不匹配
2. 参数类型声明错误
3. 路径定义不正确

**解决方案**:
```php
<?php
class UserController
{
    // 确保参数名称与路径中的占位符名称一致
    #[GetMapping("/users/{id}")]
    public function show(int $id): array  // $id 与 {id} 匹配
    {
        return [];
    }
}
```

### 路由冲突

**问题**: 多个路由匹配同一路径

**解决方案**:
```php
<?php
class UserController
{
    // 使用更具体的路由约束
    #[GetMapping("/users/{id:[0-9]+}")]  // 只匹配数字
    public function getUser(int $id): void
    {
    }

    #[GetMapping("/users/{name:[a-z]+}")]  // 只匹配字母
    public function getUserByName(string $name): void
    {
    }
}
```

## 下一步

- 学习[控制器](controller.md)以组织业务逻辑
- 了解[中间件](middleware.md)以添加认证和授权
- 查看[请求响应](request-response.md)以处理 HTTP 消息
