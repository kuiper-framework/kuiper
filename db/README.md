# Kuiper Db

基于 PDO 的数据库访问层：连接池管理（Swoole 池，无 Swoole 环境退化为单连接）、查询构建器（基于 aura/sqlquery）、实体属性映射（`#[Entity]` / `#[Column]`）、CRUD 仓储基类与事务管理。

## 安装

```bash
composer require kuiper/db
```

## 使用示例

定义实体与仓储，业务代码直接注入使用：

```php
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Table;
use kuiper\db\AbstractCrudRepository;
use kuiper\db\attribute\Repository;
use kuiper\db\Criteria;

#[Entity]
#[Table('users')]
class User
{
    #[Id]
    #[GeneratedValue]
    private ?int $id = null;

    #[Column('user_name')]
    private string $userName;
}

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

连接信息通过 `application.database` 配置（driver / host / port / user / password / name 等），详见配置指南。

## 文档

[数据库模块](https://kuiper-framework.github.io/modules/db/)
