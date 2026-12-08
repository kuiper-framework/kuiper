# API 参考文档（phpDocumentor）落地说明 — 2026-12-04

对应 `docs/TODO.md` #38：站点此前只有自研生成器（`composer docs:api` →
`docs/api/{attributes,interfaces,exceptions}.md`）的**概览级**参考，没有类/方法级
API 文档。本记录落地 phpDocumentor 的**最小可用配置**，并如实记载验证状态。

## 交付物

| 文件 | 作用 |
|---|---|
| `tools/phpdoc.dist.xml` | phpDocumentor v3 配置：覆盖 16 个包的 `src/`，输出 `docs/build/api/`，缓存 `docs/build/.phpdoc-cache/` |
| `tools/bin/generate-phpdoc.sh` | 生成脚本（见下） |
| `.gitignore` | 忽略 `/docs/build/`（产物不进 git）与 `/bin/.phpdocumentor/`（本地安装副本） |

生成产物**不进 git**：`docs/build/` 整体忽略，跑一次本地生成即可查看。

## 使用方式

刻意**没有**动 `Justfile` 与 `composer.json`（本轮其他 worker 并行修改的面），
phpDocumentor 本体也不进 `require-dev`——它依赖很重（40+ 包），不适合随仓库安装。

```bash
# 探测顺序：$PHPDOC → PATH 上的 phpDocumentor → tools/bin/.phpdocumentor/ 本地副本
tools/bin/generate-phpdoc.sh

# 探测不到时自动安装到 tools/bin/.phpdocumentor/（composer create-project）
tools/bin/generate-phpdoc.sh --install

# 或手动指定已有副本（任意位置）：
PHPDOC=/path/to/phpdocumentor/bin/phpdoc tools/bin/generate-phpdoc.sh
```

安装方式（二选一，等价）：

```bash
tools/bin/generate-phpdoc.sh --install
composer create-project --no-dev phpdocumentor/phpdocumentor tools/bin/.phpdocumentor
```

> 入口是 **`bin/phpdoc`**（create-project 的产物布局里 vendor/bin 下没有
> `phpDocumentor` 链接），脚本已按此路径探测。

## 验证状态：已验证 ✅

本地实测（2026-12-04，PHP 8.2.35，phpDocumentor **3.9.0**）：

- `tools/bin/generate-phpdoc.sh` 退出码 0，耗时约 12 秒；
- 产物 1436 个 HTML，其中类页面 662 个；
- 16 个包命名空间页 `namespaces/kuiper-<包>.html` **逐一核对全部存在**
  （cache console db di event helper http-client logger otel reflection
  resilience rpc runtime serializer swoole web）；
- 产物确认被 gitignore（`git status` 干净）。

过程中踩过的配置坑（换版本时注意）：

- phpDocumentor 3.9 的配置 schema 中 `<api><output>` 必须是**纯文本标量**
  （`<output>html</output>`）——官方文档示例里的 `<output format="html"/>`
  属性写法在 3.9 报 `Expected "scalar", but got "array"`。

## 已知事项

- **phpDocumentor 3.9.0 自身的依赖有 68 条安全公告**（`composer audit` 实测）。
  它只是本地工具，产物是纯静态 HTML；若后续把生成环节接进 CI / Deploy Docs，
  建议用 phive 固定签名版本并在隔离容器内跑，不要进主仓库依赖树；
- 生成内存开销可控（CLI `memory_limit=-1` 下无压力），16 包 12 秒；
- PHPDoc 质量参差（部分包缺 `@param` 描述），phpDocumentor 会按缺省渲染，
  不报错——提升 docblock 覆盖属于后续代码质量工作，不在本条目范围。

## API 站点整合：后续再议

当前产物只在本地 `docs/build/api/`。若要发布到
kuiper-framework.github.io `/api/` 路径，需要 owner 判断工程投入后再做，选项：

1. **Deploy Docs workflow 内生成**：在 docs-deploy 步骤里装 phpDocumentor、生成
   `docs/build/api/`、随站点产物一起发布（最省事，每次文档发布都跑一遍，
   构建时长 +1~2 分钟）；
2. **独立 workflow 按版本生成**：只在新版本 tag 时生成，产物推到 Pages 仓的
   `api/<version>/` 路径，配合版本选择器（与 #39 文档版本化策略联动）；
3. **维持本地生成**：贡献者按需本地查看，不上站点（零工程投入）。

本落地选择 3 的现状 + 1/2 的配置已就绪（`tools/phpdoc.dist.xml` 可直接复用），
整合时只需补 workflow 步骤。
