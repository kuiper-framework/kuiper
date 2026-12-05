# beanstalkd 多实例 stat 跨实例 id 冲突修复报告（2026-12-06）

工作区：`wenbinye/task-stat-fix`（自基线 `wenbinye/task-docs-align` 切出）
修复 commit：`8c3c196c`（只 commit 不 push、不合回 v0.9、无 tag）

## 一、缺陷与修复概要

beanstalkd job id 是**每实例独立自增**的数字，跨实例不唯一。
`BeanstalkQueue::stat(TaskHandle)` 旧实现按候选顺序对裸数字 id 逐实例
`statsJob`、首中即返回——多实例部署下正确实例上的任务已消失而另一实例
存在同 id 的别的任务时，**静默返回错误任务的状态**。次要缺陷：`lastEndpoints`
（per-tube「最近投递实例」）是进程内存，swoole 多 worker / 独立查询进程 /
handle 持久化后跨进程 stat 时记录不存在，退化为端点顺序扫描，撞号暴露。

修复 = owner 批准的方案 ①+②+③：

- **① 前缀路由**：put 返回的 `TaskHandle` id 编码为可路由形态，stat
  解析前缀直达投递实例；
- **② peek 指纹校验**（纵深防御）：所有扫描命中的同 id job 必须 peek
  body 比对 payload 摘要验证身份，不匹配跳过 / 返回 null——**不允许
  静默返回未验证身份的同 id 任务状态**；
- **③ 文档**：beanstalkd 驱动节补「多实例下的任务状态查询」小节。

## 二、id 编码格式（终稿）

```
e{端点hash}:{beanstalkJobId}:{payload摘要}
例：e2be81134b304:42:900150983cd2
```

- **端点 hash** = `md5("host:port")` 前 12 位十六进制（48 bit）；
- **payload 摘要** = `md5(serialize($task))` 前 12 位十六进制（48 bit）；
- 编解码实现：`task/src/beanstalk/JobIdCodec.php` + 值对象
  `RoutedJobId.php`（新增文件，非冻结面）；
- **三段都编入 id 的理由**：TaskHandle 冻结只有 `getId()` 一个字符串
  载体，stat 侧跨进程拿不到任何进程外记忆——把「路由目标」与「身份
  指纹」全部编码进 id 自身，是唯一跨进程可靠的载体。

### 端点标识选型与多进程一致性论证

| 候选 | 否决 / 采纳理由 |
|---|---|
| 首个成功连接序号 + 端点表快照 | **否决**：序号由配置顺序决定，扩缩容后同一端点在不同进程的端点表里序号漂移，跨进程不稳定；「首个成功连接」还依赖运行时状态（连接失败次序不同进程不同） |
| **端点配置 hash（采纳）** | `md5("host:port")` 是纯函数：同端点配置在任何进程、任何时点算出同值。缩容场景端点「不在表内」由 `findEndpointByHash()` 精确检出并走降级扫描，不存在误路由 |
| 完整 host:port 编入 id | **否决**：IPv6 地址含冒号，分段解析有歧义；id 变长且暴露拓扑细节 |

碰撞评估：端点数典型个位数，48 bit 空间碰撞概率 ~n²/2⁴⁹ ≈ 10⁻¹¹，
可忽略；碰撞的实际后果也只是「前缀路由到错误实例后被 peek 指纹校验
拦下返回 null」——方案②兜底。

**payload 摘要的跨进程一致性**：摘要由 put 进程对**写出的字节串**计算
并编入 id；stat 进程对 peek 到的 body **同一字节串**重算比对（beanstalkd
原样存储字节）。比对对象是同一字节串的两次 md5，不依赖 serialize 的
跨版本确定性，任何进程结果一致。注意点：put 时若装配了 otel，traceparent
先注入再 serialize，摘要覆盖的是最终写入的字节（实现上 `serialize($task)`
只调用一次，写入与摘要同源）。

## 三、方案 ② 设计决策（摘要载体 / 校验形态）

任务书给出的两个候选载体：「put 时把摘要编进 id 前缀」或「peek body 与
put 记录的 tube+state 组合弱校验」，并提示「摘要比对只在同一驱动实例内
能拿到原 payload 时可行——跨进程拿不到」。推演结论：

