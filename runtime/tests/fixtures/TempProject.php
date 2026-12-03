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

namespace kuiper\runtime\fixtures;

use kuiper\runtime\Runtime;

/**
 * 临时工程目录.
 *
 * Runtime 需要一个"项目根目录"：里面有 composer.json、vendor/autoload.php、
 * 可选的 src/config.php 与 src/container.php。这里造一个最小可用的目录，
 * vendor/autoload.php 直接复用仓库自身的 autoloader。
 */
final class TempProject
{
    private function __construct(private readonly string $dir)
    {
    }

    /**
     * @param array{
     *     extra?: array<string, mixed>,
     *     config?: string,
     *     container?: string,
     * } $options
     */
    public static function create(array $options = []): self
    {
        $dir = sys_get_temp_dir().'/kuiper-runtime-test-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($dir.'/vendor', 0777, true);

        file_put_contents($dir.'/composer.json', json_encode([
            'name' => 'kuiper/test-project',
            'extra' => $options['extra'] ?? ['kuiper' => []],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 复用宿主测试进程已注册的 composer 自动加载器（vendor 目录由
        // loader 注册表给出）：monorepo 布局是 <root>/vendor，拆包仓布局
        // 是 <split-root>/vendor，不手工拼接层级，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $autoload = array_key_first($loaders).'/autoload.php';
        file_put_contents(
            $dir.'/vendor/autoload.php',
            "<?php\n\nreturn require '".$autoload."';\n"
        );

        if (isset($options['config'])) {
            mkdir($dir.'/src', 0777, true);
            file_put_contents($dir.'/src/config.php', "<?php\n\nreturn ".var_export($options['config'], true).";\n");
        }

        if (isset($options['container'])) {
            mkdir($dir.'/src', 0777, true);
            file_put_contents($dir.'/src/container.php', "<?php\n\nreturn ".var_export($options['container'], true).";\n");
        }

        return new self($dir);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * 用这个目录创建一个 Runtime（不读 .env，不注册错误处理器）.
     */
    public function runtime(): Runtime
    {
        return new Runtime([
            'project_dir' => $this->dir,
            'env' => 'test',
            'debug' => false,
            'disable_dotenv' => true,
            'error_handler' => false,
        ]);
    }

    /**
     * 删除临时目录与自动装配缓存文件.
     */
    public function cleanup(): void
    {
        @unlink(sys_get_temp_dir().'/kuiper-auto-configuration-'.md5($this->dir).'.php');
        $this->removeDirectory($this->dir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
