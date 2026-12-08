<?php

declare(strict_types=1);

/**
 * 生成 Kuiper 框架 API 参考文档。
 *
 * 扫描各组件包的 src 目录，使用 token_get_all 定位 class/interface 声明，
 * 再借助 Composer 自动加载 + Reflection 读取真实签名，生成：
 *   - attributes.md 属性参考
 *   - interfaces.md 接口参考
 *   - exceptions.md 异常类型参考
 *
 * 用法：php tools/scripts/generate-api-docs.php [--out=docs/api]
 */

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

// 扫描顺序即文档中包分组的顺序（固定，保证输出稳定）
const SCAN_PACKAGES = [
    'di', 'web', 'db', 'rpc', 'cache', 'serializer', 'logger', 'otel',
    'resilience', 'reflection', 'swoole', 'runtime', 'task', 'event', 'helper',
    'http-client', 'console',
];

// 属性文档按业务分组，顺序与需求约定一致
const ATTRIBUTE_PACKAGE_ORDER = ['di', 'web', 'db', 'rpc', 'serializer', 'event', 'http-client', 'task'];

const PACKAGE_LABELS = [
    'di' => '依赖注入',
    'web' => 'Web',
    'db' => '数据库',
    'rpc' => 'RPC',
    'cache' => '缓存',
    'serializer' => '序列化',
    'logger' => '日志',
    'otel' => '可观测性',
    'resilience' => '容错',
    'reflection' => '反射',
    'swoole' => 'Swoole',
    'runtime' => '运行时',
    'task' => '后台任务',
    'event' => '事件',
    'helper' => '工具',
    'http-client' => 'HTTP 客户端',
    'console' => '控制台',
];

/**
 * 解析命令行参数。
 *
 * @param string[] $argv
 *
 * @return array{out: string}
 */
function parseOptions(array $argv, string $root): array
{
    $options = getopt('', ['out:']);
    $out = $options['out'] ?? $root.'/docs/api';
    if (!is_string($out) || $out === '') {
        fwrite(STDERR, "参数 --out 需要一个输出目录\n");
        exit(1);
    }
    if (!str_starts_with($out, '/')) {
        $out = getcwd().'/'.$out;
    }

    return ['out' => rtrim($out, '/')];
}

/**
 * 用 token_get_all 收集一个文件中声明的 class/interface FQCN。
 *
 * @return array<int, array{fqcn: string, kind: string}>
 */
function collectDeclarations(string $file): array
{
    $code = @file_get_contents($file);
    if ($code === false) {
        return [];
    }
    $tokens = token_get_all($code);
    $count = count($tokens);
    $namespace = '';
    $declarations = [];
    // PHP 8.0+ 的 namespace 名称是单个 T_NAME_QUALIFIED token
    $nameTokens = [T_STRING, T_NS_SEPARATOR];
    if (defined('T_NAME_QUALIFIED')) {
        $nameTokens[] = T_NAME_QUALIFIED;
    }
    $skipTokens = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    for ($i = 0; $i < $count; ++$i) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }
        [$id] = $token;

        if (T_NAMESPACE === $id) {
            $namespace = '';
            for ($j = $i + 1; $j < $count; ++$j) {
                $next = $tokens[$j];
                if (is_array($next) && in_array($next[0], $nameTokens, true)) {
                    $namespace .= $next[1];
                } elseif (';' === $next || '{' === $next) {
                    break;
                }
            }
            continue;
        }

        if (T_CLASS !== $id && T_INTERFACE !== $id) {
            continue;
        }

        // 跳过 Foo::class 与匿名类 new class {...}
        $prev = null;
        for ($j = $i - 1; $j >= 0; --$j) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], $skipTokens, true)) {
                continue;
            }
            $prev = $tokens[$j];
            break;
        }
        if (is_array($prev) && in_array($prev[0], [T_DOUBLE_COLON, T_NEW], true)) {
            continue;
        }

        for ($j = $i + 1; $j < $count; ++$j) {
            $next = $tokens[$j];
            if (is_array($next) && in_array($next[0], $skipTokens, true)) {
                continue;
            }
            if (is_array($next) && T_STRING === $next[0]) {
                $declarations[] = [
                    'fqcn' => '' === $namespace ? $next[1] : $namespace.'\\'.$next[1],
                    'kind' => T_INTERFACE === $id ? 'interface' : 'class',
                ];
            }
            break;
        }
    }

    return $declarations;
}

