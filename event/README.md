# Kuiper Event

基于 [PSR-14](https://www.php-fig.org/psr/psr-14/) 的事件分发组件：监听器以 `#[EventListener]` 组件形式声明、由组件扫描自动注册，首次 `dispatch()` 时惰性初始化，并支持按自定义事件名分发。

## 安装

```bash
composer require kuiper/event
```

## 使用示例

定义事件类（普通对象即可），监听器实现 `EventListenerInterface` 并标上 `#[EventListener]`：

```php
use kuiper\event\EventListenerInterface;
use kuiper\event\attribute\EventListener;

#[EventListener]
class SendWelcomeMail implements EventListenerInterface
{
    public function __invoke(object $event): void
    {
        assert($event instanceof UserRegistered);
        // 发送欢迎邮件
    }

    public function getSubscribedEvent(): string
    {
        return UserRegistered::class;
    }
}
```

业务代码注入 PSR-14 分发器接口后分发事件：

```php
use Psr\EventDispatcher\EventDispatcherInterface;

final class UserService
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function register(string $userId): void
    {
        $this->eventDispatcher->dispatch(new UserRegistered($userId));
    }
}
```

## 文档

[事件模块](https://kuiper-framework.github.io/modules/event/)
