---
layout: home

hero:
  name: Kuiper Framework
  text: 现代化的 PHP 微服务框架
  tagline: 类似 Spring Boot 的开发体验，基于 PHP 8+ 属性和 PSR 标准
  actions:
    - theme: brand
      text: 快速开始
      link: /guide/getting-started
    - theme: alt
      text: 查看文档
      link: /guide/installation

features:
  - icon: ⚡️
    title: 依赖注入
    details: 基于 PHP-DI 容器，支持组件扫描和属性配置
  - icon: 🎯
    title: Web 框架
    details: 基于 Slim 4，提供路由、控制器、中间件和视图支持
  - icon: 🔌
    title: RPC 通信
    details: 灵活的传输层，支持 HTTP、TCP 和 Swoole 协程
  - icon: 💾
    title: 缓存系统
    details: PSR-6/PSR-16 兼容，支持多级缓存和 Redis
  - icon: 📝
    title: 日志组件
    details: 基于 Monolog，支持层次化配置和 Swoole 协程
  - icon: 🚀
    title: Swoole 集成
    details: 连接池、协程支持，高性能异步操作
---

::: info 📌 当前文档对应 v0.9.4（stable）
v0.9.4 已于 2026-12-04 发布；v0.10 开发中，开发期文档改动会随下次发版上站。
[v0.8 及更早版本文档](https://github.com/wenbinye/kuiper/tree/v0.8/docs)
已归档只读（原 kuiper.wiki 在线站已下线）。
:::

## 为什么选择 Kuiper？

- **PHP 8.2+**: 使用最新 PHP 特性，包括属性、只读属性、联合类型
- **PSR 标准**: 遵循 PSR-3（日志）、PSR-6/PSR-16（缓存）、PSR-7（HTTP）、PSR-11（容器）
- **属性配置**: 使用 PHP 8 Attribute 声明式配置，类似 Spring Boot
- **灵活扩展**: 模块化设计，按需使用各个组件

## 快速开始

Kuiper 按组件独立发包，按需引入（子包会自动带上各自的第三方依赖）：

```bash
# 最小 Web 应用：运行时入口 + Web 框架（自带 PSR-17 实现 nyholm/psr7）
composer require kuiper/runtime:^0.9 kuiper/web:^0.9

# 启动内置服务器（最后一个参数是 Symfony Runtime 入口）
php -S localhost:8000 -t public vendor/autoload_runtime.php
```

完整步骤见 [快速开始](/guide/getting-started)。

## 文档维护

文档的**单一来源是 kuiper-framework/kuiper 仓库的 `docs/`**（与代码同仓、同 PR，不会漂移）。

- 改文档 → 在 `docs/` 下编辑并提交；
- 发布 tag（`v*`）时，`Deploy Docs` workflow 从该 tag commit 构建文档快照
  （与发布代码严格同 commit，开发期 push 不上站），并把产物推送到
  [kuiper-framework.github.io](https://github.com/kuiper-framework/kuiper-framework.github.io)
  的 main 分支（该仓 Pages 以分支模式直接发布，推送即上线）；
  发版窗口外的文档勘误走热修通道：手动触发 workflow_dispatch 从
  `v0.9` 最新 commit 出站；
- 线上站点：https://kuiper-framework.github.io/

约定：

- 文档中的源码链接统一指向发布仓的包路径
  `https://github.com/kuiper-framework/kuiper/blob/v0.9/<包>/src/…`
  （发布仓是 monorepo 布局，`<包>` 如 `cache`、`http-client`、`rpc`）；
- PHPDoc 里的泛型尖括号（`iterable<string, mixed>`）在正文里必须转义，
  否则 VitePress 的 Vue 编译器会把它当成 HTML 标签导致构建失败——
  API 文档由 `composer docs:api` 生成，生成器已统一转义；
- `reviews/`、`ideas/`、`superpowers/` 是内部归档文档，不对外发布
  （见 `.vitepress/config.ts` 的 `srcExclude`），也不参与死链检查。

## 文档导航

- [快速入门](/guide/getting-started) - 10 分钟上手 Kuiper
- [示例工程](/guide/examples) - 110 个可运行的示例，文档代码块都能跑
- [v0.9 迁移说明](/guide/migration-v0.9) - 从 v0.8 升级的破坏性变更与迁移动作
- [核心概念](/concepts/dependency-injection) - 理解框架核心原理
- [模块文档](/modules/di/) - 各模块详细使用指南
- [v0.8 及更早版本文档](https://github.com/wenbinye/kuiper/tree/v0.8/docs) -
  旧版文档已归档到旧仓（只读维护）；原 kuiper.wiki 在线站已下线
