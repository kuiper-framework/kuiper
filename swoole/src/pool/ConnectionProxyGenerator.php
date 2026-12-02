<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\swoole\pool;

use kuiper\reflection\exception\ClassNotFoundException;

/**
 * Type-safe connection proxy generator using laminas-code with file caching.
 */
class ConnectionProxyGenerator
{
    private const PROXY_NAMESPACE = 'KuiperGeneratedProxies';
    private const CACHE_SUBDIR = 'kuiper-proxies';
    private const GENERATOR_VERSION = '7';

    /**
     * @var array<class-string, string>
     */
    private array $generatedClassCache = [];
    private readonly string $cacheDir;

    public function __construct(?string $cacheDir = null)
    {
        // 默认目录按用户隔离：共享 /tmp 下攻击者可预创建同名目录劫持缓存
        $this->cacheDir = $cacheDir ?? sys_get_temp_dir().'/'.self::CACHE_SUBDIR.'-'.self::currentUserId();
        $this->ensureCacheDirectory();
    }

    /**
     * @template T of object
     *
     * @param PoolFactoryInterface               $poolFactory
     * @param class-string<T>                    $className
     * @param callable(int, mixed &$resource): T $connectionFactory
     *                                                              连接工厂：第一个参数是连接 id；第二个参数为引用，
     *                                                              工厂可对引用赋值（如扩展函数的 out 参数），否则以返回值作为资源
     * @param string|null                        $cacheDir          自定义代理缓存目录（默认按用户隔离的临时目录）
     *
     * @return T
     */
    public static function create(
        PoolFactoryInterface $poolFactory,
        string $className,
        callable $connectionFactory,
        ?string $cacheDir = null,
    ): object {
        $generator = new self($cacheDir);
        $generator->validateClassName($className);

        $proxyClassName = $generator->generateProxyClass($className);

        $pool = $poolFactory->create($className, $connectionFactory);

        /** @var T $proxy */
        $proxy = new $proxyClassName($pool);

        return $proxy;
    }

    /**
     * Generate proxy class for the given class/interface.
     * Uses file caching to avoid regenerating classes.
     *
     * @param class-string $className
     *
     * @return string proxy class name
     */
    public function generateProxyClass(string $className): string
    {
        if (isset($this->generatedClassCache[$className])) {
            return $this->generatedClassCache[$className];
        }

        $proxyClassName = $this->getProxyClassName($className);

        // Check if class already exists (may have been loaded by another generator instance)
        if (class_exists($proxyClassName, false)) {
            return $this->generatedClassCache[$className] = $proxyClassName;
        }

        // 可代理性校验必须在读缓存之前：缓存命中时不会重新生成代码，
        // 不可代理的目标类（如抽象类、final 构造/析构）会直接 require
        // 一份必然编译失败的旧代理文件，E_COMPILE_ERROR 不可捕获，
        // 直接击穿 worker
        $this->assertProxyable(new \ReflectionClass($className));

        $proxyFile = $this->getProxyFilePath($proxyClassName);

        if ($this->isCacheValid($className, $proxyFile) && self::isCacheFileTrusted($proxyFile)) {
            require_once $proxyFile;
        } else {
            $this->generateAndSaveProxy($className, $proxyClassName, $proxyFile);
            // 文件刚由本进程写入（临时文件 chmod 0600 后 rename 原子覆盖），可信
            require_once $proxyFile;
        }

        return $this->generatedClassCache[$className] = $proxyClassName;
    }

    /**
     * Generate unique proxy class name based on original class name and hash.
     *
     * @param class-string $className
     */
    private function getProxyClassName(string $className): string
    {
        $hash = hash('sha256', self::GENERATOR_VERSION.'|'.$className);

        // Extract class name without namespace
        $parts = explode('\\', $className);
        $shortClassName = end($parts);

        return self::PROXY_NAMESPACE.'\\'.$shortClassName.'_'.$hash;
    }

    /**
     * Get proxy file path.
     *
     * @param string $proxyClassName
     */
    private function getProxyFilePath(string $proxyClassName): string
    {
        $parts = explode('\\', $proxyClassName);
        $filename = array_pop($parts).'.php';

        return $this->cacheDir.'/'.implode('/', $parts).'/'.$filename;
    }