1. **内存映射承载摘要（仅进程内）**：不可靠——跨进程拿不到映射就无从
   比对，等于没有防御；且映射有容量与生命周期问题。
2. **tube+state 弱校验**：不可靠——同 id 的别人的任务完全可能落在同
   tube 同 state（同业务形态的任务），弱校验不排除错值。
3. **摘要编进 id（采纳）**：id 字符串是 TaskHandle 冻结接口内唯一可靠
   的跨进程载体。摘要随 id 持久化（存库 / 传日志上下文都可用），stat
   侧 peek 一次拿到 body 即可完成强校验。

**校验形态终稿**：peek body 的 md5 前 12 位与 id 内嵌摘要比对（强指纹）。
同时满足任务书铁律「不允许静默返回未验证身份的同 id 任务状态」：

- 新格式 handle 走到的每一条返回非 null 的路径（直达 / 降级扫描）都
  经过指纹校验；
- 裸数字老 handle 在「无法校验」的场景（多实例 + 进程内无投递记录）
  直接返回 null——**宁可 null 不可错值**；
- 裸数字老 handle 在单实例部署保留旧扫描行为（`scanUnverified`）：单
  实例无跨实例撞号风险，扫描命中即真，兼容期完全向后兼容。

## 四、stat 分派语义总表

| handle id 形态 | 端点状态 | 行为 |
|---|---|---|
| 编码 id | 前缀端点在表且可达 | 直达实例 peek + 指纹校验 → 匹配返回 / 查无（JobNotFound）返回 null / 不匹配返回 null。**不降级扫描**——其他实例的同 id 是别人的任务 |
| 编码 id | 前缀端点缩容（不在表） | debug 日志 + 降级扫描候选，逐个 peek 校验，匹配才返回；全部不匹配 null |
| 编码 id | 前缀端点不可达 | 同上降级扫描（debug 日志） |
| 裸数字（老 handle） | 单实例部署 | 保持旧扫描行为（`scanUnverified`，statsJob 首中即返回）——无撞号风险，完全兼容 |
| 裸数字（老 handle） | 多实例 + 进程内有投递记录 | 校验扫描（`scanVerified`）：peek 指纹匹配才返回，撞号被拦下 |
| 裸数字（老 handle） | 多实例 + 无进程内记录（跨进程 / 重启后） | **返回 null**（debug 日志）——旧行为此场景就是撞号错值，null 即修复 |

进程内投递记录（`putPayloadHashes`，数字 jobId → payload 摘要）保留：
仅供老 handle 兼容路径使用，上限 1024 条 FIFO 淘汰；新格式 handle 不
依赖任何进程内存。`lastEndpoints` 同理保留给兼容路径（`statCandidates`
不变），优先级低于前缀路径。

## 五、行为变更点（对下游可见）

1. **beanstalkd put 返回的 `TaskHandle::getId()` 不再是裸数字**：变为
   `e{hash}:{jobId}:{hash}`。TaskHandle 接口签名零变更（diff=0），但
   若下游把 id 字符串直接当数字解析（如 `(int)$handle->getId()`），会
   得到 0——下游应视为不透明字符串。
2. **多实例 + 跨进程裸数字 handle 的 stat 从「可能错值」变 null**：
   修复本身。同进程 stat（put 后查询）不受影响。
3. stat 命中路径每候选多一次 `peek` 往返（诊断查询，非热路径，可接受）。

## 六、DbQueue / RedisQueue 核实（无此问题，不改代码）

- **DbQueue**（`DbQueue.php:140-151`）：id = 表自增主键 `lastInsertId`，
  单表单调自增全局唯一——不存在跨实例撞号；
- **RedisQueue**（`RedisQueue.php:275-295`）：id 由 Lua 脚本对单一
  `prefix:seq` key `INCR` 生成，跨 tube 全局唯一单调——不存在撞号。

## 七、测试清单

新增（26 用例）：