/**
 * 扫描所有包，按类别归类真实存在的类型。
 *
 * @return array{
 *     attributes: array<string, array<int, array{fqcn: string}>>,
 *     interfaces: array<string, array<int, array{fqcn: string}>>,
 *     exceptions: array<string, array<int, array{fqcn: string, parent: string, abstract: bool}>>
 * }
 */
function scanSources(string $root): array
{
    $result = ['attributes' => [], 'interfaces' => [], 'exceptions' => []];
    $seen = [];

    foreach (SCAN_PACKAGES as $package) {
        $src = $root.'/'.$package.'/src';
        if (!is_dir($src)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            foreach (collectDeclarations($file->getPathname()) as $declaration) {
                $fqcn = $declaration['fqcn'];
                if (isset($seen[$fqcn])) {
                    continue;
                }
                $seen[$fqcn] = true;

                if ('interface' === $declaration['kind']) {
                    if (!interface_exists($fqcn)) {
                        continue;
                    }
                    $result['interfaces'][$package][] = ['fqcn' => $fqcn];
                    continue;
                }

                if (!class_exists($fqcn)) {
                    continue;
                }
                $reflection = new ReflectionClass($fqcn);

                $attributeMarker = $reflection->getAttributes(Attribute::class);
                if ([] !== $attributeMarker) {
                    $result['attributes'][$package][] = ['fqcn' => $fqcn];
                    continue;
                }

                if ($reflection->isSubclassOf(Throwable::class)) {
                    $parent = $reflection->getParentClass();
                    $result['exceptions'][$package][] = [
                        'fqcn' => $fqcn,
                        'parent' => false !== $parent ? $parent->getName() : '',
                        'abstract' => $reflection->isAbstract(),
                    ];
                }
            }
        }
    }

    // 排序：包内按 FQCN 字典序，包集合按固定扫描顺序输出
    foreach ($result as $category => $packages) {
        foreach ($packages as $package => $items) {
            usort($items, static fn (array $a, array $b): int => strcmp($a['fqcn'], $b['fqcn']));
            $result[$category][$package] = $items;
        }
    }

    return $result;
}

/**
 * 按行拆分 docblock。
 *
 * 注意：这里不能用 preg_split('/\\R/') —— 非 UTF-8 模式下 \R 会把中文字符
 * 的第二个字节 0x85 当成 NEL 换行，破坏多字节编码。这里只按 CR/LF 拆分。
 *
 * @return string[]
 */
function splitDocLines(string $doc): array
{
    return preg_split('/\r\n|\r|\n/', $doc) ?: [];
}

/**
 * 提取 docblock 的首段文字（遇到空行或 @tag 截止）。
 */
function firstParagraph(string|false|null $doc): string
{
    if (!is_string($doc) || '' === $doc) {
        return '';
    }
    $lines = [];
    foreach (splitDocLines($doc) as $line) {
        $line = docLine($line);
        if ('' === $line) {
            if ([] !== $lines) {
                break;
            }
            continue;
        }
        if (str_starts_with($line, '@')) {
            break;
        }
        $lines[] = $line;
    }

    return joinDocLines($lines);
}

/**
 * 提取 docblock 的第一行有效文字。
 */
function firstLine(string|false|null $doc): string
{
    if (!is_string($doc) || '' === $doc) {
        return '';
    }
    foreach (splitDocLines($doc) as $line) {
        $line = docLine($line);
        if ('' === $line) {
            continue;
        }
        if (str_starts_with($line, '@')) {
            return '';
        }

        return $line;
    }

    return '';
}

/**
 * 去掉 docblock 行首的 /** 与 * 装饰。
 */
