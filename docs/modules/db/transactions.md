# 事务

## 概述

事务统一通过 `TransactionManagerInterface` 使用，`transaction()` 接收一个回调，回调内抛出任何异常都会回滚，正常返回则提交：

```php
<?php

declare(strict_types=1);

use kuiper\db\TransactionManagerInterface;

class OrderService
{
    public function __construct(
        private readonly TransactionManagerInterface $transactionManager
    ) {
    }

    public function placeOrder(string $userId, array $items): void
    {
        $this->transactionManager->transaction(function () use ($userId, $items): void {
            // ... 多个仓储写操作，共享同一个事务连接
        });
    }
}
```

回调的返回值原样透传给调用方。

## 两种实现

| 实现 | 装配条件 | 行为 |
|------|----------|------|
| `PooledTransactionManager`（默认注册） | 总是 | `transaction()` 从连接池**借出**连接，在其上开启事务，结束后归还；回调内的仓储操作自动走同一连接 |
| `TransactionManager` | 不单独注册（供实现参考/测试） | 直接绑定一个 `ConnectionInterface`，`beginTransaction()` / `commit()` / `rollBack()` |

容器里 `TransactionManagerInterface` 绑定的是 `PooledTransactionManager`（`DbConfiguration` 注册）。它在池化环境（Swoole）下保证事务期间连接独占、事务结束立即归还；非池化环境（单连接池）下等价于普通事务。

### 回调内如何走同一连接

`ConnectionPool`（Swoole 版）按**协程 ID** 缓存连接：同一协程内的 `take()` 拿到的是同一条连接；`release()` 时若连接仍在事务中（`inTransaction()`）则不真正归还池。因此事务回调内（同一协程）仓储与 Statement 执行拿到的正是事务开始的那条连接，事务提交后连接才回到池里。业务不需要手动传递连接对象。

## 嵌套与异常语义

- **回滚**: 回调抛出任何 `\Throwable` 时回滚并原样抛出
- **提交**: 回调正常返回即提交
- **嵌套调用**: `transaction()` 内再调 `transaction()` **不会开启内层事务**——`TransactionManager` 检测到连接已在事务中（`inTransaction()`）时直接复用同一连接执行回调，不做 `beginTransaction()`，也不做独立提交。**内层回调抛出的异常会一路冒泡到最外层，最外层捕获后回滚整个事务**（内层的写操作一并回滚，无法只回滚内层）。业务代码避免嵌套，用「一个业务事务一个回调」组织
- **死锁**: 死锁错误（SQLSTATE `40001`、MySQL 错误码 1205/1213）被翻译为 `DeadlockException`，捕获后可在新事务中重试，见[事件与可观测](events-and-observability)的异常翻译

## 事务中的仓储操作

仓储方法在事务回调内调用时自动加入当前事务——仓储内部不自己开事务，连接由池统一定位：

```php
<?php

declare(strict_types=1);

use kuiper\db\Criteria;
use kuiper\db\TransactionManagerInterface;

$transactionManager->transaction(function () use ($userRepository, $orderRepository): void {
    $user = $userRepository->findById('u-1');
    $userRepository->updateBy(
        Criteria::create()->where('id', 'u-1'),
        ['balance' => 0]
    );
    $orderRepository->insert($order);
    // 回调结束统一提交；任何一步抛异常则全部回滚
});
```

## 相关页面

- [配置指南](configuration) - 连接池的装配条件
- [事件与可观测](events-and-observability) - 死锁等异常的领域翻译
