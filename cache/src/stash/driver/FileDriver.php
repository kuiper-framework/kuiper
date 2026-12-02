<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * 9. * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\cache\stash\driver;

use kuiper\cache\stash\AllowedClassesResolver;
use kuiper\cache\stash\IncompleteClassDetector;

/**
 * 文件缓存驱动.
 *
 * 特性：
 * - 跨进程缓存共享
 * - 基于文件的持久化存储
 * - 自动过期清理
 * - 反序列化白名单（allowed_classes）
 */
class FileDriver extends AbstractDriver
{
    private const CACHE_FILE_VERSION = 'v2';

    private string $cacheDir;

    /**
     * @var bool|list<string> 允许反序列化的类，默认 true（文件缓存用于缓存
     *                        对象是既有行为，不因加白名单选项而改变）。
     *                        多租户/共享目录场景可显式收紧为 false 或类名
     *                        列表（列表元素可为精确类名，或以 "*" 结尾的
     *                        通配命名空间前缀，见 {@see AllowedClassesResolver}）
     */
    private bool|array $allowedClasses = true;

    /**
     * @param array<mixed> $options
     */
    protected function setOptions(array $options = []): void
    {
        $dir = $options['dir'] ?? null;
        $this->cacheDir = is_string($dir) ? $dir : self::defaultDir();

        $this->ensureCacheDirectory();

        $allowedClasses = $options['allowed_classes'] ?? true;
        if (is_array($allowedClasses)) {
            // list 写法取值（类名列表）；map 写法 ['Foo' => true] 取键名
            // （与 RedisDriver::setOptions 的归一化规则一致）
            $this->allowedClasses = array_is_list($allowedClasses)
                ? array_values(array_filter($allowedClasses, 'is_string'))
                : array_keys($allowedClasses);
            // 配置错误（裸 "*"、空条目）在装配期失败，而不是每次读取时
            // 被兜底逻辑吞成 miss（用户无从发现配置写错）
            AllowedClassesResolver::assertValidEntries($this->allowedClasses);
        } else {
            $this->allowedClasses = true === $allowedClasses;
        }
    }

    /**
     * 默认缓存目录：按 uid 隔离。
     *
     * 共享临时目录上的同名目录其他本地用户可读（甚至可被抢先创建），因此
     * 默认路径带上当前用户的 uid。
     */
    public static function defaultDir(): string
    {
        return sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon');
    }

    /**
     * 确保缓存目录可用：存在、属主是当前用户、不是符号链接.
     *
     * 共享临时目录（/tmp）上的同名目录可被他人抢先创建（sticky 位只保护
     * 删除，不保护创建），缓存文件被替换后读取侧会 unserialize 他人写入的
     * 载荷——PHP 对象注入。目录属主不符或为软链时直接抛异常，不继续使用。
     *
     * 校验口径与 swoole 包的 ConnectionProxyGenerator 一致（fileowner 比对
     * 进程有效 uid + chmod 0700），已存在目录同样校验属主。
     */
    private function ensureCacheDirectory(): void
    {
        // 软链目录会把缓存读写重定向到链目标：他人可在共享临时目录预创建
        // 软链劫持缓存路径，拒绝使用（先于 mkdir 判断：断链软链也不是目录）
        if (is_link($this->cacheDir)) {
            throw new \RuntimeException(sprintf('缓存目录不能是符号链接: %s', $this->cacheDir));
        }

        // 创建缓存目录
        // 多线程 worker 可能并发创建目录：抑制 warning 并以最终目录是否存在为准
        // 0700：仅本用户可访问缓存内容
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException(sprintf('无法创建缓存目录: %s', $this->cacheDir));
        }

        // 非当前用户拥有的目录：内容可被他人替换，读取时等于执行他人写入的
        // unserialize 载荷，拒绝使用
        if (!static::isOwnedByCurrentUser($this->cacheDir)) {
            throw new \RuntimeException(sprintf('缓存目录 "%s" 不属于当前用户，拒绝使用', $this->cacheDir));
        }