function docLine(string $line): string
{
    $line = trim($line);
    $line = preg_replace('#^/\*\*#', '', $line) ?? $line;
    $line = preg_replace('#\*/$#', '', $line) ?? $line;
    $line = preg_replace('#^\*#', '', $line) ?? $line;

    return trim($line);
}

/**
 * 拼接多行说明：中文之间不加空格，其他情况用空格分隔。
 *
 * @param string[] $lines
 */
function joinDocLines(array $lines): string
{
    $text = '';
    foreach ($lines as $line) {
        if ('' === $text) {
            $text = $line;
            continue;
        }
        $last = mb_substr($text, -1);
        $first = mb_substr($line, 0, 1);
        $cjk = '/[\x{3000}-\x{303f}\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{ff00}-\x{ffef}]/u';
        $text .= preg_match($cjk, $last) && preg_match($cjk, $first) ? $line : ' '.$line;
    }

    return $text;
}

/**
 * 解析构造函数 docblock 中的 @param 说明。
 *
 * @return array<string, string> 参数名 => 说明
 */
function paramDescriptions(string|false|null $doc): array
{
    if (!is_string($doc) || '' === $doc) {
        return [];
    }
    $descriptions = [];
    $current = null;
    foreach (splitDocLines($doc) as $line) {
        $line = docLine($line);
        if ('' === $line) {
            $current = null;
            continue;
        }
        if (preg_match('/^@param\s+\S+\s+(?:&?\.\.\.)?\$(\w+)\s*(.*)$/', $line, $matches)) {
            $current = $matches[1];
            $descriptions[$current] = trim($matches[2]);
            continue;
        }
        if (str_starts_with($line, '@')) {
            $current = null;
            continue;
        }
        if (null !== $current) {
            $descriptions[$current] = trim($descriptions[$current].' '.$line);
        }
    }

    return $descriptions;
}

/**
 * 格式化默认值字面量（数组使用短语法，单行输出）。
 */
function formatLiteral(mixed $value): string
{
    if (null === $value) {
        return 'null';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_array($value)) {
        $items = [];
        $isList = array_is_list($value);
        foreach ($value as $key => $item) {
            $items[] = $isList ? formatLiteral($item) : var_export($key, true).' => '.formatLiteral($item);
        }

        return '['.implode(', ', $items).']';
    }

    return var_export($value, true);
}

/**
 * 格式化方法参数的默认值。
 */
function formatDefault(ReflectionParameter $parameter): string
{
    if (!$parameter->isDefaultValueAvailable() || $parameter->isVariadic()) {
        return '';
    }
    if ($parameter->isDefaultValueConstant()) {
        return (string) $parameter->getDefaultValueConstantName();
    }
    try {
        return formatLiteral($parameter->getDefaultValue());
    } catch (Throwable) {
        return '...';
    }
}

/**
 * 渲染单个参数签名。
 */
function parameterSignature(ReflectionParameter $parameter): string
{
    $signature = '';
    if ($parameter->hasType()) {
        $signature .= (string) $parameter->getType().' ';
    }
    if ($parameter->isPassedByReference()) {
        $signature .= '&';
    }
    if ($parameter->isVariadic()) {
        $signature .= '...';
    }
    $signature .= '$'.$parameter->getName();
    $default = formatDefault($parameter);
    if ('' !== $default) {
        $signature .= ' = '.$default;
    }

    return $signature;
}

/**
 * 渲染方法签名：返回类型 方法名(参数...)。
 */
function methodSignature(ReflectionMethod $method): string
{
    $signature = '';
    if ($method->isStatic()) {
        $signature .= 'static ';
    }
    if ($method->hasReturnType()) {
        $signature .= (string) $method->getReturnType().' ';
    }
    $parameters = array_map('parameterSignature', $method->getParameters());

    return $signature.$method->getName().'('.implode(', ', $parameters).')';
}

/**
 * 转义 Markdown 表格单元格中的竖线。
 */
function tableCell(string $text): string
{
    return str_replace('|', '\\|', $text);
}

/**
 * 短类名。
 */
function shortName(string $fqcn): string
{
    $pos = strrpos($fqcn, '\\');

    return false === $pos ? $fqcn : substr($fqcn, $pos + 1);
}

