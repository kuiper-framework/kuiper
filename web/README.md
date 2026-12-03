# Kuiper Web

基于 [Slim 4](https://www.slimframework.com/) 的 Web 框架组件：路由、控制器、中间件、视图与会话。

## 安装

```bash
composer require kuiper/web
```

组件开箱即用：自带 PSR-17 实现 `nyholm/psr7`（slim 创建 App 需要的
`ResponseFactory` 等工厂由 `HttpMessageFactoryConfiguration` 自动装配）。
想换实现可改装 `slim/psr7` 或 `laminas/laminas-diactoros`，并通过
`WEB_HTTP_FACTORY=slim|laminas-diactoros`（或配置 `application.web.http_factory`）切换。

> **完整应用还需要 kuiper/runtime**：`kuiper/web` 是组件层的 Web 能力包，不含应用引导。
> 可运行的完整应用需要 `kuiper/runtime`（生成 `vendor/autoload_runtime.php` 运行时入口、
> 加载配置、构建容器）。`kuiper/runtime` 已列在 suggest 中——组件层 require 引导层
> 会倒挂分层，构建完整应用时请显式 `composer require kuiper/runtime kuiper/web`。

## 使用示例

```php
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;

#[Controller]
class HelloController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping('/hello')]
    public function hello(): array
    {
        return $this->json(['message' => 'Hello, World!']);
    }
}
```

## 文档

[Web 模块](https://kuiper-framework.github.io/modules/web/)
