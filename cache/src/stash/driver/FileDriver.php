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

/**
 * 文件缓存驱动.
 *
 * 特性：
 * - 跨进程缓存共享
 * - 基于文件的持久化存储
 * - 自动过期清理
 */
class FileDriver extends AbstractDriver
{
    private const CACHE_FILE_VERSION = 'v2';

    private string $cacheDir;

    /**
     * @param array<mixed> $options
     */
    protected function setOptions(array $options = []): void
    {
        $dir = $options['dir'] ?? null;
        // 默认目录按 uid 隔离：共享 /tmp 上的 kuiper-cache 目录
        // 其他本地用户可读缓存内容
        $this->cacheDir = is_string($dir)
            ? $dir
            : sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon');

        // 创建缓存目录
        // 多线程 worker 可能并发创建目录：抑制 warning 并以最终目录是否存在为准
        // 0700：仅本用户可访问缓存内容
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException(sprintf('无法创建缓存目录: %s', $this->cacheDir));
        }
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
        /** @var array<string, mixed>|false $data */
        $data = @unserialize($content);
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

            /** @var array<string, mixed>|false $data */
            $data = @unserialize($content);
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