/**
 * 判断参数类型是否适合作为属性用法示例中的“有意义”可选参数。
 */
function isScalarLike(?ReflectionType $type): bool
{
    if (null === $type) {
        return true;
    }
    $name = strtolower((string) $type);

    return in_array($name, [
        'string', '?string', 'int', '?int', 'float', '?float', 'bool', '?bool', 'mixed',
    ], true);
}

/**
 * 为属性用法示例生成类型对应的占位值。
 */
function exampleValue(ReflectionParameter $parameter): string
{
    $type = $parameter->hasType() ? strtolower((string) $parameter->getType()) : 'mixed';
    if (str_contains($type, 'array')) {
        return str_contains($type, 'string') ? "'...'" : '[]';
    }

    return match ($type) {
        'int', '?int' => '1',
        'float', '?float' => '1.0',
        'bool', '?bool' => 'true',
        default => "'...'",
    };
}

/**
 * 生成属性用法示例中的参数列表。
 *
 * 规则：列出全部必填参数；若没有必填参数，则列出第一个标量类型的可选参数，
 * 避免生成 `#[Attr()]` 这类无信息量的示例。
 *
 * @return string[]
 */
function exampleArguments(ReflectionClass $reflection): array
{
    $constructor = $reflection->getConstructor();
    if (null === $constructor) {
        return [];
    }
    $parameters = $constructor->getParameters();
    $included = [];
    foreach ($parameters as $parameter) {
        if (!$parameter->isOptional()) {
            $included[] = $parameter;
        }
    }
    if ([] === $included) {
        foreach ($parameters as $parameter) {
            if ($parameter->isOptional() && isScalarLike($parameter->getType())) {
                $included[] = $parameter;
                break;
            }
        }
    }

    $arguments = [];
    foreach ($included as $parameter) {
        $arguments[] = $parameter->getName().': '.exampleValue($parameter);
    }

    return $arguments;
}

/**
 * 读取属性声明的目标位置。
 *
 * @return array{targets: string[], repeatable: bool}
 */
function attributeTargets(ReflectionClass $reflection): array
{
    $attributes = $reflection->getAttributes(Attribute::class);
    $flags = Attribute::TARGET_ALL;
    if ([] !== $attributes) {
        $flags = $attributes[0]->getArguments()[0] ?? Attribute::TARGET_ALL;
        if (!is_int($flags)) {
            $flags = Attribute::TARGET_ALL;
        }
    }

    $targets = [];
    if (($flags & Attribute::TARGET_CLASS) || Attribute::TARGET_ALL === $flags) {
        $targets[] = 'class';
    }
    if (($flags & Attribute::TARGET_METHOD) || Attribute::TARGET_ALL === $flags) {
        $targets[] = 'method';
    }
    if (($flags & Attribute::TARGET_PROPERTY) || Attribute::TARGET_ALL === $flags) {
        $targets[] = 'property';
    }
    if (($flags & Attribute::TARGET_PARAMETER) || Attribute::TARGET_ALL === $flags) {
        $targets[] = 'parameter';
    }

    return [
        'targets' => $targets,
        'repeatable' => 0 !== ($flags & Attribute::IS_REPEATABLE),
    ];
}

/**
 * 生成属性用法代码块。
 */
function attributeUsage(ReflectionClass $reflection): string
{
    $fqcn = $reflection->getName();
    $name = shortName($fqcn);
    $arguments = exampleArguments($reflection);
    $call = $name.([] === $arguments ? '' : '('.implode(', ', $arguments).')');
    $targets = attributeTargets($reflection)['targets'];
    $lines = ['use '.$fqcn.';', ''];

    if (in_array('method', $targets, true)) {
        $lines[] = 'class ExampleService';
        $lines[] = '{';
        $lines[] = '    #['.$call.']';
        $lines[] = '    public function handle(): void';
        $lines[] = '    {';
        $lines[] = '    }';
        $lines[] = '}';
    } elseif (in_array('property', $targets, true)) {
        $lines[] = 'class ExampleEntity';
        $lines[] = '{';
        $lines[] = '    #['.$call.']';
        $lines[] = '    private string $field;';
        $lines[] = '}';
    } elseif (in_array('parameter', $targets, true)) {
        $lines[] = 'class ExampleService';
        $lines[] = '{';
        $lines[] = '    public function handle(#['.$call.'] string $value): void';
        $lines[] = '    {';
        $lines[] = '    }';
        $lines[] = '}';
    } else {
        $lines[] = '#['.$call.']';
        $lines[] = 'class ExampleService';
        $lines[] = '{';
        $lines[] = '}';
    }

    return implode("\n", $lines);
}

