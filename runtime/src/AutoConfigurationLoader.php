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

namespace kuiper\runtime;

use kuiper\helper\ComposerJson;

use function kuiper\helper\env;

/**
 * 运行时自动装配清单（Spring Boot autoconfigure 式）.
 *
 * 从安装清单里聚合各包声明的组件配置类，应用无需手工维护 container.php 的
 * configuration 列表。声明方式（库包或应用自身的 composer.json）：
 *
 * ```json
 * {
 *     "extra": {
 *         "kuiper": {
 *             "configuration": ["Acme\\GreetingConfiguration"],
 *             "component-scan": ["Acme\\"]
 *         }
 *     }
 * }
 * ```
 *
 * 数据来源（只读，不改写任何文件）：
 *  - 根 composer.json 的 `extra.kuiper`；
 *  - `vendor/composer/installed.json` 中各已安装包的 `extra.kuiper`。
 *
 * 聚合规则：
 *  - `kuiper\` 前缀的配置类排在最前（框架默认装配优先于第三方与应用）；
 *  - 同一配置类只出现一次；
 *  - 应用的 container.php 显式清单总是排在自动清单之后（应用可覆盖框架默认值），
 *    显式列出的类不会再从自动清单重复加载。
 *
 * 配置类是否真正生效仍由 `#[ConditionalOnClass]` 等运行时条件决定：
 * 依赖的可选包未安装时，对应配置类整体跳过，不会报"类不存在"。
 *
 * 聚合结果缓存到项目自有目录 `<projectDir>/cache/`（以 JSON 存储，读取时
 * 不执行任何代码），`installed.json` / 根 `composer.json` 变化时自动失效；
 * 项目目录不可写（只读镜像部署）时回退到 uid + 项目双隔离的系统临时目录；
 * 设环境变量 `AUTO_CONFIGURATION_ENABLED=false` 可整体关闭。
 */
final class AutoConfigurationLoader
{
    private const CACHE_DIR = 'cache';
    private const CACHE_FILE = 'kuiper-auto-configuration.json';

    /**
     * 聚合自动装配清单.
     *
     * @return array{configuration: list<string>, component_scan: list<string>}
     */
    public function load(string $projectDir): array
    {
        // 用框架统一的 env() 读取，.env 里的 AUTO_CONFIGURATION_ENABLED 也能生效
        // （Symfony Dotenv 会把 .env 的值写进 $_ENV / $_SERVER）。
        // 注意：Runtime 构造时（父类构造器）已经加载 dotenv，
        // 而自动装配清单是在容器构建阶段读取的，此时 .env 已经就绪。
        $enabled = env('AUTO_CONFIGURATION_ENABLED');
        if (null !== $enabled && !filter_var((string) $enabled, FILTER_VALIDATE_BOOLEAN)) {
            return ['configuration' => [], 'component_scan' => []];
        }

        $composerJsonFile = $projectDir.'/composer.json';
        $installedJsonFile = $projectDir.'/vendor/composer/installed.json';
        if (!is_file($composerJsonFile)) {
            return ['configuration' => [], 'component_scan' => []];
        }

        $cacheFile = $this->cacheFile($projectDir);
        $projectHash = self::projectHash($projectDir);
        if (null !== $cacheFile
            && is_file($cacheFile)
            && filemtime($cacheFile) >= max((int) filemtime($composerJsonFile), is_file($installedJsonFile) ? (int) filemtime($installedJsonFile) : 0)
        ) {
            $cached = $this->readCache($cacheFile, $projectHash);
            if (null !== $cached) {
                return $cached;
            }
        }

        $rootExtra = ComposerJson::read($composerJsonFile)->get('extra.kuiper', []);
        $rootExtra = is_array($rootExtra) ? $rootExtra : [];

        $packages = [];
        if (is_file($installedJsonFile)) {
            $installed = json_decode((string) file_get_contents($installedJsonFile), true);
            if (is_array($installed)) {
                // Composer 2 的 installed.json 是 {packages: [...]}；兼容裸数组格式
                $rawPackages = $installed['packages'] ?? $installed;
                if (is_array($rawPackages)) {
                    $packages = $rawPackages;
                }
            }
        }

        $aggregate = self::aggregate($rootExtra, $packages);

        if (null !== $cacheFile) {
            $this->writeCache($cacheFile, $aggregate, $projectHash);
        }

        return $aggregate;
    }

