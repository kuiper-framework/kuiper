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
        if (null !== $cacheFile
            && is_file($cacheFile)
            && filemtime($cacheFile) >= max((int) filemtime($composerJsonFile), is_file($installedJsonFile) ? (int) filemtime($installedJsonFile) : 0)
        ) {
            $cached = $this->readCache($cacheFile);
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
            $this->writeCache($cacheFile, $aggregate);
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
        /** @var array<string, true> $configurations */
        $configurations = [];
        /** @var list<string> $frameworkConfigurations kuiper\ 前缀，框架默认装配 */
        $frameworkConfigurations = [];
        /** @var array<string, true> $componentScan */
        $componentScan = [];

        $collect = static function (array $extra) use (&$configurations, &$frameworkConfigurations, &$componentScan): void {
            $declared = $extra['configuration'] ?? [];
            foreach (is_array($declared) ? $declared : [] as $configurationClass) {
                if (!is_string($configurationClass) || '' === $configurationClass) {
                    continue;
                }
                $configurationClass = ltrim($configurationClass, '\\');
                if (str_starts_with($configurationClass, 'kuiper\\')) {
                    if (!isset($configurations[$configurationClass])) {
                        $configurations[$configurationClass] = true;
                        $frameworkConfigurations[] = $configurationClass;
                    }
                } elseif (!isset($configurations[$configurationClass])) {
                    $configurations[$configurationClass] = true;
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
                $collect($kuiperExtra);
            }
        }

        // 根包（应用自身）的声明视为应用配置，排在第三方之后
        $rootConfigurations = [];
        $rootScan = [];
        $collectRoot = static function (array $extra) use (&$rootConfigurations, &$rootScan): void {
            $declared = $extra['configuration'] ?? [];
            foreach (is_array($declared) ? $declared : [] as $configurationClass) {
                if (is_string($configurationClass) && '' !== $configurationClass) {
                    $rootConfigurations[ltrim($configurationClass, '\\')] = true;
                }
            }
            $declaredScan = $extra['component-scan'] ?? [];
            foreach (is_array($declaredScan) ? $declaredScan : [] as $namespace) {
                if (is_string($namespace) && '' !== $namespace) {
                    $rootScan[rtrim($namespace, '\\').'\\'] = true;
                }
            }
        };
        $collectRoot($rootExtra);

        $nonFramework = array_diff(array_keys($configurations), $frameworkConfigurations);
        sort($nonFramework);

        $mergedScan = array_merge(array_keys($componentScan), array_keys($rootScan));
        $mergedScan = array_values(array_unique($mergedScan));
        sort($mergedScan);

        return [
            'configuration' => array_values(array_merge(
                $frameworkConfigurations,
                $nonFramework,
                array_keys($rootConfigurations)
            )),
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
     */
    private function cacheFile(string $projectDir): ?string
    {
        $dir = $projectDir.'/'.self::CACHE_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        if (!@chmod($dir, 0700)) {
            return null;
        }

        return $dir.'/'.self::CACHE_FILE;
    }

    /**
     * 读取缓存文件.
     *
     * 缓存以 JSON 存储、用 json_decode 读取，不执行缓存文件中的任何代码；
     * 文件损坏（例如并发写入留下的半截文件）时返回 null，
     * 由调用方重新聚合.
     *
     * @return array{configuration: list<string>, component_scan: list<string>}|null
     */
    private function readCache(string $cacheFile): ?array
    {
        $content = @file_get_contents($cacheFile);
        if (false === $content) {
            return null;
        }
        /** @var mixed $cached */
        $cached = json_decode($content, true);
        if (is_array($cached)
            && isset($cached['configuration'], $cached['component_scan'])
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
    private function writeCache(string $cacheFile, array $aggregate): void
    {
        $content = json_encode($aggregate, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (false === $content) {
            return;
        }

        // 缓存文件只是聚合清单的镜像（不含任何用户数据），失败时降级为不缓存。
        // 先写临时文件再 rename：同一文件系统上的 rename 是原子操作，
        // 并发冷启动时不会读到写了一半的缓存文件
        $tmpFile = $cacheFile.'.'.getmypid().'.tmp';
        if (false === @file_put_contents($tmpFile, $content)
            || !@chmod($tmpFile, 0600)
            || !@rename($tmpFile, $cacheFile)
        ) {
            @unlink($tmpFile);
        }
    }
}
