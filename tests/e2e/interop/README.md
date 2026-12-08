# ip-server ↔ ip-server-client 跨版本互操作矩阵（#25）

把两轮 minikube 手工验证（2026-12-03，报告与原始输出在
`/home/yewenbin/orca/workspaces/ipx/report/`）固化为**本机可重复执行**的矩阵：
client 侧（ip-server-client 的 v0.8 / v0.9 分支）× server 侧（ip-server 的
v0.8 master / v0.9 feat 分支）× 3 IP，共 4 组合 × 3 IP = 12 case + 4 项版本一致性检查。

## 运行方式

> **CI 状态（TODO #49）**：不进 CI——需要 ip-server / ip-server-client 两个下游
> 仓库 checkout、真实 redis 与 swoole，资产不在 GitHub runner 可达范围，
> 保留本机人工执行。服务器形态矩阵（`tests/e2e/server-modes`）的 php/swoole
> 两形态已由 `.github/workflows/e2e.yml` 手动触发覆盖。

```bash
# 默认参数（两仓在默认位置、端口 18101-18103、本机 redis）
php tests/e2e/interop/run.php

# 自定义两仓位置 / 端口段 / redis
php tests/e2e/interop/run.php --ip-server=<path> --ip-client=<path> \
    --base-port=28101 --redis-host=<host>

# 排障：保留进程与 worktree（默认跑完全部清理）
php tests/e2e/interop/run.php --keep
```

runner 每次运行：从两仓**分支引用**创建 4 个 detached worktree（不触碰原仓
工作区）→ vendor 缺失时 `composer install`（有 composer 全局缓存，二次运行
不再拉包）→ 起本地 mock 上游桩 + 两个 server → 跑矩阵 → 断言 → 清理。
已验证连续多次运行结果一致、跑完临时目录 / worktree 记录 / 端口全部干净。

## 依赖前提

| 依赖 | 用途 | 说明 |
|---|---|---|
| ip-server / ip-server-client 本地 checkout | worktree 源 | 默认 `/home/yewenbin/work/common-services/{ip-server,ip-server-client}`，`--ip-server`/`--ip-client` 可覆盖 |
| ext-swoole | server A | v0.8 只有 swoole 形态（`kuiper\swoole\Application::run()`，`APP_JSONRPC_PORT` 监听） |
| redis 实例 | server A 缓存 | v0.8 默认 Redis 缓存驱动，缺省连接报错；v0.9 server 用文件缓存不依赖 redis |
| composer 网络 | 首次 vendor | packagist 可达；后续运行命中 composer 缓存 |
| PHP ≥ 8.2 | 全部 | server B 与两个 client 都是普通 CLI / php -S，无额外扩展 |

与 minikube 版的差异：本机版 server B 用 php -S（Psr15Runner）而非 FrankenPHP
（CI/本机无 frankenphp 镜像时也能跑；互操作矩阵关注协议层兼容，与 HTTP 运行
形态无关——服务器形态差异由 `tests/e2e/server-modes/` 矩阵单独覆盖）。

## 矩阵与断言

### 环境

| 角色 | 来源分支 | 启动方式 | 关键配置 |
|---|---|---|---|
| mock | `tests/e2e/interop/mock-aliyun-ip.php` | `php -S` | 复刻 minikube aliyun-ip-mock：私有网段（192.168/10/172.16-31）→ `{"code":102}`，其余 → `{"code":100,"result":{固定完整字段}}` |
| server A | ip-server `master`（v0.8） | swoole 常驻 | `APP_ALIYUN_IP_ENDPOINT` 指向 mock；缓存走 redis |
| server B | ip-server `feat/kuiper-v9-otel`（v0.9.4） | `php -S public/index.php` | **`RPC_SERVER_CODEC=tars`（必需）**；文件缓存；OTEL 关 |
| client C | ip-server-client `feature/kuiper-v08-client` | `php src/index.php query <ip> --json` | env `JSONRPC_CLIENT_…IPSERVANT__ENDPOINT` |
| client D | ip-server-client `feature/kuiper-v09-otel` | 同上 | env `RPC_WINWIN_IP_IPOBJ__HOST/__PORT` |

