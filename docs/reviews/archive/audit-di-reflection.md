# di / reflection 模块审核报告

> 审核基线：kuiper-v9 分支 `v0.9`（commit `9758e2e08f9e27bbfa95594533a33355a8b5a7da`）
> 审核范围：docs/modules/di/*.md（7 篇）↔ di/src/**、di/tests/**、tests/integration/di/**；docs/modules/reflection/*.md（5 篇）↔ reflection/src/**、reflection/tests/**、tests/integration/reflection/**
> 审核人：Orca worker（agent claude）  日期：2026-11-29
> **快照说明**：本报告为 2026-11-29 的只读审核快照，正文中的测试数量、文件数、行号引用均为当时的实测值。仓库迁入 monorepo 布局后，代码路径统一为 `<包>/src/…`、`<包>/tests/…`（本文已批量改写）。当前实际全量测试为 2701 tests / 7372 assertions，与正文记录的数字有出入属正常。

## 一、结论速览

| 模块 | 文档数 | 代码文件 | 测试文件(相关) | 文档一致性 | 示例正确性 | 测试覆盖 | Clean Code | 设计 | blocker | major | minor | nit |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| di | 7 | 21 | 17+4(integration) | 6 处偏差 | 11 个问题代码块 | 3 处缺口 | 3 | 2 | **5** | **6** | **10** | **3** |
| reflection | 5 | 55 | 24+2(integration) | 11 处偏差 | 16 个问题代码块 | 2 处缺口 | 4 | 2 | **11** | **10** | **8** | **2** |
| **合计** | 12 | 76 | 47 | 17 | 27 | 5 | 7 | 4 | **16** | **16** | **18** | **5** |

> 计数口径：按「二」章节的问题条目去重（同一条问题在文档一致性/示例正确性两个维度的表现合并为一条）；「文档一致性/示例正确性」两列按代码块或 API 点位粗计。

**总体判断**：两个模块的**代码质量本身不错**（phpstan 全仓库 0 错误、php-cs-fixer 0 违规、模块测试 1020 个全绿），问题高度集中在**文档层**——`docs/modules/{di,reflection}` 里的示例是在旧版本 API 或臆想 API 上写成的，与当前代码严重脱节。`tests/Documentation` 只做 `php -l` 语法检查且引用的文档文件不存在（永久 skip），没有任何执行级防线，这是大量文档错误长期存活下来的根因。**在修复文档前，这两组文档不具备对外发布条件。**

## 二、按维度的问题清单

### 2.1 文档 ↔ 代码一致性

#### di 模块

##### [blocker] `componentScanExclude()` 只接受 string，三处文档示例传数组直接 TypeError
- 文档：docs/modules/di/container-config.md:334-339、docs/modules/di/component-scan.md:312-317、368-373
- 代码：di/src/ContainerBuilder.php:363 `public function componentScanExclude(string $namespace): self`
- 事实：文档示例 `$builder->componentScanExclude(['App\\Tests', 'App\\Fixtures'])`。已实际执行：`TypeError: Argument #1 ($namespace) must be of type string, array given`
- 建议：文档改为多次调用，或代码增补 `componentScanExclude(string ...$namespaces)` 并同步文档（二选一，建议代码侧改，语义更顺）

##### [blocker] `ComponentScanner` 用法示例整段失效（构造/方法/签名三处全错）
- 文档：docs/modules/di/component-scan.md:107-118、docs/modules/di/testing.md:128-154、docs/modules/reflection/reflection-namespace.md:278-319
- 代码：di/src/ComponentScanner.php:179-188（构造函数第 2 参 `ComponentCollection $componentCollection` 必填；`scan()` 无参数；无 `exclude()` 方法，排除方法在 `ComponentScannerBuilder::excludeNamespace()`）
- 事实：已实际执行 `new ComponentScanner($classLoader)` → `ArgumentCountError`；`$scanner->scan(['App\\Service'])` → `ArgumentCountError`（scan 无参调用已验证可用）
- 建议：文档改为通过 `ContainerBuilder::componentScan()` 使用，或给出完整的 `ComponentScannerBuilder` 用法

##### [blocker] `#[Bean]` 不是可重复 attribute，「Bean 别名」示例运行即 Fatal
- 文档：docs/modules/di/bean-definition.md:355-367（`#[Bean('cache')] #[Bean('primaryCache')]`）
- 代码：di/src/attribute/Bean.php:11 `#[\Attribute(\Attribute::TARGET_METHOD)]`（无 `IS_REPEATABLE`）
- 事实：已实际执行，`newInstance()` 抛 `Error: Attribute "kuiper\di\attribute\Bean" must not be repeated`，`ConfigurationDefinitionLoader::getDefinitions()` 同样抛错
- 建议：要么给 `Bean` 加 `IS_REPEATABLE` 并在 loader 中展开为多名称别名定义，要么删掉该文档章节并说明「一个 Bean 方法一个名称」

##### [blocker] 调试组件扫描示例三个 API 全部不存在
- 文档：docs/modules/di/component-scan.md:383-408
- 代码：di/src/ComponentCollection.php:76（`getComponents(string $componentClass, int $flags = 0)` 第 1 参必填）、di/src/Component.php:17（方法是 `getComponentAttribute()`，且 `Component` attribute 的 value 是 public 属性、没有 `getValue()` 方法）
- 事实：已实际执行 `ComponentCollection::getComponents()` → `ArgumentCountError`；`$component->getAttribute()` → `Call to undefined method`
- 建议：改为 `ComponentCollection::getComponents(Component::class, \ReflectionAttribute::IS_INSTANCEOF)` + `getComponentAttribute()->value`

##### [blocker] `dependsOn` 要求被依赖配置类实现 `DefinitionConfiguration`，文档多数示例不满足
- 文档：docs/modules/di/bean-definition.md:71-86、docs/modules/di/advanced.md:184-205、14-33
- 代码：di/src/ContainerBuilder.php:308-322 `validateAndAddConfiguration()` 强制 `is_subclass_of($className, DefinitionConfiguration::class)` 否则抛 `InvalidArgumentException`
- 事实：已实际执行——依赖类实现了接口时循环依赖确实抛出文档声称的 `RuntimeException: Circular dependency detected in configuration classes: CircA -> CircB -> CircA`；未实现时抛 `InvalidArgumentException: Configuration class NotImpl must implement kuiper\di\DefinitionConfiguration`。而文档里的 `DatabaseConfiguration`（bean-definition.md:47-57、advanced.md:185-193）都没有实现该接口
- 影响：advanced.md「循环依赖检测」示例实际抛出的是 `InvalidArgumentException`，与文档写明「结果：抛出 RuntimeException」不符；bean-definition.md 的 dependsOn 示例运行即抛
- 建议：文档补上「dependsOn 的目标必须实现 `DefinitionConfiguration`」这一前置条件，并给示例补 `implements DefinitionConfiguration`

##### [major] Bean 默认命名规则与实现不符，文档内部自相矛盾
- 文档：docs/modules/di/bean-definition.md:90-111（规则写「如果返回类型不是具体类，使用方法名」，示例 `#[Bean] public function cache(): CacheInterface // Bean 名称：cache`）
- 代码：di/src/ConfigurationDefinitionLoader.php:159-170 `resolveBeanName()`：只要返回类型是命名的非内建类型（**包括接口**）就用返回类型名
- 事实：已实际执行 `#[Bean] public function cache(): CacheI` → bean 名为 `CacheI`（接口 FQCN），不是 `cache`。文档自己两行示例一个写 FQCN 一个写方法名，互相矛盾
- 影响：docs/modules/di/testing.md:213-249 依此写的测试断言 `assertArrayHasKey('testBean', $definitions)`（返回类型 `stdClass` 非内建 → 实际名是 `stdClass`）必然失败
- 建议：修正文档规则为「返回类型是非内建命名类型时用返回类型名（含接口），否则用方法名」，并修正 testing.md 示例

##### [major] 配置类构造器注入不可行，文档示例照抄会 Fatal
- 文档：docs/modules/di/advanced.md:448-471（`class EnvironmentAwareConfiguration { public function __construct(ConfigInterface $config) {...} }`）
- 代码：di/src/ContainerBuilder.php:327-330、423-434（扫描注册用 `newInstance()` 无参实例化）；runtime/src/Runtime.php:313（`new $configurationBean()`）；容器不做配置类构造注入
- 事实：配置类实例由 `new` 直接创建，不走容器；带必选构造参数的配置类会 `ArgumentCountError`
- 建议：文档改为 `implements ConfigAwareInterface` + `setConfig()`（框架已提供 `ContainerBuilder::attachConfigurationInterfaces` 支持，di/src/ContainerBuilder.php:253-261），并删除构造注入示例

##### [major] 「Factory / 原型模式每次获取都创建新实例」与实现不符
- 文档：docs/modules/di/bean-definition.md:210-223、docs/modules/di/injection-modes.md:459-482
- 代码/事实：已实际执行——`DI\factory(fn() => new stdClass())` 两次 `get()` 返回同一实例（true）；`#[Bean]` 工厂方法同样单例。`use DI\Factory;` 引用的 `DI\Factory` 类不存在
- 影响：文档承诺的作用域行为完全不存在；框架当前没有任何 prototype 作用域机制
- 建议：删除「Factory 作用域/原型模式」章节，或明确「所有定义都是容器级单例；需要新实例请在工厂方法内自行 new」

##### [major] `component_scan_exclude` 配置键框架根本不读取
- 文档：docs/modules/di/container-config.md:219-221、docs/modules/di/component-scan.md:86-99
- 代码：runtime/src/Runtime.php:320-326 只读取 `component_scan` 与 `configuration` 两个键；全仓库 grep `component_scan_exclude` 仅命中文档与 tests/integration/di/ContainerConfigTest.php:278-293（该测试自己手工实现了读取逻辑，属于「测试复刻文档」而非「测试验证框架」）
- 影响：用户按文档在 `src/container.php` 写 `component_scan_exclude` 完全不生效
- 建议：要么 Runtime 支持该键，要么文档改为 `$builder->componentScanExclude()` 的编程式用法并明确配置文件不支持

##### [major] testing.md 循环依赖匿名类示例异常类型与依赖类都不成立
- 文档：docs/modules/di/testing.md:594-613
- 代码：di/src/ContainerBuilder.php:230-233（按类名做循环检测）
- 事实：`ConfigB::class`/`ConfigA::class` 未定义 → `validateAndAddConfiguration()` 先抛 `InvalidArgumentException`（class does not exist）；匿名类名形如 `class@anonymous...`，即便类存在也无法构成有意义的循环链
- 建议：改用两个真实的具名 fixture 配置类（di/tests/fixtures/configuration/CircularConfiguration.php 已有现成样例）

##### [major] `useAutowiring(false)` 在 `useAttributes=true`（默认）时被静默忽略
- 文档：docs/modules/di/container-config.md:39-61（暗示两个开关独立生效）
- 代码：di/src/ContainerBuilder.php:462-468 —— `if ($this->useAttributes) { ...; return; } elseif ($this->useAutowiring) {...}`，attributes 分支直接短路；同时 line 116 注释写着「Disabled by default」而属性默认值是 `true`（line 40），注释已过期
- 影响：`useAutowiring(false)->useAttributes(true)` 的用户预期与实际行为不符，且无任何警告
- 建议：修正注释；在 `useAutowiring(false)` 时记录 warning 或让两个开关语义互斥并写进文档

##### [minor] `#[Inject]` 被列为 Kuiper 核心属性，实际来自 PHP-DI
- 文档：docs/modules/di/index.md:13-17（与 `#[Component]` 等并列「核心属性」）；其余文档 import 均正确写 `use DI\Attribute\Inject;`
- 代码：di/src/attribute/ 下没有 `Inject`，它是 vendor `DI\Attribute\Inject`
- 建议：index.md 注明「`#[Inject]` 来自 PHP-DI」

##### [minor] 四篇文档引用不存在的 `scopes.md`，框架无作用域概念
- 文档：docs/modules/di/index.md:213、bean-definition.md:489、injection-modes.md:584、advanced.md:678
- 事实：`docs/modules/di/` 下没有 scopes.md；代码也没有任何 scope 机制（全部单例）
- 建议：删除链接；作用域内容与上面 major 条目合并处理

##### [minor] 「动态定义」示例代码与自己的注释矛盾
- 文档：docs/modules/di/advanced.md:415-427 —— 注释写「容器构建后无法添加定义，必须在 build() 之前添加」，代码却先 `$builder->build()` 再 `addDefinitions()`
- 代码：di/src/ContainerBuilder.php:416-421 `ensureNotLocked()` → 已实际执行：`LogicException: The ContainerBuilder cannot be modified after the container has been built`
- 建议：调整示例顺序为「先 add 后 build」

##### [minor] 代理检查示例引用不存在的 `DI\Proxy\Proxy`
- 文档：docs/modules/di/advanced.md:609-617（`$service instanceof \DI\Proxy\Proxy`）
- 代码：vendor/php-di/php-di/src/Proxy/ 只有 NativeProxyFactory / ProxyFactory / ProxyFactoryInterface（已验证 `DI\Proxy\Proxy` 不存在，条件永远为 false）
- 建议：删除该示例或改用 `ProxyFactoryInterface` 相关判断

##### [minor] ContainerBuilderAwareTrait 测试相关 API 无反向文档
- 代码已存在但文档未提的公开 API：`ContainerBuilder::hasDefinition()`、`setComponentScanCache()`、`setComponentScanLogger()`、`ComponentScanner::register()`（component-scan.md 有提）、`ContainerRegistry`、`Service` attribute 的 `$description` 参数（di/src/attribute/Service.php:13）
- 建议：container-config.md 补充 `setComponentScanCache/Logger`（项目根 CLAUDE.md 已有环境变量说明，可链接过去）

#### reflection 模块

##### [blocker] index.md「PHPDoc 解析」示例块重复 `use`，php -l 即 Fatal
- 文档：docs/modules/reflection/index.md:90-125（line 95 与 109 两次 `use kuiper\reflection\ReflectionDocBlockFactory;`）
- 事实：已实际执行 `php -l`：`Cannot use ... as ReflectionDocBlockFactory because the name is already in use`（全部 259 个 php 代码块中唯一的语法错误）
- 建议：删除重复 use；同块内 `$docBlock->getParameterType('id')` 见下一条

##### [blocker] `getParameterType()` 方法不存在（8 处示例引用）
- 文档：docs/modules/reflection/index.md:119；phpdoc-processing.md:137、183、189、231、568、571；testing.md:361、364
- 代码：reflection/src/ReflectionMethodDocBlockInterface.php:408-425 只有 `getParameterTypes()`（复数）与 `getReturnType()`
- 事实：已实际执行 → `Error: Call to undefined method ...::getParameterType()`
- 建议：统一改为 `getParameterTypes()['userId']`

##### [blocker] `DefaultTypeFilterRegistry::registerFilter()` 不存在
- 文档：docs/modules/reflection/index.md:230-239（`$registry->registerFilter('string', new StringFilter());`）
- 代码：reflection/src/DefaultTypeFilterRegistry.php:64 `register(string $typeClass, string $filterClass)` —— 按**类型类名**注册**过滤器类名**，不是按类型字符串注册实例
- 建议：改写为 `register(StringType::class, MyStringFilter::class)` 形式并更新示例输出

##### [blocker] 一批文档断言的类型判定方法在代码里不存在（逐个已用 grep + 运行验证）
| 文档方法 | 文档位置 | 实际情况 |
|---|---|---|
| `MapType::isMap()` | type-parsing.md:275 | 不存在（运行验证 `Call to undefined method`） |
| `ShapedArrayType::isArrayShape()` | type-parsing.md:301,571；testing.md:275；phpdoc-processing.md:446 | 不存在（运行验证） |
| `ShapedArrayType::isOptionalField()` | type-parsing.md:314；testing.md:283 | 不存在，实际叫 `isFieldOptional()` |
| `CompositeType::containsType()` | type-parsing.md:416-417；testing.md:198-201 | 不存在（运行验证） |
| `isNumeric()` | type-parsing.md:158,183 | `ReflectionTypeInterface` 无此方法 |
| `ObjectShapeType::isObjectShape()` | type-parsing.md:376；phpdoc-processing.md:474 | 不存在（运行验证） |
- 建议：补齐这些 API（如果序列化模块依赖形状类型判定，`isArrayShape()/isMap()` 值得加），否则全部改文档；`isOptionalField` 直接改名对齐

##### [blocker] `list&lt;int&gt;` 解析为 `MixedType`，`isList()` 调用 Fatal
- 文档：docs/modules/reflection/type-parsing.md:317-319、phpdoc-processing.md:454-456
- 代码：reflection/src/parser/PhpstanTypeParser.php:75-91 只处理泛型名 `'array'`；`'list'` 泛型落空返回 `MixedType`（:110）
- 事实：已实际执行 `parse('list&lt;int&gt;')->getName()` = `'mixed'`；`isList()` → `Call to undefined method MixedType::isList()`。而 `list{string, int}`（形状形式）是可以解析的（reflection/tests/parser/PhpstanTypeParserShapeTest.php:64 覆盖）
- 建议：`PhpstanTypeParser` 对 `'list'`/`'non-empty-list'` 泛型生成 `ShapedArrayType(KIND_LIST)` 或专门的 ListType；文档同步

##### [blocker] 无键名数组形状与 `object{...}` 形状解析直接抛异常
- 文档：docs/modules/reflection/phpdoc-processing.md:121、169、445、459-460、473；type-parsing.md:300、374-386；testing.md:273、281
- 代码：phpstan/phpdoc-parser **2.x** 已移除 `array{string name}` 无键名写法与 `object{...}` 支持，ParserException 后回退 `SimpleTypeParser`（PhpstanTypeParser.php:120-131），后者对非类名抛 `InvalidArgumentException`（SimpleTypeParser.php:84）
- 事实：已实际执行——`parse('array{string name, int age}')`、`parse('object{string name}')`、`parse('array{string name, ...}')` 全部抛 `InvalidArgumentException: Expected an type string, got ...`；`array{name: string, age: int}` 正常
- 影响：该异常在 `ReflectionDocBlockFactory::getParameterTypes()` 中**未被捕获**（只捕获 ClassNotFoundException，:132-134），一条旧语法 `@param array{string name} $data` 会让整个 `createMethodDocBlock()` 崩掉
- 建议：(1) PhpstanTypeParser 锁定/降级 phpdoc-parser 或补 `array{type name}` 兼容解析；(2) `getParameterTypes` 对解析失败降级保留原生类型而非抛出；(3) 文档全部改用 `array{name: type}` 新语法

##### [blocker] `ClassMetadata::getMethods()` 不存在，「类元数据」示例全段失效
- 文档：docs/modules/reflection/reflection-namespace.md:34-38、82-97、200-214
- 代码：reflection/src/ReflectionClassInterface.php:28-165 全部方法列表里没有 `getMethods`（静态分析元数据只到属性/attribute 级别）
- 建议：删除方法遍历示例；或说明需要 `toReflectionClass()` 后才能取方法（那时不再是零加载）

##### [blocker] 文档引用的 `kuiper\cache\RedisCache`、`kuiper\cache\FileCache` 两个类不存在
- 文档：docs/modules/reflection/reflection-namespace.md:133-148、158-176、240-258、296-299、401
- 代码：cache/src/ 实际类为 `ArrayCache`、`ChainedCache`、`SimpleCache`、`SwooleTableCache`、`stash\CacheItemPool`（+stash/driver/{FileDriver,RedisDriver}）
- 事实：已实际执行 `class_exists('kuiper\cache\RedisCache')` = false、`FileCache` = false
- 建议：改为 `kuiper\cache\stash\CacheItemPool` + driver 的真实用法（可参考 reflection/tests/ReflectionNamespaceFileCacheTest.php 的构造方式）

##### [blocker] reflection-namespace.md 与 ComponentScanner 集成示例三处全错
- 文档：docs/modules/reflection/reflection-namespace.md:304-318（`new ComponentScanner()` 无参、`setReflectionNamespace()`、`$scanner->scan([...])` 返回可 count 的数组）
- 代码：di/src/ComponentScanner.php（构造必填 2 参；无 setReflectionNamespace；`scan(): void`）
- 建议：删除该节，或改写为「ReflectionNamespace 是 ComponentScanner 内部依赖，外部通过 `ContainerBuilder::setComponentScanCache()` 定制缓存」

##### [blocker] `ReflectionType::setParser(null)` 示例 TypeError
- 文档：docs/modules/reflection/testing.md:923（「恢复默认解析器」）
- 代码：reflection/src/ReflectionType.php:87 `setParser(TypeParserInterface $parser)` 非可空
- 事实：已实际执行 → `TypeError`
- 建议：给 `ReflectionType` 增加 `restoreDefaultParser()`（或让 `setParser(?TypeParserInterface)` 支持置空恢复），否则测试示例无法复位全局状态

##### [major] 「基于 PHPStan/phpdoc-parser 的 PHPDoc 注解解析」描述不实
- 文档：docs/modules/reflection/index.md:8、phpdoc-processing.md:3
- 代码：reflection/src/ReflectionDocBlockFactory.php:27,192-199 —— docblock 结构（@param/@return/@var 标签）用**正则**提取；phpdoc-parser 只用于**类型表达式**（PhpstanTypeParser）
- 建议：文档改为「标签解析为内置正则实现，类型表达式解析基于 phpstan/phpdoc-parser」

##### [major] `@var` 字面量联合类型示例输出错误
- 文档：docs/modules/reflection/phpdoc-processing.md:306-310（`@var 'active'|'inactive'|'suspended'` → `getName()` 返回该联合）
- 代码+事实：已实际执行——属性有原生 `string` 类型时 docblock **不参与**（ReflectionDocBlockFactory.php:79 仅当 `isUnknown()` 才读 docblock），实际返回 `'string'`
- 建议：文档改为「无原生类型声明的属性」示例，或说明字面量类型当前不被支持（PhpstanTypeParser 对 ConstTypeNode 落空返回 MixedType）

##### [major] 整数类型验证语义：文档与代码、与仓库自己的测试三方矛盾
- 文档：docs/modules/reflection/type-parsing.md:162（`isValid('123') // false`）、testing.md:571（`assertFalse($type->isValid('123'))`）
- 代码：reflection/src/filter/IntegerTypeFilter.php:11 `filter_var($value, FILTER_VALIDATE_INT)` → 数字字符串合法
- 事实：已实际执行 `parse('int')->isValid('123')` = **true**；仓库测试 reflection/tests/type/IntegerTypeTest.php:84 与 reflection/tests/filter/IntegerTypeFilterTest.php:23 都断言 **true**——文档与仓库自身测试直接冲突
- 同类问题：`parse('bool')->isValid(1)` 实际 **true**（type-parsing.md:228 写 false，已验证）；`parse('int[]')->isValid(['1','2','3'])` 实际 **true**（testing.md:589 写 false，已验证）
- 建议：文档按代码现状修正（宽松校验是合理设计：输入边界做强制转换）

##### [major] `parse('array')->getName()` 返回 `'mixed[]'` 而非 `'array'`
- 文档：docs/modules/reflection/type-parsing.md:244、testing.md:232（`assertSame('array', $type->getName())`）
- 代码：reflection/src/type/ArrayType.php:52-54 `getName()` = valueType->getName().'[]'；只有 `(string)`/`__toString` 走 `getDisplayString()` 才是 `'array'`（:56-58）
- 事实：已实际执行 `getName()` = `'mixed[]'`，`(string)` = `'array'`
- 建议：要么 `getName()` 对未知元素类型也返回 `'array'`（与 __toString 统一），要么文档写清两种表示的差异

##### [major] `int\|null` 不是 CompositeType；`null` 不是 pseudo；`callable`/`iterable` 的 `isPseudo()` 为 false
- 文档：docs/modules/reflection/testing.md:132-139（`int\|null` → `getName()='int|null'` 且 `isComposite()=true`）、testing.md:104（`parse('null')->isPseudo()` true）、type-parsing.md:476、495（callable/iterable `isPseudo()` true）
- 代码+事实：reflection/src/type/CompositeType.php:44-56 —— 两元素含 `null` 时退化为 `withAllowsNull(true)` 的单类型：已执行 `parse('int|null')->getName()`=`'int'`、`isComposite()`=**false**。`NullType` 未覆写 `isPseudo()`（false）；`CallableType`/`IterableType` 同样未覆写（false），只有 `MixedType`/`VoidType`/`NumberType` 覆写了
- 影响：文档示例作为测试断言会失败（这正是 docs 与 tests 脱节的又一例证）
- 建议：要么补齐类型类覆写（建议：`NullType::isPseudo()=true`、`CallableType::isPseudo()=true`），要么修正文档

##### [major] `array` 的 sanitize 抛异常而非返回数组
- 文档：docs/modules/reflection/testing.md:650-655（`assertIsArray($type->sanitize('not an array'))`）
- 代码+事实：reflection/src/filter/ArrayTypeFilter.php — 已实际执行 `parse('array')->sanitize('not an array')` 抛 `InvalidArgumentException: Expected array, got string`
- 建议：文档改为 try/catch 用法；sanitize 契约（合法输入转目标类型、非法输入抛异常）值得在文档里明说

##### [major] `hasAttribute()` 需要完整 FQCN，文档传短名恒为 false
- 文档：docs/modules/reflection/reflection-namespace.md:84-96、205-211（`$metadata->hasAttribute('Component')`、`hasAttribute('Controller')`）
- 代码：reflection/src/analysis/ClassMetadata.php:268-280 `hasAttribute()` 与 `$attr->getName()` 做**精确全名比较**
- 事实：attribute 元数据存的是 FQCN，短名匹配永远 false，示例永远走不进分支
- 建议：文档改传 FQCN；或 `hasAttribute` 内部补短名解析（按 use 语句/当前命名空间展开）

##### [major] 「相对类名在命名空间上下文中解析」的归属描述错误
- 文档：docs/modules/reflection/phpdoc-processing.md:495-498（`ReflectionType::parse('User')` 「会被解析为当前命名空间中的 User 类」）
- 代码：reflection/src/ReflectionType.php:68-76 —— `parse()` 纯字符串解析，不做命名空间解析；只有 `ReflectionDocBlockFactory::parseType()/resolveFqcn()`（:208-274）结合 declaring class 的 use 语句解析 FQCN
- 事实：已实际执行 `parse('User')->getName()` = `'User'`（原样）
- 建议：文档把该描述移到 ReflectionDocBlockFactory 小节

##### [major] testing.md `@return array&lt;int, User&gt;` 断言与 FQCN 解析冲突
- 文档：docs/modules/reflection/testing.md:378-397（`assertSame('User', $returnType->getValueType()->getName())`，同命名空间内定义了 `class User{}`）
- 代码：reflection/src/ReflectionDocBlockFactory.php:264-266 命名空间回退解析 → 得到 `Tests\reflection\User`
- 事实：静态推演 `getName()` 返回全限定名 `'Tests\reflection\User'`，断言失败（该例未被仓库测试覆盖，未实际执行 PHPUnit 验证，置信度：高）
- 建议：断言改为全限定名，或示例类放全局命名空间

##### [major] composer.json 未直接声明 `phpstan/phpdoc-parser`，却直接 `use` 其类
- 代码：reflection/src/parser/PhpstanTypeParser.php:24-35 直接使用 `PHPStan\PhpDocParser\*`；composer.json require 无该包，当前经 `phpdocumentor/type-resolver`（require 链）传递引入 composer.lock 2.4.2
- 影响：上游依赖调整即可让生产安装 Fatal（class not found）；且 phpdoc-parser 1.x/2.x 行为差异（无键名 array shape）就是本次发现的最大文档兼容坑
- 建议：require 中显式声明 `phpstan/phpdoc-parser`（并考虑版本约束 ^2.0）；同时 `phpdocumentor/reflection-docblock` 在 src/ 无任何引用（grep 验证），是无用依赖，建议移除或说明用途

##### [minor] ReflectionNamespace 构造函数 API 参考缺第 4 参数
- 文档：docs/modules/reflection/reflection-namespace.md:325-339（列 3 参）
- 代码：reflection/src/ReflectionNamespace.php:36-41（`?LoggerInterface $logger = null`）
- 建议：补齐；顺带补充 `setLogger()`（LoggerAwareInterface）

##### [minor] 「零代码执行」表述过强
- 文档：docs/modules/reflection/reflection-namespace.md:7
- 代码：`ClassMetadata::toReflectionClass()`（:303-314 require_once 类文件）、`isInstantiable()`（:157-168 class_exists 触发 autoload）、`getAttributes(..., IS_INSTANCEOF)`（:185-234 加载属性类）都会触发类加载
- 建议：改为「元数据提取阶段零加载；类型判定/实例化接口按需加载」

### 2.2 文档代码示例正确性

全部 12 篇文档共抽取 **259 个 php 代码块**，逐块 `php -l`：**258 通过，1 个语法错误**（reflection/index.md:90 重复 use）。API 有效性用静态比对 + 可执行脚本验证（脚本在 /tmp，已删除），按块结论摘要如下（只列有问题的；其余为「静态检查通过」或「已执行验证通过」）：

| 文档 | 代码块(行) | 状态 | 说明 |
|---|---|---|---|
| di/container-config.md | :334-339 | 发现问题 | `componentScanExclude(array)` → TypeError（已执行验证） |
| di/component-scan.md | :107-118 | 发现问题 | `new ComponentScanner($classLoader)` → ArgumentCountError；`exclude()` 不存在；`scan()` 无参（已执行验证） |
| di/component-scan.md | :312-317, 368-373 | 发现问题 | 同 componentScanExclude 数组问题 |
| di/component-scan.md | :383-408 | 发现问题 | `getComponents()` 无参 / `getAttribute()` / `getValue()` 三处不存在（已执行验证） |
| di/bean-definition.md | :355-367 | 发现问题 | 重复 `#[Bean]` → `Error: must not be repeated`（已执行验证） |
| di/bean-definition.md | :68-86 | 发现问题 | dependsOn 目标未实现 DefinitionConfiguration → InvalidArgumentException（已执行验证） |
| di/bean-definition.md | :210-223 | 发现问题 | `use DI\Factory;` 类不存在；「每次获取新实例」不成立（DI\factory 实测单例） |
| di/advanced.md | :13-39 | 发现问题 | 循环依赖示例实际抛 InvalidArgumentException 而非文档写的 RuntimeException（已执行验证两种分支） |
| di/advanced.md | :448-471 | 发现问题 | 配置类构造注入不可行，照抄 ArgumentCountError |
| di/advanced.md | :415-427 | 发现问题 | 先 build 后 addDefinitions → LogicException（已执行验证） |
| di/advanced.md | :609-617 | 发现问题 | `DI\Proxy\Proxy` 不存在（已执行验证） |
| di/advanced.md | :388-404 | 发现问题(静态) | 匿名容器 `get()` 返回 null 违反 PSR-11 契约 |
| di/testing.md | :128-154 | 发现问题 | ComponentScanner 三处错误（同上，已执行验证） |
| di/testing.md | :207-250 | 发现问题(静态) | `testBean(): stdClass` 实际 bean 名 `stdClass`，断言必失败 |
| di/testing.md | :594-613 | 发现问题(静态) | dependsOn 目标类不存在 → InvalidArgumentException 而非期望的 RuntimeException |
| di/testing.md | :414-430 | 发现问题(静态) | `ComponentCollection::reset()` 不存在（实际 `clearInstance()`） |
| di/injection-modes.md | :340-378 | 发现问题 | 同一代码块声明两次 `class CircularA`（运行时 Fatal）；内容实为容器注入而非 DI\get 延迟注入 |
| di/injection-modes.md | :474-483 | 发现问题(静态) | `use DI\Factory;` 不存在；factory 单例语义与「原型模式」矛盾（已执行验证单例） |
| di/index.md | :132-153 | 已执行验证通过 | container.php 结构与 Runtime 读取逻辑一致 |
| di/container-config.md | :13-31, :125-166, :376-386 | 已执行验证通过 | ContainerBuilder 构造/链式/自定义容器类/定义源优先级（「后添加优先级更高」实测成立） |
| di/advanced.md | :364-382, :279-362 | 已执行验证通过 | Bean 感知注入限制说明正确（FactoryDefinition 不参与 aware 注入，与实现一致）；感知接口规范与 `BeanAwareInjection::create()` 校验一致 |
| reflection/index.md | :90-125 | 发现问题 | 重复 use 语法错误（php -l 实测 Fatal）；`getParameterType('id')` 不存在 |
| reflection/index.md | :230-239 | 发现问题 | `registerFilter()` 不存在 |
| reflection/index.md | :37-56, :166-201, :273-308 | 已执行验证通过 | parse/fromPhpType/isScalar/isComposite/isValid/equals、getCacheStats/clearCache 均实测一致（:81 注释 `string\|int` 应为 `string\|array`，nit） |
| reflection/type-parsing.md | :300-320, :374-387 | 发现问题 | 无键名形状/`object{}` 抛 InvalidArgumentException；`list&lt;int&gt;`→MixedType；`isArrayShape/isOptionalField/isMap/isObjectShape/isNumeric/containsType` 不存在（已执行验证） |
| reflection/type-parsing.md | :146-167 | 发现问题 | `isValid('123')` 实际 true（文档 false）；`isNumeric()` 不存在；`sanitize('123')`=123 正确 |
| reflection/type-parsing.md | :16-114, :231-297, :392-461 | 已执行验证通过 | 其余类型解析行为（可空/联合/getDimension/MapType 嵌套/getName 系列等）实测一致 |
| reflection/type-parsing.md | :710-747 | 发现问题(静态) | `TypeConverter::convert('123','int')` 实际返回字符串 `'123'`（isValid 通过即原样返回），注释称 123 |
| reflection/phpdoc-processing.md | :92-150, :196-236 | 发现问题 | `getParameterType()` 不存在（4 处）；`@param array{string name,...}` 解析抛异常（已执行验证）；带键名形状与 @inheritdoc 继承实测正确 |
| reflection/phpdoc-processing.md | :242-357 | 已执行验证通过 | 属性 docblock：无类型属性 @var、`array&lt;int,int&gt;`、`DateTime\|null`→`?DateTime`、`array&lt;string,mixed&gt;` 全部实测一致 |
| reflection/phpdoc-processing.md | :306-311 | 发现问题 | 有原生类型的 `@var 'a'\|'b'` 不生效，实测返回 `'string'` |
| reflection/phpdoc-processing.md | :437-481 | 发现问题 | `list&lt;int&gt;`、`array{string name, ...}`（且注释「密封=true」双重错误，`...` 表示非密封）、`object{}`、`isObjectShape()` 全部失效 |
| reflection/phpdoc-processing.md | :505-618 | 发现问题 | `getParameterType()`（2 处）；`@return array&lt;int, User&gt;`（User 未定义）实测抛 ClassNotFoundException——注意 `getReturnType()` 路径**没有**像 `getParameterTypes()` 那样捕获该异常（见 2.4） |
| reflection/phpdoc-processing.md | :624-719 | 静态检查通过（未执行，原因：依赖未定义的 UserService fixture） | 生成器示例逻辑与 API 一致，但 `getParameterTypes()` 迭代正常 |
| reflection/reflection-namespace.md | :17-39, :63-98, :180-222 | 发现问题 | `getMethods()` 不存在；`hasAttribute('Component')` 短名恒 false |
| reflection/reflection-namespace.md | :126-176, :224-274 | 发现问题 | `kuiper\cache\RedisCache`/`FileCache` 不存在（已执行验证 class_exists=false） |
| reflection/reflection-namespace.md | :278-319 | 发现问题 | ComponentScanner 集成示例三处错误 |
| reflection/reflection-namespace.md | :343-386 | 已执行验证通过 | `register()` 返回 static、`getClasses()` 返回 `ReflectionClassInterface[]` 实测一致（构造签名缺 logger 参数，见 2.1） |
| reflection/testing.md | :49-287 | 发现问题 | `containsType`/`isArrayShape`/`isOptionalField` 不存在；`int\|null`/`null isPseudo`/`array getName` 断言与实际不符（均已实测） |
| reflection/testing.md | :334-452 | 发现问题(静态) | `getParameterType` 不存在；`assertSame('User', ...)` 会得到 FQCN |
| reflection/testing.md | :456-529 | 已执行验证通过 | 属性 docblock 三个测试语义实测正确 |
| reflection/testing.md | :535-657 | 发现问题 | `isValid('123')`、`int[] isValid(['1',...])` 实际 true；`array sanitize` 抛异常（均已实测）；bool/string/int sanitize 实测正确 |
| reflection/testing.md | :659-747 | 已执行验证通过 | fromPhpType 系列（`?int`/`array\|string`/`array\|false`/`?User`）实测一致 |
| reflection/testing.md | :749-812 | 已执行验证通过 | LRU 缓存同实例/统计/clear 实测一致（`getCacheStats()` 返回 `['mode'=>'lru','size','max_size']`） |
| reflection/testing.md | :816-926 | 发现问题 | `setParser(null)` → TypeError（已执行验证）；`parse('InvalidClassName')` 断言正确但注释「返回 mixed 类型」与断言自相矛盾（nit） |
| reflection/testing.md | :930-944 | 已执行验证通过 | `tests/reflection` 目录与 `ReflectionTypeTest.php` 均存在，命令可用 |

> 说明：`docs/modules/di/testing.md`、`reflection/testing.md` 中的命名空间写的是 `Tests\reflection` / `PHPUnit\Framework\TestCase`，与仓库现状（`kuiper\` 前缀、`kuiper\TestCase`）不一致，属于可跟随但不一致的风格问题（nit，未单独计数）。

### 2.3 测试覆盖

**执行结果**：`./vendor/bin/phpunit tests/reflection tests/di tests/integration/di tests/integration/reflection` → **OK: 1020 tests, 2275 assertions, 21 skipped, 1 warning**（PHP 8.2.35，真实输出）。`./vendor/bin/phpunit tests/Documentation` → 10 tests, 1 skipped（引用的 `docs/modules/di/container.md` 不存在，永久 skip）。phpstan 全仓库 `[OK] No errors`；php-cs-fixer `Found 0 of 641 files that can be fixed`。

**覆盖缺口**：

#### [minor] Bean 默认命名规则（resolveBeanName）无直接测试
- 现有测试：di/tests/ConfigurationTest.php 只覆盖显式命名 Bean（`'foo'`）与类型获取；grep 全 tests/ 无 `resolveBeanName`/命名回退断言
- 文档承诺：docs/modules/di/bean-definition.md:90-111（虽然文档规则本身写错了，但正因为没有测试，规则错了三版都没人发现）
- 建议：补「返回类型为接口 / 内建类型 / 无返回类型」三种回退的单测

#### [minor] 无键名数组形状 / `list&lt;int&gt;` / `object{}` 解析无测试
- 现有测试：reflection/tests/parser/PhpstanTypeParserShapeTest.php 只覆盖 `array{name: string}` 带键名形式与 `list{...}`
- 影响：phpdoc-parser 2.x 兼容性回归（本次 blocker 级发现）无防线
- 建议：补一条「解析失败时降级保留原生类型」的契约测试

#### [minor] `ConditionalOnProperty` 的 `hasValue` 严格比较语义无测试
- 现有测试：di/tests/ConditionalBeanTest.php:153-160 只测布尔 `true/false` 配置值
- 代码行为：di/src/ConfigurationDefinitionLoader.php:151 `$value !== $condition->hasValue` 严格比较——配置值 `'1'`（字符串）不等于 `hasValue: true`（布尔），实测配置 `'1'` 时 `hasValue: true` 的 Bean 被禁用
- 建议：补字符串/数字配置值与 hasValue 类型不匹配的用例，并在文档写明严格比较

#### [minor] `CompositeType` 两元素含 null 的退化行为无专门断言
- 代码行为：reflection/src/type/CompositeType.php:44-56（`string|null` → `StringType(nullable)`，`isComposite()=false`）
- 现有测试：reflection/tests/ReflectionTypeTest.php:160 仅通过方法签名间接覆盖
- 建议：补 `isComposite()`/`getName()`/`getTypes()` 的直接断言

#### [minor] 文档示例没有任何执行级测试兜底
- 现状：tests/Documentation/DocumentationTestBase.php 具备 `extractCodeBlocks()` + `executeCode()` 能力，但 DiContainerTest.php:69-80 引用不存在的 `modules/di/container.md` 永久 skip，其余示例只做 `assertValidSyntax()`——`ContainerBuilder::build()`（静态调用、方法不存在，DiContainerTest.php:19）这种错误也能通过
- 影响：这正是本报告 27 个问题代码块能长期存活的结构性原因
- 建议：把 `docs/modules/**` 纳入扫描，至少对所有代码块跑 `php -l`（本次 1 个语法错误即可被拦住）；对 di/reflection 挑 10-20 个核心块做隔离执行（复用 `executeCode()`）

**测试质量评价**：
- 好的方面：di/tests/BeanAwareInjectionTest.php 系统覆盖了 union/intersection/无类型/内建类型等错误路径；di/tests/ConditionalBeanTest.php 覆盖「被禁用的 Bean 不抑制 MissingBean 兜底」这类边界；reflection/tests/ 下 24 个文件分主题清晰，LRU/缓存/静态分析安全都有专测
- 需要注意：tests/integration/di/ContainerConfigTest.php:278-293 是「把文档的手工代码复刻成测试」——`component_scan_exclude` 由测试自己读取，而不是验证框架行为，形成文档↔测试互相印证的错误闭环（见 2.1 major 条目）

### 2.4 Clean Code

#### [major] `ReflectionDocBlockFactory::getReturnType()` 不捕获 ClassNotFoundException，与 getParameterTypes() 行为不对称
- 代码：reflection/src/ReflectionDocBlockFactory.php:151-163（getReturnType 直接调用 parseTypeFromDocBlock，无 try/catch）对比 :121-137（getParameterTypes 捕获 ClassNotFoundException 降级）
- 事实：已实际执行——`@return array&lt;int, Missing&gt;`（Missing 类不存在）时 `createMethodDocBlock()` 直接抛 `ClassNotFoundException`；同样类型的 `@param` 却能优雅降级
- 影响：任何引用了未安装可选包类的 `@return` 都会炸掉 docblock 创建，进而影响依赖它的序列化/验证流程
- 建议：getReturnType 与参数路径采用同样的降级策略

#### [minor] `ConfigurationDefinitionLoader` 中重复的命名逻辑
- 代码：di/src/ConfigurationDefinitionLoader.php:159-170（resolveBeanName）与 :172-185（createDefinition 开头逐字重复同一段）
- 建议：createDefinition 内调用 resolveBeanName

#### [minor] `isEnabled()` 的 docblock 与实现脱节
- 代码：di/src/ConfigurationDefinitionLoader.php:117-122 —— 双重 docblock（:116-118 与 :119-121 连续两个），且 `@param string[] $configBeanNames 当前配置类声明的所有 Bean 名称` 描述的是**全部** Bean 名，实际传入的是**已启用** Bean 名（:70-76 传 `$enabledBeanNames`）；这一区别恰是 :69 注释强调的语义
- 建议：合并 docblock、修正描述

#### [minor] 类级 `ConditionalOnMissingClass` 是死代码
- 代码：di/src/attribute/ConditionalOnMissingClass.php:12 仅 `TARGET_METHOD`，而 di/src/ConfigurationDefinitionLoader.php:106-111 的 `isConfigurationEnabled()` 却读取类级属性——该分支永不可达（类级标注会在 newInstance 时抛 `cannot target class`）
- 建议：删除类级读取分支，或给 attribute 加 TARGET_CLASS 使语义成立（与 ConditionalOnClass 对齐）

#### [minor] `ReflectionType` 全局静态解析器/过滤器注册表无复位手段
- 代码：reflection/src/ReflectionType.php:21-23,87-100（static `$PARSER`/`$filterRegistry`，`setParser()` 非可空、无恢复默认方法）
- 影响：全局可变状态跨测试用例泄漏（docs/modules/reflection/testing.md:904-925 的示例正因为无法复位而写出了 TypeError）；长驻进程（Swoole）中运行时定制解析器无法撤销
- 建议：增加 `restoreDefaultParser()`/`reset()`，并在测试基类 tearDown 调用

#### [minor] `ArrayType::getName()` 与 `(string)` 两种字符串表示语义不一致
- 代码：reflection/src/type/ArrayType.php:52-58（`getName()='mixed[]'` vs `getDisplayString()='array'`）
- 影响：同一类型两种序列化结果，序列化/比较场景易踩坑（本报告两处文档错误皆源于此）
- 建议：统一为一种表示，或把差异写进 `getName()` 的 docblock 并在接口层说明约定

#### [nit] 其余小项
- di/src/ContainerBuilder.php:216-224、344-351：连续两个 docblock（格式噪声）
- di/src/ContainerRegistry.php：全局静态容器引用（已有注释说明是遗留兼容，保留意见，不算问题）
- reflection/src/parser/PhpstanTypeParser.php:132-140：捕获 `\Throwable` 记 error 日志并附带完整 trace 后 rethrow——正常解析失败会刷大量日志噪音，建议只对 ParserException 记 debug
- reflection/src/DefaultTypeFilterRegistry.php:150-172：无状态过滤器白名单硬编码，新增过滤器易漏登（建议改为过滤器接口标记，如 `StatelessFilterInterface`）
- 反射模块无超过 800 行的文件（最大 ClassNodeVisitor.php 378 行）、di 模块最大 ContainerBuilder.php 501 行，文件规模合规；未发现深层嵌套（>4 层）函数；未发现对入参的原地修改（类型对象均用 `withXxx()` 返回新实例，值得肯定）

### 2.5 设计审核

#### [major] di 属性开关的优先级隐式约定
- di/src/ContainerBuilder.php:462-468：`useAttributes` 完全覆盖 `useAutowiring` 的语义（短路），但两个开关在 API 层面是并列的，没有文档化互斥关系
- 建议：合并为 `autowiring(true|false|'attributes')` 一类显式档位，或保留两 API 但在 useAutowiring(false) 时对属性路径给出 warning

#### [minor] `ConditionalOnMissingBean` 结果依赖配置类注册顺序
- 代码：di/src/ConfigurationDefinitionLoader.php:135-143 逐个配置类处理时查询 `$builder->hasDefinition()`，`ContainerBuilder::registerConfigurations()`（:423-434）按扫描到的顺序注册
- 事实：已实际执行——M1（无条件 Bean 'M'）先注册时，M2 的 `#[ConditionalOnMissingBean('M')]` fallback 被跳过；顺序反转则结果不同
- 影响：与 Spring 的「应用定义优先于自动配置」语义一致，但生效与否取决于 `container.php` 数组顺序/包排序，文档与代码均未声明该契约
- 建议：在 attribute docblock 与文档中写明「先注册者优先；框架配置类在应用配置类之前加载（AutoConfigurationLoader::aggregate 已保证）」

#### [minor] `ComponentCollection` 静态/实例双形态
- 代码：di/src/ComponentCollection.php:16-71（`getInstance/setInstance/clear` 静态门面 + 实例 API），`ContainerBuilder::build()`（:444）每次构建覆盖全局单例
- 影响：多容器并存（advanced.md「容器继承」场景）时，静态 API（`ComponentCollection::getComponents()` 等）指向最后构建的容器，语义漂移
- 建议：新代码统一走实例 API，静态门面标注 @deprecated

#### [minor] reflection 的 `ReflectionTypeInterface` 数值型判定缺失
- 仓库已有 `NumberType`（reflection/src/type/NumberType.php）但接口无 `isNumeric()`；序列化等下游想做数值判定只能 `getName()` 比对。文档（type-parsing.md:158）显然是按「应该有」写的
- 建议：要么补 `isNumeric()`（IntegerType/FloatType/NumberType 覆写），要么在接口 docblock 列出全部判定方法清单作为契约

#### [minor] di 与 reflection 的装配模式一致性
- 正面：di 的 `ReflectionNamespace` 消费 reflection 的 `ClassMetadata`，依赖方向清晰（di → reflection 单向）；`MetadataComponentInterface` 让 RpcClient 等元数据组件免于实例化，模式干净
- 反面：di 内部有两套「组件」表示——`ComponentTrait`（持有 `\ReflectionClass`，被 web/src/attribute/ErrorHandler.php 使用）与 `Component`（持有 `ReflectionClassInterface`），命名接近、语义不同，新人易混（phpstan 在单模块分析时会把两个 trait 误报 unused，全量分析正常）
- 建议：`ComponentTrait` 更名（如 `ClassAwareTrait`）或在 docblock 标注与 `Component` 的区别

#### [nit] `ContainerRegistry` 作为逃生舱的全局状态
- 已有清晰注释与 `clear()`，可接受；建议在 README/文档中标注为「遗留静态 API 兼容」以免扩散使用

## 三、值得肯定的做法

1. **组件扫描零实例化的静态分析链路**（`ReflectionNamespace` → `StaticClassAnalyzer` → `ClassMetadata` → `toArray/fromArray` 缓存往返）设计完整，文件 mtime 签名失效机制（reflection/src/ReflectionNamespace.php:172-217）简单可靠。
2. **`ConditionalOnMissingBean` 对「被禁用 Bean 不抑制兜底」的处理**（di/src/ConfigurationDefinitionLoader.php:69-76 只记录已启用 Bean 名）以及对应测试（di/tests/ConditionalBeanTest.php:44-53）是少见的边界意识。
3. **配置定义统一补 name 规避 PHP-DI 循环依赖误报**（di/src/ConfigurationDefinitionLoader.php:82-88、di/src/ConfigDefinitionSource.php:300-306、di/src/ComponentDefinitionSource.php:232-243）——三处一致地解决了同一个第三方库的坑，且注释解释了原因。
4. **`DefinitionConfiguration`/`MetadataComponentInterface`/`ContainerBuilderAwareInterface` 的接口分层**让配置类、元数据组件、感知注入各自解耦，扩展点（自定义感知接口 `BeanAwareInjection::create()`）校验充分（di/tests/BeanAwareInjectionTest.php 全错误路径覆盖）。
5. **`PhpstanTypeParser` 失败回退 `SimpleTypeParser`** 的两级解析策略本身是对的（问题只在回退后的异常契约，见 2.4）。
6. `withAllowsNull()` 返回新实例的不可变风格在类型体系中贯彻得很一致。

## 四、待确认

1. **testing.md:384-396 `assertSame('User', ...)`**：因文档 fixture（`namespace Tests\reflection` + 同文件 `class User{}`）无法直接塞进现有测试运行器，未实际跑 PHPUnit；结论基于 `resolveFqcn` 命名空间回退逻辑静态推演，置信度高但未执行。
2. **phpstan/phpdoc-parser 1.x 下无键名 `array{string name}` 是否可解析**：本机只装了 2.4.2，无法验证降级到 1.x 的行为；结论「2.x 移除该语法」基于实测 + 官方 changelog 认知，未在 1.x 环境复测。
3. **`docs/modules/di/advanced.md` 的 `wrapContainer` 容器继承语义**：仅验证了 `PHP-DI Container` 把 delegate 作为兜底查找（vendor/php-di/php-di/src/Container.php:114），未逐场景验证「子容器找不到时回父容器」的完整行为链。
4. **phpunit 1 个 warning 与 21 个 skip 的具体归属**：全套件运行时跳过项多为需要 redis/swoole 扩展的用例，未逐一核对是否涉及 di/reflection。

## 五、审核中实际执行的验证清单

| 验证 | 命令 | 结果 |
|---|---|---|
| 代码块语法检查 | 自写提取脚本（/tmp/audit-dr/extract.php + php -l，259 块） | 258 通过 / 1 Fatal（reflection/index.md:90） |
| 类型 API 行为 | /tmp/audit-dr/verify_reflection.php（57 项断言）+ shape.php | 15 项与文档不符，8 项调用不存在方法，5 项解析抛异常 |
| DocBlock 行为 | /tmp/audit-dr/verify_docblock.php | `getParameterType` 不存在；无键名形状抛异常；`@return` 缺类抛 ClassNotFoundException；属性字面量联合不生效 |
| DI 行为 | /tmp/audit-dr/verify_di{,2,3,4,5}.php | componentScanExclude TypeError；ComponentScanner/getComponents/reset 错误；重复 #[Bean] Error；Bean 命名 = 返回类型名；factory/Bean 单例；循环依赖异常类型；build 后 addDefinitions LogicException；定义源优先级「后加优先」成立 |
| 模块测试 | `./vendor/bin/phpunit tests/reflection tests/di tests/integration/di tests/integration/reflection` | OK, 1020 tests, 2275 assertions, 21 skipped |
| 文档测试 | `./vendor/bin/phpunit tests/Documentation` | 10 tests, 1 skipped（引用不存在的 container.md） |
| 静态分析 | `./vendor/bin/phpstan analyse`（全仓库） | `[OK] No errors`（单模块分析时 2 个 trait.unused 为作用域误报） |
| 代码风格 | `./vendor/bin/php-cs-fixer fix --dry-run --diff` | `Found 0 of 641 files` |
| 依赖核查 | grep + composer.lock 分析 | phpdoc-parser 为传递依赖；reflection-docblock 未被 src/ 引用 |

**未覆盖到的部分**：`reflection/tests/benchmark/` 基准测试未运行评估；`docs/guide/`、`examples/` 与本两模块文档的交叉一致性未核查（任务范围限定 docs/modules）；`di/src/attribute/Command.php` 与 console 模块的联动仅做存在性核对。