/**
 * 生成 attributes.md 内容。
 *
 * @param array<string, array<int, array{fqcn: string}>> $attributes
 */
function renderAttributes(array $attributes): string
{
    $present = array_values(array_filter(
        ATTRIBUTE_PACKAGE_ORDER,
        static fn (string $package): bool => [] !== ($attributes[$package] ?? [])
    ));
    $total = 0;
    foreach ($present as $package) {
        $total += count($attributes[$package]);
    }

    $out = [];
    $out[] = '# 属性参考';
    $out[] = '';
    $out[] = '> 本文档由脚本自动生成，请勿手动编辑';
    $out[] = '';
    $out[] = 'Kuiper 框架使用 PHP 8 Attribute（属性）进行声明式配置，本文档按包列出全部 '.$total.' 个可用属性及其构造参数。';
    $out[] = '';
    $out[] = '## 目录';
    $out[] = '';
    foreach ($present as $package) {
        $label = PACKAGE_LABELS[$package];
        $out[] = sprintf('- [%s](#%s)（%d 个）', $label, anchorFor($label), count($attributes[$package]));
    }
    $out[] = '';

    foreach ($present as $package) {
        $label = PACKAGE_LABELS[$package];
        $out[] = '## '.$label;
        $out[] = '';

        foreach ($attributes[$package] as $item) {
            $reflection = new ReflectionClass($item['fqcn']);
            $name = shortName($item['fqcn']);
            $namespace = $reflection->getNamespaceName();
            $targets = attributeTargets($reflection);
            $location = implode(' / ', $targets['targets']);
            if ($targets['repeatable']) {
                $location .= '（可重复使用）';
            }

            $out[] = '### '.$name;
            $out[] = '';
            $out[] = '**命名空间**: `'.$namespace.'`';
            $out[] = '';
            $description = firstParagraph($reflection->getDocComment());
            if ('' !== $description) {
                $out[] = $description;
                $out[] = '';
            }
            $out[] = '**可用位置**: '.$location;
            $out[] = '';

            $constructor = $reflection->getConstructor();
            $parameters = null !== $constructor ? $constructor->getParameters() : [];
            if ([] === $parameters) {
                $out[] = '该属性没有构造参数。';
                $out[] = '';
            } else {
                $paramDocs = paramDescriptions($constructor->getDocComment());
                $out[] = '| 参数 | 类型 | 默认值 | 说明 |';
                $out[] = '|------|------|--------|------|';
                foreach ($parameters as $parameter) {
                    $type = $parameter->hasType() ? (string) $parameter->getType() : 'mixed';
                    $default = formatDefault($parameter);
                    if ('' === $default) {
                        $default = '—';
                    } elseif ('null' !== $default) {
                        $default = '`'.$default.'`';
                    } else {
                        $default = '`null`';
                    }
                    $doc = $paramDocs[$parameter->getName()] ?? '';
                    $out[] = sprintf(
                        '| `$%s` | `%s` | %s | %s |',
                        $parameter->getName(),
                        tableCell($type),
                        $default,
                        tableCell($doc)
                    );
                }
                $out[] = '';
            }

            $out[] = '**用法**:';
            $out[] = '';
            $out[] = '```php';
            $out[] = attributeUsage($reflection);
            $out[] = '```';
            $out[] = '';
        }
    }

    return rtrim(implode("\n", $out))."\n";
}

/**
 * 生成 interfaces.md 内容。
 *
 * @param array<string, array<int, array{fqcn: string}>> $interfaces
 */
