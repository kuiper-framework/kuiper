# 依赖注入

依赖注入（Dependency Injection，简称 DI）是 Kuiper 框架的核心设计模式，它实现了控制反转（Inversion of Control，IoC）原则，让框架负责管理组件的生命周期和依赖关系，而不是由组件自己创建依赖。

::: tip 为什么需要依赖注入？
传统方式中，组件需要自己创建依赖，导致紧耦合和难以测试。依赖注入将依赖的创建和管理交给容器，实现了松耦合、可测试和可维护的代码架构。
:::

## 什么是依赖注入

### 定义

**依赖注入**是一种设计模式，它将对象的依赖关系从对象内部移到外部，由容器在创建对象时自动注入所需的依赖。

**控制反转（IoC）**是依赖注入的基础原则，它将程序的控制权从应用程序代码转移到框架或容器。

**容器**是实现依赖注入的核心组件，它负责：
- 创建和管理组件实例
- 解析和注入依赖关系
- 管理组件的生命周期

### 传统方式 vs 依赖注入

#### 传统方式（硬编码依赖）

```php
<?php
class UserController
{
    private UserService $userService;

    public function __construct()
    {
        // 硬编码依赖：UserController 必须知道如何创建 UserService
        $this->userService = new UserService(new DatabaseConnection());
    }

    public function getUser(int $id): array
    {
        return $this->userService->find($id);
    }
}
```

**问题**：
- 紧耦合：`UserController` 与 `UserService` 和 `DatabaseConnection` 紧密绑定
- 难以测试：无法轻松 mock 依赖进行单元测试
- 不灵活：无法更换依赖实现

#### 依赖注入方式

```php
<?php
use kuiper\di\attribute\Component;

#[Component]
class UserController
{
    public function __construct(
        private UserService $userService  // 依赖由容器自动注入
    ) {}

    public function getUser(int $id): array
    {
        return $this->userService->find($id);
    }
}
```

**优势**：
- 松耦合：`UserController` 只依赖接口，不关心具体实现
- 易于测试：可以轻松注入 mock 对象进行测试
- 灵活性：通过配置轻松更换依赖实现

## 为什么使用依赖注入

### 解决的问题

1. **硬编码依赖**：组件直接创建依赖，导致紧密耦合
2. **测试困难**：无法单独测试组件，必须包含所有依赖
3. **维护成本高**：修改依赖会影响所有使用它的代码
4. **可重用性差**：组件难以在不同环境中重用

### 带来的好处

| 好处 | 说明 | 示例 |
|------|------|------|
| **松耦合** | 组件只依赖接口，不依赖具体实现 | `UserService` 可替换为任何实现 `UserServiceInterface` 的类 |
| **可测试** | 可以注入 mock 对象进行单元测试 | 测试时注入 `InMemoryUserService` 而非真实的数据库服务 |
| **可维护** | 依赖关系清晰，易于理解和修改 | 修改 `DatabaseConnection` 配置只需改一处 |
| **可重用** | 组件可在不同环境中重用 | 同一个服务可用于开发和生产环境 |
| **延迟初始化** | 组件在需要时才创建，节省资源 | 只有实际使用时才创建数据库连接 |

### 对比总结

::: details 详细对比
**传统方式**：
- 创建对象：`new UserService()`
- 传递依赖：构造函数参数
- 管理生命周期：手动管理
- 测试：需要真实依赖

**依赖注入**：
- 创建对象：容器自动创建
- 传递依赖：容器自动注入
- 管理生命周期：容器自动管理
- 测试：可注入 mock 对象
:::

## 如何使用依赖注入

Kuiper 框架使用 PHP 8 的属性（Attributes）来声明组件和配置，让依赖注入的使用变得简洁直观。

### 基本概念

#### 1. 依赖注入容器