    /**
     * Check if cached proxy file is valid.
     * Returns true if file exists and source class hasn't been modified.
     *
     * @param class-string $className
     */
    private function isCacheValid(string $className, string $proxyFile): bool
    {
        if (!file_exists($proxyFile)) {
            return false;
        }

        // Check if source file has been modified
        $reflection = new \ReflectionClass($className);
        $sourceFile = $reflection->getFileName();

        // 内部类、eval 定义类没有真实源文件（getFileName 为 false 或伪路径），
        // 无从比较修改时间，沿用已有缓存
        if (false === $sourceFile || !is_file($sourceFile)) {
            return true;
        }

        return filemtime($proxyFile) >= filemtime($sourceFile);
    }

    /**
     * Generate proxy class code and save to file.
     *
     * @param class-string $className
     * @param string       $proxyClassName
     */
    private function generateAndSaveProxy(
        string $className,
        string $proxyClassName,
        string $filePath,
    ): void {
        $code = "<?php\n\n".$this->createClassGenerator($className, $proxyClassName);

        // Ensure directory exists（多线程并发创建时容忍 File exists）
        $dir = dirname($filePath);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create proxy directory: %s', $dir));
        }

        // 注意：即使目标文件已存在也要重写——源类变更后缓存需要刷新，
        // rename 在 POSIX 下会原子覆盖旧文件
        // 临时文件名必须线程唯一：FrankenPHP worker 是多线程，getmypid() 相同
        $tempFile = $filePath.'.tmp.'.getmypid().'-'.bin2hex(random_bytes(8));
        if (false === @file_put_contents($tempFile, $code)) {
            throw new \RuntimeException(sprintf('Cannot write proxy file: %s', $tempFile));
        }
        // 代理文件必须对 group/other 不可访问，写入后立即收紧
        @chmod($tempFile, 0600);
        if (!@rename($tempFile, $filePath)) {
            @unlink($tempFile);
            // 并发下其他线程可能已经写入相同内容；内容不一致说明写入失败，不能静默使用旧代理
            if (@file_get_contents($filePath) !== $code) {
                throw new \RuntimeException(sprintf('Cannot save proxy file: %s', $filePath));
            }
        }
    }

    /**
     * Create class generator for proxy class.
     * Returns the generated class code as string.
     *
     * @param class-string $className
     * @param string       $proxyClassName
     */
    private function createClassGenerator(string $className, string $proxyClassName): string
    {
        // Split namespace and class name
        $parts = explode('\\', $proxyClassName);
        $namespace = array_shift($parts);
        $shortClassName = implode('\\', $parts);

        $reflection = new \ReflectionClass($className);

        $this->assertProxyable($reflection);

        // readonly 类（8.2 起引入，也是本包最低版本）只能被 readonly 类继承
        $isReadonly = $reflection->isReadOnly();

        $code = "namespace {$namespace};\n\n";
        $code .= 'use '.PoolExecutor::class.";\n";
        $code .= 'use '.PoolInterface::class.";\n\n";

        $code .= $this->buildClassDeclaration($reflection, $className, $shortClassName, $isReadonly);
        $code .= $this->buildPoolProperty($isReadonly);
        $code .= $this->buildPoolConstructor();
        $code .= $this->buildPoolDestructor();

        // Proxy methods for all public methods
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor() || $method->isDestructor()) {
                continue;
            }

            $code .= $this->createProxyMethod($method);
        }

        // __call magic method for interface proxy
        if ($reflection->isInterface()) {
            $code .= $this->buildMagicCall();
        }

        $code .= "}\n";

        return $code;
    }

    /**
     * @param \ReflectionClass<object> $reflection
     */
    private function buildClassDeclaration(\ReflectionClass $reflection, string $className, string $shortClassName, bool $isReadonly): string
    {
        if ($reflection->isInterface()) {
            return "class {$shortClassName} implements \\{$className}\n{\n";
        }

        return ($isReadonly ? 'readonly ' : '')."class {$shortClassName} extends \\{$className}\n{\n";
    }

    private function buildPoolProperty(bool $isReadonly): string
    {
        if ($isReadonly) {
            // readonly 类要求属性必须有类型声明且不能有默认值
            return '    private \\'.PoolInterface::class." \$pool;\n\n";
        }

        return "    /**\n"
            .'     * @var \\'.PoolInterface::class."\n"
            ."     */\n"
            ."    private \$pool = null;\n\n";
    }

    private function buildPoolConstructor(): string
    {
        return '    public function __construct(\\'.PoolInterface::class." \$pool)\n"
            ."    {\n"
            ."        \$this->pool = \$pool;\n"
            ."    }\n\n";
    }

    private function buildPoolDestructor(): string
    {
        return "    public function __destruct()\n"
            ."    {\n"
            ."        \$this->pool->close();\n"
            ."    }\n\n";
    }

    private function buildMagicCall(): string
    {
        return "    public function __call(string \$method, array \$args)\n"
            ."    {\n"
            ."        return PoolExecutor::withConnection(\$this->pool, function (\$conn) use (\$method, \$args) {\n"
            ."            return \$conn->\$method(...\$args);\n"
            ."        });\n"
            ."    }\n";
    }

    /**
     * 校验源类可被代理.
     *
     * 代理类无条件继承源类、并声明 __construct(PoolInterface $pool) 与
     * __destruct()，因此以下情形在 require_once 时就是 PHP 编译期致命错误
     * （E_COMPILE_ERROR，不可 try/catch，直接击穿 worker）：
     *
     * - final 类无法被继承（Cannot extend final class）；
     * - final public 方法无法被覆盖（Cannot override final method）；
     * - 抽象类无法被实例化，含非 public 抽象方法时代理补不齐实现
     *   （contains abstract method）；
     * - final 构造/析构函数无法被覆盖（Cannot override final method）。
     *
     * 这些情形都提前给出明确异常，而不是生成一个必然编译失败的代理类。
     *
     * @param \ReflectionClass<object> $reflection
     *
     * @throws \InvalidArgumentException
     */
    private function assertProxyable(\ReflectionClass $reflection): void
    {
        if (!$reflection->isInterface() && $reflection->isFinal()) {
            throw new \InvalidArgumentException(sprintf('Cannot generate connection proxy for final class %s', $reflection->getName()));
        }

        if (!$reflection->isInterface() && $reflection->isAbstract()) {
            throw new \InvalidArgumentException(sprintf('Cannot generate connection proxy for abstract class %s', $reflection->getName()));
        }

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor() || $method->isDestructor()) {
                continue;
            }
            if ($method->isFinal()) {
                throw new \InvalidArgumentException(sprintf('Cannot generate connection proxy for %s: public method %s() is final and cannot be overridden by the proxy', $reflection->getName(), $method->getName()));
            }
        }

        // 代理无条件声明构造/析构函数：final 的构造/析构无法被覆盖。
        // private 构造/析构不被继承，代理声明自己的不受影响，故不检查
        $constructor = $reflection->getConstructor();
        if ($constructor instanceof \ReflectionMethod && !$constructor->isPrivate() && $constructor->isFinal()) {
            throw new \InvalidArgumentException(sprintf('Cannot generate connection proxy for %s: constructor __construct() is final and cannot be overridden by the proxy', $reflection->getName()));
        }

        $destructor = self::findDestructor($reflection);
        if ($destructor instanceof \ReflectionMethod && !$destructor->isPrivate() && $destructor->isFinal()) {
            throw new \InvalidArgumentException(sprintf('Cannot generate connection proxy for %s: destructor __destruct() is final and cannot be overridden by the proxy', $reflection->getName()));
        }
    }

    /**
     * 取目标类的析构函数（没有则返回 null）.
     *
     * ReflectionClass::getDestructor() 自 PHP 8.4 起才有，本包最低支持
     * 8.2，只能按方法名查找（没有析构函数时抛 ReflectionException）。
     *
     * @param \ReflectionClass<object> $reflection
     */
    private static function findDestructor(\ReflectionClass $reflection): ?\ReflectionMethod
    {
        try {
            return $reflection->getMethod('__destruct');
        } catch (\ReflectionException) {
            return null;
        }
    }

    /**
     * Create proxy method that forwards calls to pooled connection.
     * Returns raw method code as string since MethodGenerator doesn't handle nullable types well.
     */
    private function createProxyMethod(\ReflectionMethod $method): string
    {
        // self/parent 参数类型要按「声明方」解析，必须拿到声明该方法的类
        $declaringClass = $method->getDeclaringClass();
        $paramSignatures = array_map(
            fn (\ReflectionParameter $param): string => $this->buildParameterSignature($param, $declaringClass),
            $method->getParameters()
        );

        // Build return type：与参数类型共用同一套 self/parent 解析，
        // 保证代理签名在父类约束下合法，且各 PHP 版本生成的代码一致
        $returnType = $method->getReturnType();
        $returnTypeStr = '';
        if (null !== $returnType) {
            $returnTypeStr = ': '.$this->normalizeType($returnType, $declaringClass);
        }

        // 返回类型里的 static 不能改成具体类名（PHP 禁止子类把父类方法的
        // static 返回类型收窄成具体类名），只能保留 static 声明，
        // 由方法体把连接实例转换成代理自身
        $returnsStatic = null !== $returnType && $this->typeContainsStatic($returnType);

        $methodName = $method->getName();
        $methodCode = "    public function {$methodName}(".implode(', ', $paramSignatures)."){$returnTypeStr}\n";
        $methodCode .= "    {\n";
        foreach (explode("\n", $this->buildMethodBody($method, $returnsStatic)) as $line) {
            $methodCode .= '' === $line ? "\n" : '        '.$line."\n";
        }
        $methodCode .= "    }\n";

        return $methodCode;
    }

    /**
     * 拼装单个参数的签名（含类型、引用/可变参数前缀与默认值）.
     *
     * 引用参数的正确写法是 "Type &$name" / "Type &...$name"，
     * "&" 放在类型前会生成非法语法（phpredis 的 scan 系列即带引用参数）。
     *
     * @param \ReflectionClass<object> $declaringClass 声明该方法的类，self/parent 参数类型按它解析
     */
    private function buildParameterSignature(\ReflectionParameter $param, \ReflectionClass $declaringClass): string
    {
        $name = '$'.$param->getName();

        $prefix = '';
        if ($param->isPassedByReference()) {
            $prefix .= '&';
        }
        if ($param->isVariadic()) {
            $prefix .= '...';
        }

        $paramType = $param->getType();
        if ($param->hasType() && null !== $paramType) {
            $signature = $this->normalizeType($paramType, $declaringClass).' '.$prefix.$name;
        } elseif ('' !== $prefix) {
            $signature = $prefix.$name;
        } else {
            $signature = $name;
        }

        if ($param->isDefaultValueAvailable()) {
            $signature .= ' = '.var_export($param->getDefaultValue(), true);
        }

        return $signature;
    }

    /**
     * 拼装代理方法体：经 PoolExecutor::withConnection 借出连接后转发调用.
     *
     * $returnsStatic 为真时，返回类型含 static（late static binding）：
     * 代理方法体拿到的是被代理的连接实例，不是代理实例，直接返回会触发
     * TypeError（"Return value must be of type Proxy, Connection returned"）；
     * PHP 又禁止子类把父类方法的 static 返回类型收窄成具体类名，签名只能
     * 保留 static，因此由这里把连接实例转换成代理自身。
     */
    private function buildMethodBody(\ReflectionMethod $method, bool $returnsStatic = false): string
    {
        $methodName = $method->getName();

        $callArgs = [];
        $useVars = [];
        // 闭包参数名不能与被代理方法的参数同名，否则 PHP 编译期直接失败
        $closureParam = '$__kuiperConnection';
        foreach ($method->getParameters() as $param) {
            $callArgs[] = ($param->isVariadic() ? '...' : '').'$'.$param->getName();

            $use = ($param->isPassedByReference() ? '&' : '').'$'.$param->getName();
            if ($use !== $closureParam) {
                $useVars[] = $use;
            }
        }
        $args = implode(', ', $callArgs);
        $useClause = empty($useVars) ? '' : ' use ('.implode(', ', $useVars).')';

        // never 与 void 一样不产生返回值；否则生成 ": never" + "return ..." 会编译期致命
        $returnTypeName = $method->getReturnType()?->__toString();
        $returnsValue = 'void' !== $returnTypeName && 'never' !== $returnTypeName;

        $forward = 'PoolExecutor::withConnection($this->pool, function ('.$closureParam.')'.$useClause." {\n"
            .'    '.($returnsValue ? 'return ' : '').$closureParam."->$methodName($args);\n"
            .'});';

        if (!$returnsStatic) {
            return ($returnsValue ? 'return ' : '').$forward;
        }

        // static 返回类型：late static binding 要求返回「调用类」的实例，
        // 而代理方法体借到的是被代理的连接实例。连接返回的连接对象是声明类
        // （或子类）的实例，与 static 的约定等价，转换成代理自身即可满足
        // 类型约束；非连接实例（例如 static|string 里的 string）原样转发。
        // （各行不带缩进，由 createProxyMethod 统一加。）
        $declaringClassName = '\\'.$method->getDeclaringClass()->getName();

        return implode("\n", [
            '// 源方法返回类型为 static（late static binding）：代理方法体拿到的是',
            '// 被代理的连接实例而非代理实例，直接返回会触发 TypeError；PHP 又禁止',
            '// 子类把父类的 static 返回类型收窄成具体类名，签名只能保留 static，',
            '// 因此这里把连接实例转换成代理自身（$this）以满足类型约束。',
            '$__kuiperResult = '.$forward,
            '',
            'return $__kuiperResult instanceof '.$declaringClassName.' ? $this : $__kuiperResult;',
        ]);
    }

    /**
     * 将反射类型转换为带全局命名空间前缀的 PHP 类型声明.
     *
     * 生成的代理类位于 KuiperGeneratedProxies 命名空间，如果不加 "\"，
     * PHP 会把 Psr\Http\Message\RequestInterface 解析成
     * KuiperGeneratedProxies\Psr\... 导致方法签名不兼容。
     *
     * $declaringClass 必须传声明该方法的类：参数与返回类型里的 self/parent
     * 都要解析成声明方的具体类名（见 resolveSelfOrParentType）。
     * static 只出现在返回类型里，特意保留原样——PHP 禁止子类把父类方法的
     * static 返回类型收窄成具体类名，改写会导致代理类编译期 fatal，
     * 由 buildMethodBody 在方法体里转换返回值（见 typeContainsStatic）。
     *
     * @param \ReflectionClass<object>|null $declaringClass 声明该方法的类，self/parent 类型按它解析
     */
    private function normalizeType(\ReflectionType $type, ?\ReflectionClass $declaringClass = null): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if (!$type->isBuiltin() && null !== $declaringClass) {
                $name = $this->resolveSelfOrParentType($name, $declaringClass);
            }
            // self/static/parent 不是类名，加命名空间前缀会生成非法类名
            if (!$type->isBuiltin() && !in_array($name, ['self', 'static', 'parent'], true)) {
                $name = '\\'.ltrim($name, '\\');
            }

            // 可空性对所有类型保留：?static 是合法返回类型（PHP 8.0 起），
            // 剥离可空性会让返回 null 触发 TypeError；self/parent 在
            // $declaringClass 缺失时无法解析（代理生成流程不会出现，
            // 这里仅防御性排除），mixed/null 本身已含 null 语义
            return ($type->allowsNull() && !in_array($name, ['mixed', 'null', 'self', 'parent'], true) ? '?' : '').$name;
        }

        if ($type instanceof \ReflectionUnionType) {
            $names = [];
            $nullable = false;
            foreach ($type->getTypes() as $innerType) {
                if ($innerType instanceof \ReflectionNamedType && 'null' === $innerType->getName()) {
                    $nullable = true;
                    continue;
                }
                $names[] = $this->normalizeType($innerType, $declaringClass);
            }

            if ($nullable) {
                return 1 === count($names) ? '?'.$names[0] : implode('|', $names).'|null';
            }

            return implode('|', $names);
        }

        if ($type instanceof \ReflectionIntersectionType) {
            $names = [];
            foreach ($type->getTypes() as $innerType) {
                $names[] = $this->normalizeType($innerType, $declaringClass);
            }

            return implode('&', $names);
        }

        return (string) $type;
    }

    /**
     * 把 self / parent 解析成声明方的具体类名.
     *
     * 代理类是源类的子类，代理方法若照抄 "self $other"，self 会被解析成代理类，
     * 参数类型相对父类（self 即父类自身）被收窄，PHP 直接 fatal：
     * "Declaration of Proxy::withSelf(Proxy $other): static must be compatible with
     *  Target::withSelf(Target $other): static"。
     *
     * 返回类型同理：照抄 "self" 会让代理方法声明返回代理类，而方法体返回的
     * 是被代理的连接实例，运行期 TypeError：
     * "Return value must be of type Proxy, Target returned"。
     *
     * PHP 8.6 起编译器把 self/parent 解包成具体类名（8.2/8.4 反射仍返回
     * "self"/"parent"），这里统一按声明类解析，保证各 PHP 版本生成的代理
     * 签名一致。static 不在此处理：它无法解析成具体类名（PHP 禁止子类把
     * 父类的 static 返回类型收窄），改由 typeContainsStatic 单独识别。
     *
     * @param \ReflectionClass<object> $declaringClass 声明该方法的类
     */
    private function resolveSelfOrParentType(string $name, \ReflectionClass $declaringClass): string
    {
        return match (strtolower($name)) {
            'self' => $declaringClass->getName(),
            // getParentClass() 对无父类场景返回 false，此时保持原样
            'parent' => ($parent = $declaringClass->getParentClass()) instanceof \ReflectionClass ? $parent->getName() : $name,
            default => $name,
        };
    }

    /**
     * 判断返回类型里是否含 static.
     *
     * static 只允许出现在返回类型（PHP 8.0 起），且 PHP 编译器把它存成独立
     * 的类型码 IS_STATIC，不会像 self/parent 那样被解包成具体类名，因此
     * 各 PHP 版本（含 8.6 起解包 self/parent 的版本）都能稳定识别。
     *
     * 交叉类型里不允许出现 static/self（PHP 编译期错误），此处仍递归检查，
     * 以防未来 PHP 放开该限制。
     */
    private function typeContainsStatic(\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return 'static' === strtolower($type->getName());
        }

        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $innerType) {
                if ($this->typeContainsStatic($innerType)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $innerType) {
                if ($this->typeContainsStatic($innerType)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * Ensure cache directory exists and is owned by the current user.
     */
    private function ensureCacheDirectory(): void
    {
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException(sprintf('Cannot create proxy cache directory: %s', $this->cacheDir));
        }

        // 共享临时目录下其他用户可预创建同名目录（sticky bit 只保护删除），
        // 沿用非当前用户拥有的目录等于把 require 的目标交给攻击者
        if (!self::isOwnedByCurrentUser($this->cacheDir)) {
            throw new \RuntimeException(sprintf('Proxy cache directory "%s" is not owned by the current user', $this->cacheDir));
        }
        @chmod($this->cacheDir, 0700);
    }

    /**
     * 当前进程的有效用户 ID.
     *
     * getmyuid() 返回「脚本文件属主」而非进程属主，fpm/常驻进程下二者可能不同，
     * 因此优先使用 posix_geteuid()；Windows 无 posix 扩展时退回 getmyuid()
     * （两个函数在 Windows 下均返回 0，归属校验恒成立）。
     */
    private static function currentUserId(): int
    {
        $uid = \function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        \assert(\is_int($uid));

        return $uid;
    }

    /**
     * 校验文件或目录归属当前用户.
     */
    private static function isOwnedByCurrentUser(string $path): bool
    {
        clearstatcache(true, $path);
        $owner = fileowner($path);

        return false !== $owner && self::currentUserId() === $owner;
    }

    /**
     * 校验缓存文件可信：归属当前用户，且 POSIX 下 group/other 无任何权限.
     *
     * 不满足的文件可能是其他用户预置的（共享 /tmp 劫持），必须拒绝加载并重新生成。
     */
    private static function isCacheFileTrusted(string $proxyFile): bool
    {
        if (!self::isOwnedByCurrentUser($proxyFile)) {
            return false;
        }
        // Windows 没有可用的权限位语义，只校验归属
        if ('/' === \DIRECTORY_SEPARATOR) {
            clearstatcache(true, $proxyFile);
            $perms = fileperms($proxyFile);
            if (false === $perms || 0 !== ($perms & 0077)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate class name exists and is valid.
     */
    private static function validateClassName(string $className): void
    {
        if (empty($className)) {
            throw new \InvalidArgumentException('Class name cannot be empty');
        }

        if (!preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)*$/', $className)) {
            throw new \InvalidArgumentException(sprintf('Invalid class name: "%s"', $className));
        }

        if (!class_exists($className) && !interface_exists($className)) {
            throw new ClassNotFoundException(sprintf('Class or interface "%s" not found', $className));
        }
    }

    /**
     * Clear all cached proxy files.
     */
    public function clearCache(): void
    {
        $cacheDir = $this->cacheDir;

        if (is_dir($cacheDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->isDir()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }

            rmdir($cacheDir);
        }

        $this->generatedClassCache = [];
    }
}