- **`task/tests/beanstalk/JobIdCodecTest.php`（17，纯单测无服务依赖）**：
  编码格式、int/数字串等价、编码/解析往返、裸数字解析拒绝、11 组非法
  输入参数化（缺段 / 非十六进制 / 长度越界 / 负数 / 大写 / 多余段等）、
  端点 hash 跨进程稳定性（已知向量 + 恒等 + 异端口区分）、payload
  摘要已知向量。
- **`task/tests/BeanstalkQueueMultiInstanceStatTest.php`（9，集成，两个
  真实 beanstalkd 实例 11300/11301）**：探针 job 追齐两侧下一 id 构造
  **真实同数字 id** 场景——
  1. 前缀路由直达且绝不返回另一实例同 id 任务（priority 特征值区分）；
  2. 投递实例任务已删 + 另一实例同 id 别的任务 → null（旧实现此处返回
     错误状态，核心缺陷复现用例）；
  3. 路由实例不可达降级扫描：撞号指纹不匹配 → null；
  4. 缩容降级 + 撞号 → null；
  5. 缩容降级 + 同 payload 校验命中 → 返回（方案②兜底生效）；
  6. 老 handle 单实例保持旧扫描 → 非空；
  7. 老 handle 多实例跨进程无记录 → null；
  8. 老 handle 进程内有记录 + 撞号 → 校验拦下 null；
  9. 老 handle 进程内有记录 + 同 payload → 校验命中返回。

修改：

- `task/tests/BeanstalkQueueFailoverTest.php`：`:88` 断言改解析前缀取
  jobId（原注释「job id 全实例唯一自增」的错误认知同步纠正）；其余
  用例（含 stat 优先实例）行为语义不变，断言原样通过。

## 八、验证对照

| 项 | 基线（`wenbinye/task-docs-align` = be32b244） | 修复 HEAD（8c3c196c） | 结论 |
|---|---|---|---|
| tests（unit+integration） | 4474（unit 4061 + integration 413） | **4500**（unit 4087 + integration 413）= 4474+26（新增全在 unit） | 只增 ✓ |
| assertions | 12827 | 12883 | 只增 ✓ |
| 状态 | OK | OK（unit 0 失败 / integration 0 失败） | ✓ |
| Warnings | 8 | 8 | 零变化 ✓ |
| Deprecations | 1 | 1 | 零变化 ✓ |
| PHPUnit Deprecations | 94 | 86+8=**94** | 零变化 ✓（新用例用 `#[DataProvider]` attribute） |
| Skipped | 124 | 51+73=**124** | 零变化 ✓（两 beanstalkd 实例 + MySQL/PG/redis 均可用，新用例全跑非 skip） |
| phpstan（level 9 全量） | 3 errors（cache 1 + http-client 2，基线遗留） | 同 3 errors，无新增 | 零新增 ✓ |
| php-cs-fixer（785 文件） | — | 0 fixable | ✓ |
| 冻结七文件 diff | — | `git diff be32b244 HEAD -- <七文件>` 无输出；`TaskHandle.php` diff = 0 行 | ✓ |
| VitePress build | — | 通过；锚点 `id="多实例下的任务状态查询-stat"` 与 2 处 `href` 在产物中验证 | ✓ |

## 九、遗留

1. **兼容期后的清理**（后续版本）：裸数字兼容路径（`scanUnverified` /
   `statLegacy` / `putPayloadHashes` / `lastEndpoints`）在确认存量老
   handle 清零后可移除——届时多实例 stat 只剩前缀路由单一路径。
2. **同实例 job id 复用窗口**：无 binlog 重启后 id 从 1 重新自增，同
   实例旧 handle 可能指向新 job——已由指纹校验兜住返回 null（warning
   日志 `payload fingerprint mismatch`），部署规范上仍应坚持文档既有的
   「k8s 挂持久卷 + `-b` binlog」要求。
3. **peek 竞态窗口**：peek 与 statsJob 之间 job 被消费删除 → 返回 null
   （`buildStat` 捕获 JobNotFoundException），属任务「刚被消费完成」的
   合理语义，无需额外处理。
4. breaking-changes.md / migration-v0.9.4.md 未登记本变更：该索引口径
   是「相对 v0.9.3 dev 快照」，本修复属 RC 后续批次，版本归属待定稿时
   一并归档（driver 文档小节已完整说明行为变更与兼容期）。
