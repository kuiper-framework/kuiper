# 服务器形态端到端矩阵（#24）

同一份 fixture 应用（web + rpc 共存，与下游真实应用同构）分别以三种真实服务器形态启动，断言行为一致。它补的是单测/进程内集成测覆盖不到的「真实服务器 → 入口分发器 → handler 链路」差异——v0.9.4-RC4 之前的「swoole 模式 POST /rpc 全 404」缺陷只有真实起服务器才能抓到。

## 运行方式

```bash
# 全部形态（php + swoole + frankenphp）
php tests/e2e/server-modes/run.php

# 单个形态
php tests/e2e/server-modes/run.php --modes=swoole
php tests/e2e/server-modes/run.php --modes=php,frankenphp

# 换端口段（默认 18091-18093，起服务前会做占用检测）
php tests/e2e/server-modes/run.php --base-port=28091

# 排障：保留服务器进程与临时项目目录（默认跑完自动清理）
php tests/e2e/server-modes/run.php --keep
```

## 前提

| 形态 | 依赖 | 缺失时行为 |
|---|---|---|
| php | 仓库 `composer install` 完成 | 报错退出 |
| swoole | ext-swoole（本机 PHP 需加载 swoole 扩展） | 报错退出 |
| frankenphp | PATH 中有 `frankenphp`（v1.x，内嵌 PHP 8.6） | 打印原因并跳过该形态 |

三种形态共用同一 PHP 代码基座；frankenphp 的 PHP 版本（内嵌 8.6）与本机 php（如 8.2）可以不同——跨形态一致性比较按「JSON 解析后的语义」对齐，仅 php/swoole（同一 PHP）之间做逐字节 body 比较。

## 三形态如何起同一应用

runner 每个形态生成一份独立临时项目（`sys_get_temp_dir()/kuiper-e2e-server-modes-<mode>-<pid>`），内容一致：

- `vendor/autoload.php` 转发到 kuiper 仓库 autoloader，并补 `KuiperE2e\` 的 psr-4 映射；
- `vendor/autoload_runtime.php` 生成版引导：Runtime 固定为 `kuiper\runtime\Runtime`、**project_dir 必须指向临时项目根**——仓库 vendor 里的 symfony/runtime 引导模板会用自身位置算 project_dir，直接复用会让容器去读 kuiper 仓库的 composer.json，fixture 的 component_scan 全部失效（这是本脚本调试中真实踩到的坑）；
- 应用源码原样拷贝 `app/`（`public/index.php` 入口 + `src/` 配置与类）。

| 形态 | 启动命令 | 关键环境 |
|---|---|---|
| php | `php -S 127.0.0.1:<port> -t public public/index.php` | 无（Psr15Runner） |
| swoole | `php public/index.php` | `SERVER_MODE=swoole` `SWOOLE_HOST` `SWOOLE_PORT` `SWOOLE_WORKER_NUM=1` |
| frankenphp | `frankenphp run --config Caddyfile` | `PORT`；Caddyfile 由 `Caddyfile.template` 生成，worker `env SERVER_MODE frankenphp`；caddy 的 XDG 数据/配置/缓存目录隔离进临时项目 |

日志目录 `LOGGING_PATH` 都指向临时项目 `logs/`，access log 断言逐形态独立。

## 断言维度（9 项 × 每形态 + 跨形态一致性）

| case | 请求 | 断言 |
|---|---|---|
| echo-json | `GET /api/echo?name=kuiper` | 200；`{"echo":"kuiper"}`；Content-Type json；**不带**中间件头 |
| not-found | `GET /api/missing` | 404 |
| exception | `GET /api/boom` | 500（异常路由） |
| health-route | `GET /health` | 200；`{"status":"up"}`（控制器显式健康检查） |
| health-mw | `GET /healthz` | 200；`ok`（HealthyStatus 中间件健康检查） |
| middleware-get | `GET /api/admin` | 200 + `X-E2E-Tag: tagged-by-middleware`（全局中间件生效） |
| middleware-post | `POST /api/admin` | 同上（POST 也过中间件） |
| **rpc-add** | `POST /rpc` JSON-RPC `e2e.MathService.add` | 200；`result === 3`——**回归核心** |
| access-log | 请求后读 `logs/access.log` | 记录了 `/api/echo`（WebConfiguration 默认挂载的 AccessLog） |

**rpc-add 即「swoole 形态 POST /rpc 可用」的显式回归断言**：worker 重建若绕过入口 `MappedRequestHandler`（见 `runtime/src/Runtime.php` 的入口分发器优先逻辑），POST /rpc 会全部 404。汇总行会单独打印回归断言的结论。

跨形态一致性：所有 case 的状态码 + JSON 语义必须一致；php 与 swoole（同一 PHP 运行时）body 逐字节一致；frankenphp（内嵌 PHP 版本可不同）不参与逐字节比较，仍参与状态码/JSON 语义比较。

## fixture 结构

```
server-modes/
├── app/
│   ├── public/index.php            # 标准入口：取 MappedRequestHandler（web+rpc 共存）
│   └── src/
│       ├── config.php              # 日志 + 全局中间件（TagMiddleware、HealthyStatus）
│       ├── container.php           # 4 个框架 Configuration + E2eConfiguration + component_scan
│       ├── E2eConfiguration.php    # /healthz 的 HealthyStatus、TagMiddleware bean
│       ├── Controller/EchoController.php   # echo / boom / health / admin 路由
│       ├── Middleware/TagMiddleware.php    # /api/admin 打 X-E2E-Tag 响应头
│       └── Rpc/MathService.php     # #[RpcService] e2e.MathService.add
├── Caddyfile.template              # frankenphp worker 模式配置模板
├── run.php                         # 矩阵入口
└── src-runner/                     # runner 实现（HttpProbe / MatrixRunner）
```

## CI 可行性（评估结论，2026-12-04）

- **php 形态**：CI 零额外成本（GitHub Actions ubuntu-latest 自带 PHP 8.x，`composer install` 已有缓存链路）。
- **swoole 形态**：需要 `pecl install swoole`（约 2-3 分钟编译）或预编译扩展。当前 CI 的 `test.yml` 未装 swoole（swoole 相关单测在 CI skip，见 `tests/` 里 swoole skip 治理）；为 e2e 单独引入扩展安装成本不划算，故放在**独立的手动触发 workflow** 里，不进主 CI 门禁。
- **frankenphp 形态**：需要安装 frankenphp 二进制（静态单文件，下载即用，无系统依赖）。CI 未安装该二进制，保留本地人工执行。
- **结论**：最小集为 workflow_dispatch 手动触发（`php -S` + `swoole` 两形态）；frankenphp 与跨版本互操作矩阵资产成本高，保留人工触发说明。本脚本的单形态 `--modes` 设计即为分形态执行预留。

## CI 化（2026-12-08，TODO #49）

`.github/workflows/e2e.yml` 提供手动触发（`workflow_dispatch`）的最小集：
ubuntu-latest 上装 `ext-swoole`，`composer update` 后执行
`php tests/e2e/server-modes/run.php --modes=php,swoole`（默认两形态，也可只跑单形态）。
该 workflow **不进主 CI 门禁**（`test.yml`），避免每次 push 都付出扩展安装与真实起服务的成本。

- **frankenphp 形态**：CI 未安装 frankenphp 二进制，保留本地人工执行
  `php tests/e2e/server-modes/run.php --modes=frankenphp`；
- **跨版本互操作矩阵**（`tests/e2e/interop`）：需 ip-server / ip-server-client
  两个下游仓库 checkout 与真实 redis，资产不在 CI 可达范围，保留本地人工执行，
  见该目录 README。
