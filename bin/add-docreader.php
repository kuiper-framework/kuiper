<?php

declare(strict_types=1);

/**
 * 给包源码补齐 .docreader 版权头。
 *
 * 用法：
 *   php bin/add-docreader.php                 # 全量扫描根 composer.json 声明的各包 src/
 *   php bin/add-docreader.php a.php b.php     # 只处理指定文件（git hook 用）
 */

$root = dirname(__DIR__);
$docreader = @file_get_contents($root.'/.docreader');
if (false === $docreader || '' === trim($docreader)) {
    fwrite(STDERR, "错误：缺少 .docreader 文件或内容为空\n");
    exit(1);
}
$docreader = rtrim($docreader, "\n");

$files = array_slice($argv, 1);
if ([] !== $files) {
    // hook 模式：只处理传入的文件，不依赖 vendor/
    $changed = 0;
    foreach ($files as $file) {
        if (!is_file($file) || 'php' !== strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            continue;
        }
        if (add_docreader($file, $docreader)) {
            echo $file, "\n";
            ++$changed;
        }
    }
    if ($changed > 0) {
        echo "已为 {$changed} 个文件补齐 docreader 头部\n";
    }

    exit(0);
}

// 全量模式：扫描根 composer.json 声明的所有包
require $root.'/vendor/autoload.php';
chdir($root);
$composer = json_decode((string) file_get_contents($root.'/composer.json'), true);
$dirs = array_map(
    static fn (string $dir): string => str_replace('/src', '', $dir),
    array_values($composer['autoload']['psr-4'])
);

$finder = \Symfony\Component\Finder\Finder::create()
    ->in($dirs)
    ->notPath(['tests'])
    ->name('*.php');

foreach ($finder->files() as $file) {
    echo $file, "\n";
    add_docreader($file->getRealPath(), $docreader);
}

/**
 * 文件里已有头部时返回 false，否则插入并返回 true.
 */
function add_docreader(string $file, string $doc): bool
{
    $code = file_get_contents($file);
    if (false !== strpos($code, $doc)) {
        return false;
    }
    $lines = explode("\n", $code);
    array_splice($lines, 1, 0, ["\n".$doc."\n"]);

    return false !== file_put_contents($file, implode("\n", $lines));
}
