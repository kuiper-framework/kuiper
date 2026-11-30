# API 参考

Kuiper 框架的完整 API 参考。

## 内容

- [属性参考](/api/attributes) - 所有可用属性的详细说明
- [接口参考](/api/interfaces) - 公共接口和类的文档
- [OpenAPI 规范](/api/openapi.json) - Web 模块的 OpenAPI 规范（即将推出）

## 快速查找

### 按模块

| 模块 | 属性 | 接口 |
|------|------|------|
| 依赖注入 | @Component, @Configuration, @Bean | ContainerBuilderInterface |
| Web 框架 | @Controller, @GetMapping, @PostMapping | ControllerInterface |
| RPC | - | RpcClientInterface, TransporterInterface |
| 缓存 | - | CacheItemPoolInterface, CacheInterface |
| 日志 | - | LoggerInterface, LoggerFactoryInterface |

### 按用途

| 用途 | 相关属性 |
|------|----------|
| 定义组件 | @Component, @Configuration, @Bean |
| 路由定义 | @GetMapping, @PostMapping, @RequestMapping |
| 依赖注入 | - |
| 请求处理 | - |

## 文档说明

本文档由脚本自动生成，与代码保持同步。如需重新生成，请运行：

```bash
php scripts/generate-api-docs.php
```