容器是依赖注入的核心，它负责：
- 组件注册：发现和注册可注入的组件
- 依赖解析：分析组件的依赖关系
- 对象创建：根据依赖关系创建对象
- 生命周期管理：容器中的组件统一为单例作用域，首次使用时创建、之后复用

#### 2. 组件（Component）

组件是可以被容器管理的类，使用 `#[Service]`（业务服务）或 `#[Component]`（通用组件）属性标记。

#### 3. 配置类（Configuration）

配置类是特殊的组件，使用 `#[Configuration]` 属性标记，用于定义复杂的依赖关系。

#### 4. Bean 方法

Bean 方法是在配置类中定义的方法，使用 `#[Bean]` 属性标记，用于创建和配置组件实例。

### 使用 #[Service] / #[Component] 属性

`#[Service]`（业务服务，推荐）与 `#[Component]`（语义中立的通用组件）用于标记可被容器管理的类。
`#[Service]` 继承自 `#[Component]`，两者的依赖注入行为完全等价。

```php
<?php
declare(strict_types=1);

namespace App\service;

use kuiper\di\attribute\Service;


#[Service]
class UserService
{
    public function __construct(
        private UserRepository $repository  // 依赖自动注入
    ) {}

    public function find(int $id): array
    {
        return $this->repository->findById($id);
    }
}
```

::: tip 组件命名
默认情况下，组件名称是类的完全限定名称（FQN）。可以通过 `#[Service('userService')]` 指定自定义名称。
:::

### 使用 #[Configuration] 和 #[Bean]

当需要更复杂的依赖配置时，使用配置类和 Bean 方法。

```php
<?php
declare(strict_types=1);

namespace App\attributes;

use App\repository\DatabaseUserRepository;
use App\repository\UserRepository;
use App\service\UserService;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function userRepository(): UserRepository
    {
        // 创建带配置的仓储实例
        return new DatabaseUserRepository(
            connectionString: 'mysql://localhost:3306/mydb'
        );
    }

    #[Bean]
    public function userService(UserRepository $repository): UserService
    {
        // 使用注入的仓储创建服务
        return new UserService($repository);
    }
}
```

::: tip Bean 名称规则
`#[Bean]` 未显式指定名称时，Bean 名称取**方法返回类型的完全限定名**（返回类型是类或接口时）；
返回类型是内置类型（如 `array`、`string`）或未声明返回类型时，才回退为方法名。
也可以用 `#[Bean('customName')]` 指定自定义名称。
（命名逻辑见 `di/src/ConfigurationDefinitionLoader.php` 的 `resolveBeanName()`）
:::

### 组件扫描机制

组件扫描是容器自动发现组件的机制。在 `container.php` 中配置扫描的命名空间：

```php
<?php
return [
    'component_scan' => [
        'App\\controller',   // 扫描控制器
        'App\\service',      // 扫描服务
        'App\\repository',   // 扫描仓储
    ],
    'configuration' => [
        App\attributes\AppConfiguration::class,
    ],
];
```

::: details 扫描过程
1. 容器读取 `component_scan` 配置
2. 扫描指定命名空间下的所有类文件
3. 检查类是否有 `#[Component]` 属性
4. 将找到的组件注册到容器
5. 解析组件之间的依赖关系
:::

### 构造函数注入

Kuiper 支持通过构造函数注入依赖，这是推荐的注入方式。

```php
<?php
use kuiper\di\attribute\Service;

#[Service]
class OrderService
{
    public function __construct(
        private UserService $userService,
        private PaymentService $paymentService,
        private NotificationService $notificationService
    ) {}

    public function createOrder(int $userId, array $items): Order
    {
        $user = $this->userService->find($userId);
        $payment = $this->paymentService->process($items);
        $this->notificationService->notify($user, $payment);

        return new Order($user, $items, $payment);
    }
}
```

::: tip 为什么使用构造函数注入？
- **必需依赖明确**：构造函数参数表明了组件的必需依赖
- **不可变性**：依赖在对象创建后不能改变
- **易于测试**：测试时可以轻松注入 mock 对象
- **类型安全**：PHP 类型系统提供编译时检查
:::

