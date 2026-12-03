# Kuiper Http Client

声明式 HTTP 客户端组件：接口标 `#[HttpClient]`、方法标 `#[GetMapping]` 等映射属性，容器注入该接口即可调用——运行期生成接口代理，把方法调用转换成 HTTP 请求，JSON 响应按返回类型反序列化。底层基于 Guzzle 7，集成连接池与请求日志、重试中间件。

## 安装

```bash
composer require kuiper/http-client
```

## 使用示例

```php
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\GetMapping;
use kuiper\http\client\attribute\QueryParam;

#[HttpClient(url: 'https://api.github.com')]
interface GithubApi
{
    #[GetMapping('/users/{username}')]
    public function getUser(string $username): User;
}
```

接口经组件扫描注册为容器服务，业务类直接构造注入：

```php
final class UserSyncService
{
    public function __construct(
        private readonly GithubApi $githubApi,
    ) {
    }

    public function sync(string $username): User
    {
        // 方法调用 → GET https://api.github.com/users/{username}，响应反序列化为 User
        return $this->githubApi->getUser($username);
    }
}
```

## 文档

[HTTP 客户端模块](https://kuiper-framework.github.io/modules/http-client/)