    /**
     * 纯函数：聚合根包与已安装包的 extra.kuiper 声明.
     *
     * @param array<mixed> $rootExtra 根 composer.json 的 extra.kuiper
     * @param array<mixed> $packages  installed.json 的包列表（每项含 name / extra）
     *
     * @return array{configuration: list<string>, component_scan: list<string>}
     */
    public static function aggregate(array $rootExtra, array $packages): array
    {
        /** @var list<string> $frameworkConfigurations kuiper\ 前缀，框架默认装配 */
        $frameworkConfigurations = [];
        /** @var list<string> $packageConfigurations 非框架类与根包声明的配置类 */
        $packageConfigurations = [];
        /** @var array<string, true> $seenConfigurations 保证同一配置类只出现一次 */
        $seenConfigurations = [];
        /** @var array<string, true> $componentScan */
        $componentScan = [];

        /**
         * 收集一份 extra.kuiper 声明.
         *
         * $frameworkAware 为 true 时把 kuiper\ 前缀的类记入框架列表（排最前），
         * 根包的声明不做这种区分（应用配置排在框架默认之后）.
         */
        $collect = static function (array $extra, bool $frameworkAware) use (&$frameworkConfigurations, &$packageConfigurations, &$seenConfigurations, &$componentScan): void {
            $declared = $extra['configuration'] ?? [];
            foreach (is_array($declared) ? $declared : [] as $configurationClass) {
                if (!is_string($configurationClass) || '' === $configurationClass) {
                    continue;
                }
                $configurationClass = ltrim($configurationClass, '\\');
                // vendor 包与根包同时声明同一配置类时只保留一次，
                // 避免 Runtime 对同一配置类重复执行 getDefinitions() 副作用
                if (isset($seenConfigurations[$configurationClass])) {
                    continue;
                }
                $seenConfigurations[$configurationClass] = true;
                if ($frameworkAware && str_starts_with($configurationClass, 'kuiper\\')) {
                    $frameworkConfigurations[] = $configurationClass;
                } else {
                    $packageConfigurations[] = $configurationClass;
                }
            }

            $declaredScan = $extra['component-scan'] ?? [];
            foreach (is_array($declaredScan) ? $declaredScan : [] as $namespace) {
                if (is_string($namespace) && '' !== $namespace) {
                    $componentScan[rtrim($namespace, '\\').'\\'] = true;
                }
            }
        };

        // 已安装包按包名排序，保证聚合结果稳定（不依赖 installed.json 的安装顺序）
        /** @var array<string, array<mixed>> $names */
        $names = [];
        foreach ($packages as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $names[$package['name']] = $package;
            }
        }
        ksort($names);
        foreach ($names as $package) {
            $extra = $package['extra'] ?? [];
            if (!is_array($extra)) {
                continue;
            }
            $kuiperExtra = $extra['kuiper'] ?? [];
            if (is_array($kuiperExtra)) {
                $collect($kuiperExtra, true);
            }
        }

        // 根包（应用自身）的声明视为应用配置，排在第三方之后
        $collect($rootExtra, false);

        sort($packageConfigurations);

        $mergedScan = array_keys($componentScan);
        sort($mergedScan);