### 依赖注入的模式和最佳实践

#### 模式 1: 接口依赖

依赖接口而非具体实现，提高灵活性。

```php
<?php
use kuiper\di\attribute\Service;
// 定义接口
interface UserRepositoryInterface
{
    public function findById(int $id): array;
}

// 具体实现
#[Service]
class DatabaseUserRepository implements UserRepositoryInterface
{
    public function findById(int $id): array
    {
        // 数据库查询逻辑
    }
}

// 使用接口
#[Service]
class UserService
{
    public function __construct(
        private UserRepositoryInterface $repository  // 依赖接口
    ) {}
}
```

#### 模式 2: 可选依赖

使用可空类型或默认值表示可选依赖。

```php
<?php
use kuiper\di\attribute\Service;
#[Service]
class CacheService
{
    public function __construct(
        private ?LoggerInterface $logger = null  // 可选依赖
    ) {}

    private function log(string $message): void
    {
        if ($this->logger) {
            $this->logger->info($message);
        }
    }
}
```

#### 模式 3: 工厂模式

使用 Bean 方法作为工厂创建复杂对象。

```php
<?php
declare(strict_types=1);

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class HttpClientConfiguration
{
    #[Bean]
    public function httpClient(): Client
    {
        return new Client([
            'timeout' => 30,
            'retry' => 3,
        ]);
    }
}
```

::: tip 最佳实践
1. **依赖接口**：依赖抽象而非具体实现
2. **单向依赖**：避免循环依赖
3. **最小依赖**：只注入真正需要的依赖
4. **明确命名**：使用有意义的组件和参数名称
5. **文档注释**：为复杂依赖添加 PHPDoc 注释
:::

## 高级内容

### 作用域管理

容器只提供**单例作用域（Singleton）**：每个 Bean 在容器中只有一个实例，首次获取时创建，之后所有注入点复用同一个实例。框架没有请求作用域、原型作用域等其他作用域机制——HTTP 请求相关的状态请通过方法参数传递，或使用 `kuiper\web\http\ServerRequestHolder::getRequest()` 获取当前请求。

```php
<?php
declare(strict_types=1);

use kuiper\di\attribute\Component;

#[Component]
class DatabaseConnection
{
    // 整个应用只创建一次
}
```

::: tip 需要每次新实例怎么办？
容器中没有 prototype 作用域。若每次获取都需要新对象，把创建逻辑放进工厂：

```php
<?php
declare(strict_types=1);

namespace App\service;

use kuiper\di\attribute\Component;

#[Component]
class ReportFactory
{
    public function create(): Report
    {
        // 每次调用都产生新实例
        return new Report();
    }
}
```

将 `ReportFactory` 注册为单例 Bean，在调用处调用 `$factory->create()` 得到新对象；
也可以把复杂初始化逻辑放进配置类的 `#[Bean]` 方法中。
:::

### 依赖解析顺序

容器按照以下顺序解析依赖：

1. **构造函数参数**：分析构造函数参数类型
2. **容器查找**：在容器中查找匹配的组件
3. **递归解析**：递归解析依赖的依赖
4. **循环检测**：检测并报告循环依赖
5. **实例创建**：创建最终的对象实例

```php
<?php
// A 依赖 B
class A
{
    public function __construct(private B $b) {}
}

// B 依赖 C
class B
{
    public function __construct(private C $c) {}
}

// C 没有依赖
class C {}

// 容器解析顺序：C → B → A
$a = $container->get(A::class);
```

### 循环依赖问题

循环依赖是指两个或多个组件相互依赖，导致无法创建实例。

#### 循环依赖示例

```php
<?php
class A
{
    public function __construct(private B $b) {}
}

class B
{
    public function __construct(private A $a) {}  // 循环依赖！
}
```

