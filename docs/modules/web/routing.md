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
    public function updateUser(string $id): array
    {
        // 路由参数恒为字符串
        return ['id' => (int) $id, 'name' => 'Updated'];
    }

    #[DeleteMapping("/users/{id}")]
    public function deleteUser(string $id): array
    {
        return ['deleted' => true, 'id' => (int) $id];
    }
}
```

### RequestMapping 通用属性

`#[RequestMapping]` 可以处理多种 HTTP 方法或自定义方法组合：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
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

::: warning 注意
`RequestMapping` 的构造参数名是 `mapping`（路径）、`name`（路由名）、
`method`（HTTP 方法，**单数**）——写成 `path:` / `methods:` 会抛
`Error: Unknown named parameter $path`。
:::

## 路径参数

### 基本参数

路径参数使用 `{参数名}` 语法定义，按**位置**注入到控制器方法：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(string $id): array
    {
        // $id 从路径中提取，恒为字符串
        return ['user_id' => (int) $id];
    }

    #[GetMapping("/posts/{postId}/comments/{commentId}")]
    public function showComment(string $postId, string $commentId): array
    {
        return ['post' => (int) $postId, 'comment' => (int) $commentId];
    }
}
```

访问 `/users/123` 时，`$id` 的值是字符串 `'123'`。

### 可选参数

FastRoute 通过**方括号**定义可选段，可选参数只能放在路径末尾：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class OptionalParamController
{
    // 依次匹配 /posts、/posts/tech、/posts/tech/42
    #[GetMapping("/posts[/{category}[/{id}]]")]
    public function posts(?string $category = null, ?string $id = null): array
    {
        return [
            'category' => $category ?? 'all',
            'id' => null !== $id ? (int) $id : 0,
        ];
    }
}
```

::: warning 不要写成 {param?}
FastRoute 不支持 `{category?}` 这种写法，整段会被当作字面量，
`/posts`、`/posts/tech` 都将匹配不到（404）。可选段必须使用方括号
`[/{category}]` 语法，且只能位于路径末尾。
:::

::: tip 可选参数注意事项
- 可选段必须放在路径末尾
- 对应的方法参数需要有默认值（通常为 `null`）
- 即使是可选参数，取到的值仍然是字符串
:::

### 参数恒为字符串

路径参数按位置注入，且**不做任何类型转换**——框架没有实现类型转换器，
参数值永远是 `string`。需要 `int`、日期等类型时，在方法体内自行强转或解析：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class TypeController
{
    #[GetMapping("/users/{id}")]
    public function getUser(string $id): array
    {
        $userId = (int) $id;  // 自行转换为 int
        return ['id' => $userId];
    }

    #[GetMapping("/articles/{slug}")]
    public function getArticle(string $slug): array
    {
        return ['slug' => $slug];
    }

    #[GetMapping("/dates/{date}")]
    public function getByDate(string $date): array
    {
        // 日期参数同样是字符串，需要自行解析
        $dateTime = new \DateTimeImmutable($date);

        return ['date' => $dateTime->format('Y-m-d')];
    }
}
```

::: danger 不要声明非 string 参数
路由参数按位置注入且不做类型转换。把参数声明为 `int`、`\DateTimeImmutable`
等类型，一旦路由匹配就会抛出 `TypeError`。参数类型请统一声明为 `string`。
:::

## 路由命名

### 命名路由

为路由指定名称，便于在应用中引用：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;

#[Controller]
class NamedRouteController
{
    #[GetMapping("/users", name: "user.list")]
    public function list(): array
    {
        return ['users' => []];
    }

    #[GetMapping("/users/{id}", name: "user.show")]
    public function show(string $id): array
    {
        return ['user' => (int) $id];
    }

    #[PostMapping("/users", name: "user.create")]
    public function create(): array
    {
        return ['created' => true];
    }
}
```