function renderInterfaces(array $interfaces): string
{
    $total = 0;
    foreach ($interfaces as $items) {
        $total += count($items);
    }

    $out = [];
    $out[] = '# 接口参考';
    $out[] = '';
    $out[] = '> 本文档由脚本自动生成，请勿手动编辑';
    $out[] = '';
    $out[] = '本文档按包列出 Kuiper 框架中的全部 '.$total.' 个公共接口及其自身声明的方法签名（不含继承自父接口的方法）。';
    $out[] = '';

    foreach (SCAN_PACKAGES as $package) {
        $items = $interfaces[$package] ?? [];
        if ([] === $items) {
            continue;
        }
        $out[] = '# '.PACKAGE_LABELS[$package];
        $out[] = '';

        foreach ($items as $item) {
            $reflection = new ReflectionClass($item['fqcn']);
            $fqcn = $reflection->getName();
            $out[] = '## '.shortName($fqcn);
            $out[] = '';
            $out[] = '**命名空间**: `'.$reflection->getNamespaceName().'`';
            $out[] = '';

            $description = firstParagraph($reflection->getDocComment());
            if ('' !== $description && !str_starts_with($description, '{@')) {
                $out[] = $description;
                $out[] = '';
            }

            $methods = array_values(array_filter(
                $reflection->getMethods(),
                static fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === $fqcn
            ));

            $out[] = '### 方法';
            $out[] = '';
            if ([] === $methods) {
                $out[] = '该接口未声明自己的方法。';
                $out[] = '';
                continue;
            }

            foreach ($methods as $method) {
                $out[] = '#### '.$method->getName().'()';
                $out[] = '';
                // 签名是「返回类型 方法名(参数)」的展示式写法，不是可执行 PHP，用 text 围栏
                $out[] = '```text';
                $out[] = methodSignature($method);
                $out[] = '```';
                $out[] = '';
                $description = firstLine($method->getDocComment());
                if ('' !== $description && !str_starts_with($description, '{@')) {
                    $out[] = $description;
                    $out[] = '';
                }
            }
        }
    }

    return rtrim(implode("\n", $out))."\n";
}

/**
 * 生成 exceptions.md 内容。
 *
 * @param array<string, array<int, array{fqcn: string, parent: string, abstract: bool}>> $exceptions
 */
function renderExceptions(array $exceptions): string
{
    $total = 0;
    foreach ($exceptions as $items) {
        $total += count($items);
    }

    $out = [];
    $out[] = '# 异常类型参考';
    $out[] = '';
    $out[] = '> 本文档由脚本自动生成，请勿手动编辑';
    $out[] = '';
    $out[] = '本文档按包列出 Kuiper 框架中的全部 '.$total.' 个异常类型、继承层次及用途说明。';
    $out[] = '';
    $out[] = '## 异常层次结构';
    $out[] = '';

    $present = [];
    foreach (SCAN_PACKAGES as $package) {
        if ([] !== ($exceptions[$package] ?? [])) {
            $present[] = $package;
        }
    }

    foreach ($present as $package) {
        $out[] = '### '.PACKAGE_LABELS[$package];
        $out[] = '';
        $out[] = '```text';
        $out[] = renderExceptionTree($exceptions[$package]);
        $out[] = '```';
        $out[] = '';
    }

    foreach ($present as $package) {
        $label = PACKAGE_LABELS[$package];
        $out[] = '## '.$label.'异常';
        $out[] = '';
        $out[] = '| 异常类 | 父类 | 说明 |';
        $out[] = '|--------|------|------|';
        foreach ($exceptions[$package] as $item) {
            $reflection = new ReflectionClass($item['fqcn']);
            // 第一列使用完整 FQCN，避免跨包同名异常产生歧义
            $name = $item['fqcn'].($item['abstract'] ? ' (abstract)' : '');
            $parent = $item['parent'];
            if ('' === $parent) {
                $parentText = '—';
            } elseif (isset($exceptions[$package]) && in_array($parent, array_column($exceptions[$package], 'fqcn'), true)) {
                $parentText = '`'.shortName($parent).'`';
            } else {
                $parentText = '`\\'.ltrim($parent, '\\').'`';
            }
            // 表格说明取 docblock 首行
            $description = firstLine($reflection->getDocComment());
            $out[] = sprintf(
                '| `%s` | %s | %s |',
                $name,
                $parentText,
                tableCell($description)
            );
        }
        $out[] = '';
    }

    return rtrim(implode("\n", $out))."\n";
}

