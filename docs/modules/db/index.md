# 数据库模块

`kuiper/db` 提供基于 PDO 的数据库访问层：连接池管理、查询构建器（基于 [aura/sqlquery](https://github.com/aura-framework/sqlquery)）、实体属性映射（`#[Entity]` / `#[Column]` 等）、CRUD 仓储基类、事务管理与可选的表分片。类型转换由 `AttributeConverter` 体系完成，枚举、日期时间、JSON 都有内置实现。

## 特性

- **连接池**: 集成 [Swoole 连接池](/modules/swoole/connection-pool)；无 Swoole 环境自动退化为单连接
- **属性映射**: `#[Entity]` / `#[Table]` / `#[Column]` / `#[Id]` 声明实体，命名策略自动蛇形转换
- **CRUD 仓储**: `AbstractCrudRepository` 提供 insert / update / findBy / delete 全套方法
- **查询构建**: `Criteria` 面向对象构建查询条件，`QueryBuilder` 底层生成 SQL
- **事务**: `TransactionManagerInterface` 统一事务边界，池化环境下自动借还连接
- **表分片**: `#[ShardKey]` + 路由规则按分片键定位库表，支持月表、哈希等策略
- **可观测性**: SQL 执行事件（`StatementQueriedEvent` 等）+ 可选 OpenTelemetry 埋点 + SQL 日志
- **异常翻译**: SQLSTATE / 驱动错误码翻译为 `DataAccessException` 体系的领域异常

## 快速开始

### 1. 配置连接

```php
<?php

declare(strict_types=1);

// src/config.php —— 环境变量已由 DbConfiguration 预置默认值，业务按需覆盖
use function kuiper\helper\env;

return [
    'application' => [
        'database' => [
            'driver' => env('DB_DRIVER', 'mysql'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => (int) env('DB_PORT', '3306'),
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD', env('DB_PASS')),
            'name' => env('DB_NAME'),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
        ],
    ],
];
```

环境变量清单见[配置指南](configuration)。

### 2. 定义实体

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use kuiper\db\attribute\Entity;
use kuiper\db\attribute\Column;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\UpdateTimestamp;

#[Entity]
#[Table('users')]
class User
{
    #[Id]
    #[GeneratedValue]
    private ?int $id = null;

    #[Column('user_name')]
    private string $userName;

    private string $email;

    #[CreationTimestamp]
    private ?\DateTimeInterface $createdAt = null;

    #[UpdateTimestamp]
    private ?\DateTimeInterface $updatedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    // ... 其余 getter/setter
}
```

属性映射规则：`#[Column]` 显式列名优先，否则按属性名蛇形转换（`userName` → `user_name`）；表名同理（`#[Table]` 优先，否则实体类短名蛇形化，可带全局前缀）。完整属性清单见[CRUD 仓储](crud-repository)。

### 3. 定义仓储

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use kuiper\db\AbstractCrudRepository;
use kuiper\db\attribute\Repository;
use kuiper\db\Criteria;

#[Repository(User::class)]
class UserRepository extends AbstractCrudRepository
{
    public function findByEmail(string $email): ?User
    {
        /** @var User|null */
        return $this->findFirstBy(Criteria::create()
            ->where('email', $email));
    }
}
```

`#[Repository]` 继承自 `#[Service]`——仓储类即 DI 组件，业务代码直接注入使用。

### 4. 注入使用

```php
<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use kuiper\db\TransactionManagerInterface;

class UserService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly TransactionManagerInterface $transactionManager,
    ) {
    }

    public function register(string $userName, string $email): User
    {
        return $this->transactionManager->transaction(function () use ($userName, $email): User {
            $user = new User();
            $user->setUserName($userName);
            $user->setEmail($email);

            return $this->userRepository->insert($user);
        });
    }

    public function getByEmail(string $email): ?User
    {
        return $this->userRepository->findByEmail($email);
    }
}
```

查询条件的完整写法（`Criteria`、数组、callable）见[查询构建](query-builder)。

## 架构概览

```mermaid
graph TB
    subgraph 业务层
        SVC[业务服务]
        REPO[UserRepository<br/>extends AbstractCrudRepository]
    end

    subgraph kuiper/db
        MM[MetaModel<br/>实体元数据：列名/主键/转换器]
        CONV[AttributeConverterRegistry<br/>枚举/日期/JSON 转换]
        QB[QueryBuilder<br/>aura/sqlquery]
        STMT[Statement<br/>绑定参数、执行、事件]
    end

    subgraph 连接层
        TXN[TransactionManager<br/>事务边界]
        POOL[ConnectionPool<br/>Swoole 池或单连接]
        CONN[Connection extends PDO<br/>事件与异常翻译]
    end

    subgraph 可观测
        EVT[StatementQueriedEvent 等事件]
        LOG[LogStatementQuery]
        TRACE[TraceDbQuery]
    end

    SVC --> REPO
    REPO --> MM
    REPO --> QB
    MM --> CONV
    QB --> STMT
    STMT --> POOL
    POOL --> CONN
    TXN --> POOL
    STMT --> EVT
    EVT --> LOG
    EVT --> TRACE
```

**数据流向说明**：

1. **写入路径**: 实体 → `MetaModel::freeze()` 按转换器转列值 → QueryBuilder 组装 SQL → Statement 执行
2. **读取路径**: SQL 结果行 → `MetaModel::thaw()` 反向转换 → 实体对象
3. **连接**: Statement / TransactionManager 从连接池借连接；连接丢失类错误自动重连重试一次
4. **观测**: 每次执行分发事件，日志监听器与 OTel 埋点按需挂载

## 文档导航

- [配置指南](configuration) - 连接配置与环境变量
- [CRUD 仓储](crud-repository) - 实体属性与仓储方法
- [查询构建](query-builder) - Criteria 与 QueryBuilder
- [事务](transactions) - TransactionManager
- [分片](sharding) - 表分片路由
- [类型转换](converters) - AttributeConverter
- [事件与可观测](events-and-observability) - SQL 事件、日志与异常翻译
- [测试](testing) - 数据库测试方式

## 相关资源

- [aura/sqlquery 文档](https://github.com/aura-framework/sqlquery)
- [Swoole 连接池](/modules/swoole/connection-pool)