::: warning 路由命名限制
- 一个方法标注多条路由（`mapping` 为数组）时不能设置 `name` 参数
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
    public function getUser(string $id): array
    {
        // 实际路由: /api/v1/users/{id}
        return ['id' => (int) $id];
    }

    #[GetMapping("/posts")]
    public function listPosts(): array
    {
        // 实际路由: /api/v1/posts
        return [];
    }
}
```

### 多控制器共用路径前缀

::: warning #[RequestMapping] 不会被继承
路由属性只读取**当前类**上的标注，父类上的 `#[RequestMapping]` 不会被子类继承。
不要试图通过抽象基类统一添加前缀——每个控制器都要各自标注完整的路径前缀。
:::

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\RequestMapping;

#[Controller]
#[RequestMapping("/admin/users")]  // 前缀必须在每个控制器上重复标注
class AdminUserController
{
    #[GetMapping("")]  // 空前缀路径，实际路由为 /admin/users
    public function list(): array
    {
        // 实际路由: /admin/users
        return [];
    }

    #[GetMapping("/{id:[0-9]+}")]
    public function show(string $id): array
    {
        // 实际路由: /admin/users/{id}
        return ['id' => (int) $id];
    }
}
```

如果多个控制器共享同一段前缀，可以把前缀定义为类常量，在属性中引用，
避免多处硬编码不一致：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\RequestMapping;

class AdminRoutes
{
    public const PREFIX = '/admin';
}

#[Controller]
#[RequestMapping(AdminRoutes::PREFIX . '/posts')]
class AdminPostController
{
    #[GetMapping("")]
    public function list(): array
    {
        // 实际路由: /admin/posts
        return [];
    }
}
```

## 路由约束

### 正则表达式约束

使用正则表达式限制参数格式：

```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class ConstrainedRouteController
{
    #[GetMapping("/users/{id:[0-9]+}")]
    public function getUser(string $id): array
    {
        // id 只能是数字（取到的仍是字符串）
        return ['id' => (int) $id];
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
- 约束写在参数名后面的花括号内，用 `:` 分隔：`{id:[0-9]+}`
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
    public function show(string $id): array
    {
        return $this->userService->find((int) $id);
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
    public function update(string $id): array
    {
        return $this->userService->update((int) $id);
    }

    /**
     * 删除用户
     * 路由: DELETE /api/v1/users/{id}
     */
    #[DeleteMapping("/{id:[0-9]+}", name: "user.delete")]
    public function delete(string $id): array
    {
        return $this->userService->delete((int) $id);
    }

    /**
     * 用户操作
     * 路由: POST /api/v1/users/{id}/activate
     */
    #[PostMapping("/{id:[0-9]+}/activate", name: "user.activate")]
    public function activate(string $id): array
    {
        return $this->userService->activate((int) $id);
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

::: warning 尚未实现
当前版本没有实现路由缓存：不存在 `router_cache_path` 配置键和
`ROUTER_CACHE_PATH` 环境变量，也没有缓存清理命令。路由在每次容器启动时由
`AttributeProcessor` 重新扫描注册，旧文档中提到的「启用路由缓存」配置请忽略。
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
1. 路由没有匹配（先确认是否返回 404）
2. 方法参数个数与路径占位符个数不一致——参数按位置注入
3. 参数类型声明不是 `string`，路由匹配后抛出 `TypeError`

**解决方案**:
```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class UserController
{
    #[GetMapping("/users/{id}")]
    public function show(string $id): array  // 参数恒为 string，个数与占位符一致
    {
        return ['id' => (int) $id];
    }
}
```

### 路由冲突

**问题**: 多个路由匹配同一路径

**解决方案**:
```php
<?php
declare(strict_types=1);

namespace App\controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]
class UserController
{
    // 使用更具体的路由约束
    #[GetMapping("/users/{id:[0-9]+}")]  // 只匹配数字
    public function getUser(string $id): void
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