::: warning 循环依赖会导致错误
框架没有名为 `CircularDependencyException` 的异常，实际表现分两种：

- **Bean 之间相互依赖**（构造函数或 Bean 方法参数互相引用）：在真正解析 Bean 时由 PHP-DI 抛出 `DI\DependencyException`（集成测试 `tests/integration/di/AdvancedTest.php` 对此有断言）；
- **配置类之间的循环依赖**（`#[Configuration(dependsOn: [...])]` 形成环）：在 `ContainerBuilder::addConfiguration()` 阶段抛出 `\RuntimeException`，消息形如 `Circular dependency detected in configuration classes: A -> B -> A`。
  注意 `dependsOn` 里引用的类必须实现 `kuiper\di\DefinitionConfiguration`，否则装配阶段抛 `\InvalidArgumentException`；普通的 `#[Configuration]` 类无需实现该接口。
:::

#### 解决方案

**方案 1: 使用 Setter 注入**

::: warning 实测：Setter 注入**不能**打破构造期循环
PHP-DI 在实例化期间就会执行方法注入，构造参数里的循环依赖会先抛
`DI\DependencyException`，走不到 setter。真正可行的是方案 3（重构）与延迟注入。
:::

Setter 注入必须显式标注 `#[Inject]` 才会生效（`#[Inject]` 来自 PHP-DI：`use DI\Attribute\Inject;`）：

```php
<?php
declare(strict_types=1);

use DI\Attribute\Inject;

class A
{
    private ?B $b = null;

    #[Inject]
    public function setB(B $b): void
    {
        $this->b = $b;
    }
}

class B
{
    public function __construct(private A $a) {}
}
```

**方案 2: 使用代理**

```php
<?php
declare(strict_types=1);

class A
{
    public function __construct(
        private BProxy $bProxy
    ) {}

    public function doSomething(): void
    {
        $b = $this->bProxy->getB();
        // 使用 $b
    }
}
```

**方案 3: 重构设计**

最好的解决方案是重构设计，消除循环依赖。通常这表明设计存在问题。

::: tip 避免循环依赖
- 让依赖关系单向流动（如 A → B → C）
- 引入中间层或事件系统解耦
- 重新思考职责划分
:::

## 完整示例

下面是一个完整的示例，展示依赖注入的实际应用。

```php
<?php
declare(strict_types=1);

namespace App;

use kuiper\di\attribute\Component;
use kuiper\di\attribute\Service;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

// 1. 定义接口
interface UserRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array;
}

// 2. 实现接口（#[Component] 标注后由组件扫描注册，按接口类型注入）
#[Component]
class DatabaseUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private \PDO $connection  // 连接本身由配置类里的 #[Bean] 方法提供
    ) {}

    public function findById(int $id): ?array
    {
        $stmt = $this->connection->prepare(
            "SELECT * FROM users WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}

// 3. 使用依赖的服务
#[Service]
class UserService
{
    public function __construct(
        private UserRepositoryInterface $repository,
        private ?LoggerInterface $logger = null
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getUser(int $id): array
    {
        $user = $this->repository->findById($id);

        if ($this->logger) {
            $this->logger->info("User fetched", ['id' => $id]);
        }

        return $user ?? [];
    }
}

// 4. 使用服务的控制器
#[Controller]
class UserController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private UserService $userService
    ) {}

    // 路由参数恒为 string，需要整数时自行转换
    #[GetMapping("/users/{id}")]
    public function show(string $id): ResponseInterface
    {
        return $this->json($this->userService->getUser((int) $id));
    }
}
```

## 下一步

理解了依赖注入后，您可以：

- 🏷️ [属性系统](/concepts/attributes.md) - 学习 PHP 8 属性的使用
- 🔄 [应用生命周期](/concepts/application-lifecycle.md) - 了解容器如何启动
- ⚙️ [配置系统](/concepts/configuration.md) - 掌握高级配置技巧