        // 0700：仅本用户可访问缓存内容（已存在目录也收紧权限）
        @chmod($this->cacheDir, 0700);
        // chmod 不会自动失效 stat 缓存：否则后续 fileperms() 读到的是旧权限
        clearstatcache(true, $this->cacheDir);
    }

    /**
     * 当前进程的有效用户 ID.
     *
     * getmyuid() 返回「脚本文件属主」而非进程属主，fpm/常驻进程下二者可能不同，
     * 因此优先使用 posix_geteuid()；Windows 无 posix 扩展时退回 getmyuid()
     * （两个函数在 Windows 下均返回 0，归属校验恒成立）。
     */
    protected static function currentUserId(): int
    {
        $uid = \function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        \assert(\is_int($uid));

        return $uid;
    }

    /**
     * 校验文件或目录归属当前用户.
     *
     * 用 static::（而非 self::）调用 currentUserId()：属主口径需要可被
     * 子类覆写，测试才能在无 root 环境下覆盖「属主不符」的拒绝分支
     * （swoole 包的同名实现是 private + self::，此处放宽为 protected）。
     */
    protected static function isOwnedByCurrentUser(string $path): bool
    {
        clearstatcache(true, $path);
        $owner = fileowner($path);

        return false !== $owner && static::currentUserId() === $owner;
    }

    /**
     * 获取缓存数据.
     *
     * @param string $key 缓存键
     *
     * @return array        包含 'data' 和 'expiration' 的数组，未找到或已过期返回空数组
     * @return array<mixed>
     */
    public function getData(string $key): array
    {
        $this->assertValidKey($key);
        $filePath = $this->getFilePath($key);

        if (!file_exists($filePath)) {
            return [];
        }

        // 使用标准文件读取
        $content = $this->readFile($filePath);

        if (false === $content) {
            return [];
        }

        // payload 用 serialize 编码（v1 用 json_encode：对象值往返后变 array、
        // 非 UTF-8 二进制直接写入失败），损坏数据按 miss 处理并删除文件
        // 反序列化白名单：白名单含通配条目时由 resolver 扫描 payload 展开成
        // 精确类名（PHP 原生 unserialize 不支持通配）；false/true/纯精确列表
        // 原样透传，默认 true 时行为与此前完全一致
        //
        // unserialize 返回 false 时数据损坏；对象 __wakeup 抛出的异常是
        // \Throwable（同样意味着条目已损坏）：两者都按 miss 处理，与
        // RedisDriver / Ephemeral 的语义一致——异常必须吞掉，不能穿透到
        // 业务代码打挂请求
        try {
            /** @var array<string, mixed>|false $data */
            $data = @unserialize($content, ['allowed_classes' => AllowedClassesResolver::resolve($content, $this->allowedClasses)]);
        } catch (\Throwable $e) {
            // 反序列化抛异常，删除损坏的缓存文件
            @unlink($filePath);

            return [];
        }
        if (!is_array($data)) {
            // 反序列化失败，删除损坏的缓存文件
            @unlink($filePath);

            return [];
        }

        // 检查版本
        if (!isset($data['version']) || self::CACHE_FILE_VERSION !== $data['version']) {
            // 版本不匹配，删除旧版本缓存
            @unlink($filePath);

            return [];
        }

        // 合法反序列化但缺少必需键（边界文件内容/写一半的文件）：
        // 按损坏处理，不能直接访问未定义下标
        if (!array_key_exists('expiration', $data) || !array_key_exists('data', $data)) {
            @unlink($filePath);

            return [];
        }

        // 白名单外的类反序列化成 __PHP_Incomplete_Class（含嵌套在数组或对象
        // 属性里的实例）：与 RedisDriver / Ephemeral 的语义一致，按 miss 处理
        // 并删除损坏条目——哑对象属性访问只有 PHP warning + null，不能当
        // 「命中」返回给业务代码
        if (IncompleteClassDetector::contains($data['data'])) {
            @unlink($filePath);

            return [];
        }

        // 检查是否过期
        if (time() > $data['expiration']) {
            $this->clear($key);

            return [];
        }

        return [
            'data' => $data['data'],
            'expiration' => $data['expiration'],
        ];
    }

    /**
     * 存储缓存数据.
     *
     * @param string $key        缓存键
     * @param mixed  $data       要缓存的数据
     * @param int    $expiration 过期时间戳
     *
     * @return bool 是否存储成功
     */
    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        $this->assertValidKey($key);
        $filePath = $this->getFilePath($key);
        // 临时文件名必须线程唯一：FrankenPHP worker 是多线程，getmypid() 相同
        $tempPath = $filePath.'.tmp.'.getmypid().'-'.bin2hex(random_bytes(8));

        $cacheData = [
            'data' => $data,
            'expiration' => $expiration,
            'version' => self::CACHE_FILE_VERSION,
        ];

        $payload = serialize($cacheData);

        // 使用协程安全的文件写入
        $result = $this->writeFile($tempPath, $payload);

        if (false === $result) {
            // 清理临时文件
            @unlink($tempPath);

            return false;
        }

        // 缓存内容可能包含敏感数据：仅本用户可读写
        @chmod($tempPath, 0600);

        // 原子性重命名（POSIX 下 rename 会覆盖目标）
        if (!@rename($tempPath, $filePath)) {
            @unlink($tempPath);

            // 无法确认目标文件就是本次写入的内容，不能报告成功
            return false;
        }

        return true;
    }

    /**
     * 精确删除单个键.
     */
    public function delete(string $key): bool
    {
        $this->assertValidKey($key);

        return $this->clear($key);
    }

    /**
     * 清除缓存.
     *
     * @param string|null $key 缓存键，null 表示清空所有缓存
     *
     * @return bool 是否清除成功
     */
    public function clear(?string $key = null): bool
    {
        if (null === $key) {
            // 清空所有缓存
            $files = glob($this->cacheDir.'/*.cache');
            if (false === $files) {
                return false;
            }

            foreach ($files as $file) {
                @unlink($file);
            }
            // 进程崩溃残留的临时文件（*.cache.tmp.*）不匹配 *.cache，需单独清理
            $tempFiles = glob($this->cacheDir.'/*.cache.tmp.*');
            if (false !== $tempFiles) {
                foreach ($tempFiles as $file) {
                    @unlink($file);
                }
            }

            return true;
        }

        $this->assertValidKey($key);
        $filePath = $this->getFilePath($key);
        if (file_exists($filePath)) {
            return unlink($filePath);
        }

        return true;
    }

    /**
     * 清理过期的缓存.
     *
     * @return bool 是否清理成功
     */
    public function purge(): bool
    {
        $files = glob($this->cacheDir.'/*.cache');
        if (false === $files) {
            return false;
        }

        // 顺带清理崩溃残留的临时文件
        $tempFiles = glob($this->cacheDir.'/*.cache.tmp.*');
        if (false !== $tempFiles) {
            foreach ($tempFiles as $file) {
                @unlink($file);
            }
        }

        $now = time();
        $cleaned = 0;

        foreach ($files as $file) {
            $content = $this->readFile($file);
            if (false === $content) {
                continue;
            }

            // 与 getData 一致：反序列化失败（返回 false）或 __wakeup 抛异常
            // 都按损坏处理。purge 只做过期清理，损坏文件跳过即可——不能让
            // 单个损坏文件打断整个过期清理
            try {
                /** @var array<string, mixed>|false $data */
                $data = @unserialize($content, ['allowed_classes' => AllowedClassesResolver::resolve($content, $this->allowedClasses)]);
            } catch (\Throwable $e) {
                continue;
            }
            if (is_array($data) && isset($data['expiration']) && $now > $data['expiration']) {
                if (unlink($file)) {
                    ++$cleaned;
                }
            }
        }

        return true;
    }

    /**
     * 生成缓存文件路径.
     *
     * @param string $key 缓存键
     *
     * @return string 文件路径
     */
    private function getFilePath(string $key): string
    {
        $hash = hash('sha256', $key);

        return $this->cacheDir.'/'.$hash.'.cache';
    }

    /**
     * 标准文件读取.
     *
     * @param string $path 文件路径
     *
     * @return string|false 文件内容，失败返回 false
     */
    private function readFile(string $path): string|false
    {
        return file_get_contents($path);
    }

    /**
     * 标准文件写入.
     *
     * @param string $path    文件路径
     * @param string $content 文件内容
     *
     * @return int|false 写入的字节数,失败返回 false
     */
    private function writeFile(string $path, string $content): int|false
    {
        return file_put_contents($path, $content, LOCK_EX);
    }
}
