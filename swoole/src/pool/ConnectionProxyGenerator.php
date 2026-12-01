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
    private const GENERATOR_VERSION = '4';

    /**
     * @var array<mixed>
     */
    /** @var array<class-string, string> */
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
     * @param PoolFactoryInterface $poolFactory
     * @param class-string<T>      $className
     * @param callable(): T        $connectionFactory
     *
     * @return T
     */
    public static function create(
        PoolFactoryInterface $poolFactory,
        string $className,
        callable $connectionFactory,
    ): object {
        $generator = new self();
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
     *
     * @param class-string $className
     * @param class-string $proxyClassName
     */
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

        // readonly 类（PHP 8.2+）只能被 readonly 类继承
        $isReadonly = \PHP_VERSION_ID >= 80200 && $reflection->isReadOnly();

        $code = "namespace {$namespace};\n\n";
        $code .= 'use '.PoolHelper::class.";\n";
        $code .= 'use '.PoolInterface::class.";\n\n";

        // Class declaration
        if ($reflection->isInterface()) {
            $code .= "class {$shortClassName} implements \\{$className}\n";
        } else {
            $code .= ($isReadonly ? 'readonly ' : '')."class {$shortClassName} extends \\{$className}\n";
        }

        $code .= "{\n";

        // Pool property
        if ($isReadonly) {
            // readonly 类要求属性必须有类型声明且不能有默认值
            $code .= '    private \\'.PoolInterface::class." \$pool;\n\n";
        } else {
            $code .= "    /**\n";
            $code .= '     * @var \\'.PoolInterface::class."\n";
            $code .= "     */\n";
            $code .= "    private \$pool = null;\n\n";
        }

        // Constructor
        $code .= '    public function __construct(\\'.PoolInterface::class." \$pool)\n";
        $code .= "    {\n";
        $code .= "        \$this->pool = \$pool;\n";
        $code .= "    }\n\n";

        // Destructor
        $code .= "    public function __destruct()\n";
        $code .= "    {\n";
        $code .= "        \$this->pool->close();\n";
        $code .= "    }\n\n";

        // Proxy methods for all public methods
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor() || $method->isDestructor()) {
                continue;
            }

            $code .= $this->createProxyMethod($method);
        }

        // __call magic method for interface proxy
        if ($reflection->isInterface()) {
            $code .= "    public function __call(string \$method, array \$args)\n";
            $code .= "    {\n";
            $code .= "        return PoolHelper::call(\$this->pool, function (\$conn) use (\$method, \$args) {\n";
            $code .= "            return \$conn->\$method(...\$args);\n";
            $code .= "        });\n";
            $code .= "    }\n";
        }

        $code .= "}\n";

        return $code;
    }

    /**
     * 校验源类可被代理.
     *
     * final 类无法被继承、final public 方法无法被覆盖，保留这些方法又会
     * 绕过连接池直接调用源实现，因此提前给出明确异常，而不是生成一个
     * 触发 PHP 编译期致命错误的代理类。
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

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor() || $method->isDestructor()) {
                continue;
            }
            if ($method->isFinal()) {
                throw new \InvalidArgumentException(sprintf('Cannot generate connection proxy for %s: public method %s() is final and cannot be overridden by the proxy', $reflection->getName(), $method->getName()));
            }
        }
    }

    /**
     * Create proxy method that forwards calls to pooled connection.
     * Returns raw method code as string since MethodGenerator doesn't handle nullable types well.
     */
    private function createProxyMethod(\ReflectionMethod $method): string
    {
        $methodName = $method->getName();
        $returnType = $method->getReturnType();

        // Build parameter list
        $paramSignatures = [];
        $paramNames = [];
        $closureUses = [];
        foreach ($method->getParameters() as $param) {
            $name = '$'.$param->getName();
            $paramNames[] = $name;
            $closureUses[] = ($param->isPassedByReference() ? '&' : '').$name;

            // 引用参数的正确写法是 "Type &$name" / "Type &...$name"，
            // "&" 放在类型前会生成非法语法（phpredis 的 scan 系列即带引用参数）
            $prefix = '';
            if ($param->isPassedByReference()) {
                $prefix .= '&';
            }
            if ($param->isVariadic()) {
                $prefix .= '...';
            }

            $signature = $name;
            $paramType = $param->getType();
            if ($param->hasType() && null !== $paramType) {
                $signature = $this->normalizeType($paramType).' '.$prefix.$name;
            } elseif ('' !== $prefix) {
                $signature = $prefix.$name;
            }

            if ($param->isDefaultValueAvailable()) {
                $signature .= ' = '.var_export($param->getDefaultValue(), true);
            }

            $paramSignatures[] = $signature;
        }

        // Build return type
        $returnTypeStr = '';
        if (null !== $returnType) {
            $returnTypeStr = ': '.$this->normalizeType($returnType);
        }

        // Generate method body
        $callArgs = [];
        foreach ($method->getParameters() as $param) {
            $callArgs[] = ($param->isVariadic() ? '...' : '').'$'.$param->getName();
        }
        $args = implode(', ', $callArgs);
        // 闭包参数名不能与被代理方法的参数同名，否则 PHP 编译期直接失败
        $closureParam = '$__kuiperConnection';
        $useVars = [];
        foreach ($closureUses as $use) {
            if ($use !== $closureParam) {
                $useVars[] = $use;
            }
        }
        $useClause = empty($useVars) ? '' : ' use ('.implode(', ', $useVars).')';

        // never 与 void 一样不产生返回值；否则生成 ": never" + "return ..." 会编译期致命
        if ('void' === $returnType?->__toString() || 'never' === $returnType?->__toString()) {
            $body = 'PoolHelper::call($this->pool, function ('.$closureParam.')'.$useClause.' {'."\n"
                .'    '.$closureParam."->$methodName($args);\n"
                .'});';
        } else {
            $body = 'return PoolHelper::call($this->pool, function ('.$closureParam.')'.$useClause.' {'."\n"
                .'    return '.$closureParam."->$methodName($args);\n"
                .'});';
        }

        // Build complete method
        $methodCode = "    public function {$methodName}(".implode(', ', $paramSignatures)."){$returnTypeStr}\n";
        $methodCode .= "    {\n";
        $methodCode .= "        {$body}\n";
        $methodCode .= "    }\n";

        return $methodCode;
    }

    /**
     * 将反射类型转换为带全局命名空间前缀的 PHP 类型声明.
     *
     * 生成的代理类位于 KuiperGeneratedProxies 命名空间，如果不加 "\"，
     * PHP 会把 Psr\Http\Message\RequestInterface 解析成
     * KuiperGeneratedProxies\Psr\... 导致方法签名不兼容。
     */
    private function normalizeType(\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            // self/static/parent 不是类名，加命名空间前缀会生成非法类名
            if (!$type->isBuiltin() && !in_array($name, ['self', 'static', 'parent'], true)) {
                $name = '\\'.ltrim($name, '\\');
            }

            return ($type->allowsNull() && !in_array($name, ['mixed', 'null', 'self', 'static', 'parent'], true) ? '?' : '').$name;
        }

        if ($type instanceof \ReflectionUnionType) {
            $names = [];
            $nullable = false;
            foreach ($type->getTypes() as $innerType) {
                if ($innerType instanceof \ReflectionNamedType && 'null' === $innerType->getName()) {
                    $nullable = true;
                    continue;
                }
                $names[] = $this->normalizeType($innerType);
            }

            if ($nullable) {
                return 1 === count($names) ? '?'.$names[0] : implode('|', $names).'|null';
            }

            return implode('|', $names);
        }

        if ($type instanceof \ReflectionIntersectionType) {
            $names = [];
            foreach ($type->getTypes() as $innerType) {
                $names[] = $this->normalizeType($innerType);
            }

            return implode('&', $names);
        }

        return (string) $type;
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