/**
 * 渲染单个包的 ASCII 异常继承树。
 *
 * @param array<int, array{fqcn: string, parent: string, abstract: bool}> $classes
 */
function renderExceptionTree(array $classes): string
{
    $byFqcn = [];
    foreach ($classes as $class) {
        $byFqcn[$class['fqcn']] = $class;
    }

    $children = [];
    $roots = [];
    foreach ($classes as $class) {
        $parent = $class['parent'];
        if ('' !== $parent && isset($byFqcn[$parent])) {
            $children[$parent][] = $class['fqcn'];
        } else {
            $label = '' === $parent ? '\\Throwable' : '\\'.ltrim($parent, '\\');
            $roots[$label][] = $class['fqcn'];
        }
    }

    $sortByShortName = static function (array $fqcns): array {
        usort($fqcns, static function (string $a, string $b): int {
            $byShortName = strcmp(shortName($a), shortName($b));

            return 0 !== $byShortName ? $byShortName : strcmp($a, $b);
        });

        return $fqcns;
    };

    foreach ($children as $parent => $fqcns) {
        $children[$parent] = $sortByShortName($fqcns);
    }
    ksort($roots, SORT_STRING);

    $lines = [];
    foreach (array_keys($roots) as $label) {
        $lines[] = $label;
        appendTreeChildren($lines, $sortByShortName($roots[$label]), $children, '');
    }

    return implode("\n", $lines);
}

/**
 * 递归追加子节点。
 *
 * @param string[]                $lines
 * @param string[]                $fqcns
 * @param array<string, string[]> $children
 */
function appendTreeChildren(array &$lines, array $fqcns, array $children, string $prefix): void
{
    $count = count($fqcns);
    foreach ($fqcns as $index => $fqcn) {
        $last = $index === $count - 1;
        $lines[] = $prefix.($last ? '└── ' : '├── ').shortName($fqcn);
        $childPrefix = $prefix.($last ? '    ' : '│   ');
        if (isset($children[$fqcn])) {
            appendTreeChildren($lines, $children[$fqcn], $children, $childPrefix);
        }
    }
}

/**
 * VitePress 使用的 GitHub 风格锚点（保留 CJK 字符）。
 */
function anchorFor(string $heading): string
{
    $anchor = mb_strtolower(trim($heading));
    $anchor = preg_replace('/\s+/u', '-', $anchor) ?? $anchor;

    return str_replace(['(', ')', '`', '`'], '', $anchor);
}

// ------------------------------- 主流程 -------------------------------

$options = parseOptions($argv, $root);
$inventory = scanSources($root);

if (!is_dir($options['out']) && !mkdir($options['out'], 0777, true) && !is_dir($options['out'])) {
    fwrite(STDERR, '无法创建输出目录：'.$options['out']."\n");
    exit(1);
}

$files = [
    'attributes.md' => renderAttributes($inventory['attributes']),
    'interfaces.md' => renderInterfaces($inventory['interfaces']),
    'exceptions.md' => renderExceptions($inventory['exceptions']),
];

foreach ($files as $name => $content) {
    $path = $options['out'].'/'.$name;
    if (false === file_put_contents($path, $content)) {
        fwrite(STDERR, '写入失败：'.$path."\n");
        exit(1);
    }
    printf("已生成 %s（%d 字节）\n", $path, strlen($content));
}

$counts = [
    '属性' => array_sum(array_map('count', $inventory['attributes'])),
    '接口' => array_sum(array_map('count', $inventory['interfaces'])),
    '异常' => array_sum(array_map('count', $inventory['exceptions'])),
];
printf("统计：属性 %d 个，接口 %d 个，异常 %d 个\n", $counts['属性'], $counts['接口'], $counts['异常']);