### 断言（kuiper 0.9.4 起的新语义）

- **成功 IP（8.8.8.8 / 1.1.1.1）**：client stdout 是 JSON 且七字段完整精确
  （country=中国、province=浙江省、city=杭州市、district=西湖区、
  districtCode=330100、longitude=120.13、latitude=30.26）。
- **业务错误 IP（192.168.1.1）**：stdout「查询失败：错误码 **1011402**」。
  注意 0.9.4 起上游业务错误码**原样透传**——ip-server 两分支均已把业务校验
  移出 `catch (\Exception)`，1011402/1011403 不再归并 1011400（minikube
  报告 §6.1 时代的 1011400 归并行为已修复，断言按新语义写死 1011402）。
  本地实测 4 组合全部透传成功：
  - C→A：v0.8 原生 PHP-serialize 报文，v0.8 client 正常反序列化；
  - C→B：v0.9 JSON 错误报文，v0.8 client `unserialize()` 仍会 Notice（stderr
    可见），但降级路径保留外层 `error.code`，业务语义正确（1011402 +
    「非公共IP地址」）；
  - D→A：v0.8 PHP-serialize 错误报文，v0.9.4 client 已能兼容解析
    （minikube 报告 §6.3 时代 RC4 的「零容忍」行为已修复），干净返回；
  - D→B：同为 JSON 报文，直接解析。
- **版本一致性**：各 worktree `composer.lock` 的 `kuiper/*` 包版本无 0.8/0.9
  混搭（`kuiper/component-installer` 是 composer 插件工具包，版本体系独立，
  不参与检查）。

## 本地化踩坑记录（与 minikube 实验的差异点）

1. **`variables_order=EGPCS`**：v0.8 `JsonRpcClientFactory::envOptions()` 只遍历
   `$_ENV`，CLI 默认 `variables_order=GPCS` 不含 E，proc 注入的 endpoint 环境
   变量进不了 `$_ENV`，表现为「URI must include a scheme and host」。minikube
   客户端镜像的 php.ini 配了 EGPCS 所以没暴露。runner 统一用
   `php -d variables_order=EGPCS` 调 client。
2. **server B 必须显式配上游与 codec**：漏 `APP_ALIYUN_IP_ENDPOINT` 会把上游
   调用失败归并成 1011400（客户端看到「接口调用失败」而非空字段，与
   minikube 报告 §7 的 codec 静默空字段是两种不同的错配失败模式）；漏
   `RPC_SERVER_CODEC=tars` 会静默空字段（不报错）。
3. **worktree 的 untracked 产物**：server 运行会往 worktree 写 `logs/`、
   `cache/`，`git worktree remove --force` 可能拒删，runner 已做物理兜底清理。

## 与 minikube 报告结论的对照

| 报告结论 | 本地矩阵现状 |
|---|---|
| §1 C→B 报 1011400 + unserialize Notice | **新语义已改**：两分支透传 1011402；Notice 仍在（stderr）但业务码正确 |
| §6.3 v0.9 client 解 v0.8 错误报文零容忍 | **已修复**（0.9.4 stable）：D→A 干净返回 1011402 |
| §6.4 A 业务错误 HTTP 500 / B 200 | 与断言无关（client 按 `jsonrpc.error` 判断），矩阵不依赖 HTTP 状态 |
| §7 codec 配错静默空字段 | runner 显式 `RPC_SERVER_CODEC=tars` 固化正确配置，README 记录错配失败模式 |
| §8 0.9.4-RC4 无 rpc-access.log | kuiper 本地 v0.9 HEAD 已含（`tests/e2e/server-modes` 矩阵亦断言 access log） |