        return [
            'configuration' => array_merge($frameworkConfigurations, $packageConfigurations),
            'component_scan' => $mergedScan,
        ];
    }

    /**
     * 应用显式清单与自动清单合并：显式的在后（可覆盖），且自动清单中
     * 已被显式声明的类不再重复加载.
     *
     * @param list<string> $auto     自动清单
     * @param list<string> $explicit 应用 container.php 显式清单
     *
     * @return list<string>
     */
    public static function mergeExplicit(array $auto, array $explicit): array
    {
        $explicitClasses = [];
        foreach ($explicit as $class) {
            if (is_string($class) && '' !== $class) {
                $explicitClasses[ltrim($class, '\\')] = true;
            }
        }

        $merged = [];
        foreach ($auto as $class) {
            // 显式清单里写带前导反斜杠的类名（'\App\MyConfig'）也应视为同一类
            if (!isset($explicitClasses[ltrim($class, '\\')])) {
                $merged[] = $class;
            }
        }

        return array_merge($merged, array_keys($explicitClasses));
    }

    /**
     * 缓存文件放在项目自有目录而非系统临时目录：临时目录世界可写且跨用户共享，
     * 若缓存内容可执行（如 include 一个 PHP 文件），本地攻击者预置同名文件
     * 即可在应用启动时获得代码执行。目录与文件权限收紧到仅属主可访问.
     *
     * 项目目录不可写（如只读镜像里部署）时回退到 uid 隔离的系统临时目录。
     * 回退目录按 uid 共享（同一 uid 下可能有多个应用），因此回退的**文件名**
     * 还要带项目哈希做逐项目隔离：否则第二个应用会读到第一个应用的配置类
     * 清单与组件扫描命名空间（缓存失效判断只比各自的 composer.json mtime，
     * 会加载错配置或启动时报 Class not found）。
     */
    private function cacheFile(string $projectDir): ?string
    {
        $dir = $projectDir.'/'.self::CACHE_DIR;
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                // 项目目录不可写（如只读镜像里部署）：此前静默放弃缓存，聚合在
                // 每次启动都重新解析。回退到 uid 隔离的系统临时目录，保持缓存可用
                $dir = sys_get_temp_dir().'/kuiper-autoconfig-'.self::currentUid();
                if (!is_dir($dir)) {
                    if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                        return null;
                    }
                    // 仅本次新建的目录收紧权限
                    @chmod($dir, 0700);
                }

                // 回退目录被同一 uid 下的所有应用共享：文件名带项目哈希，
                // 逐项目隔离（配合 JSON 内的项目哈希二次校验）
                return $dir.'/'.self::CACHE_FILE.'.'.self::projectHash($projectDir);
            }
            // 仅本次新建的目录收紧权限：已存在的目录可能是有意共享的
            // （0755/0775），收紧会让 fpm/cli 双用户部署立即不可访问
            @chmod($dir, 0700);
        }

        return $dir.'/'.self::CACHE_FILE;
    }

    /**
     * 进程有效 uid（进程属主）.
     *
     * getmyuid() 返回「脚本文件属主」而非进程属主，fpm/常驻进程下二者可能不同，
     * 与「uid 隔离」的语义不一致；因此优先使用 posix_geteuid()，
     * posix 扩展缺失时退回 getmyuid()。
     */
    private static function currentUid(): string
    {
        $uid = \function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if (!\is_int($uid) || $uid <= 0) {
            return 'anon';
        }

        return (string) $uid;
    }

    /**
     * 项目目录哈希：缓存归属校验与回退文件名的隔离键.
     */
    private static function projectHash(string $projectDir): string
    {
        return md5($projectDir);
    }

    /**
     * 读取缓存文件.
     *
     * 缓存以 JSON 存储、用 json_decode 读取，不执行缓存文件中的任何代码；
     * 文件损坏（例如并发写入留下的半截文件）时返回 null，
     * 由调用方重新聚合.
     *
     * 缓存里带项目哈希做二次校验：回退目录被同一 uid 下的多个应用共享时，
     * 读到不属于本项目的缓存一律视为未命中（重新聚合），避免加载到别的
     * 应用的配置类清单与组件扫描命名空间.
     *
     * @return array{configuration: list<string>, component_scan: list<string>}|null
     */
    private function readCache(string $cacheFile, string $projectHash): ?array
    {
        $content = @file_get_contents($cacheFile);
        if (false === $content) {
            return null;
        }
        /** @var mixed $cached */
        $cached = json_decode($content, true);
        if (!is_array($cached)) {
            return null;
        }
        // 缓存不属于本项目（或旧格式没有项目标识）：按未命中处理
        if (($cached['project'] ?? null) !== $projectHash) {
            return null;
        }
        if (isset($cached['configuration'], $cached['component_scan'])
            && is_array($cached['configuration'])
            && is_array($cached['component_scan'])
        ) {
            // 非字符串条目视为缓存损坏的一部分，直接丢弃
            return [
                'configuration' => array_values(array_filter($cached['configuration'], 'is_string')),
                'component_scan' => array_values(array_filter($cached['component_scan'], 'is_string')),
            ];
        }

        return null;
    }

    /**
     * @param array{configuration: list<string>, component_scan: list<string>} $aggregate
     */
    private function writeCache(string $cacheFile, array $aggregate, string $projectHash): void
    {
        $content = json_encode(
            ['project' => $projectHash] + $aggregate,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
        if (false === $content) {
            return;
        }

        // 缓存文件只是聚合清单的镜像（不含任何用户数据），失败时降级为不缓存。
        // 先写临时文件再 rename：同一文件系统上的 rename 是原子操作，
        // 并发冷启动时不会读到写了一半的缓存文件
        $tmpFile = self::tempFile($cacheFile);
        if (false === @file_put_contents($tmpFile, $content)
            || !@chmod($tmpFile, 0600)
            || !@rename($tmpFile, $cacheFile)
        ) {
            @unlink($tmpFile);
        }
    }

    /**
     * 缓存写入用的临时文件路径：每次写入唯一.
     *
     * FrankenPHP worker 模式是同进程多线程，各线程 getmypid() 相同——裸 pid
     * 命名会让并发冷启动的多个线程写同一个临时文件，再各自 rename/unlink
     * 互相踩踏（与 cache 的 FileDriver 同款问题）。pid 之后补随机后缀保证
     * 每次写入有独立的临时路径.
     */
    private static function tempFile(string $cacheFile): string
    {
        return $cacheFile.'.tmp.'.getmypid().'-'.bin2hex(random_bytes(8));
    }
}
