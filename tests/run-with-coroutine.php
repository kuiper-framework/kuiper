#!/usr/bin/env php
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

use Swoole\Coroutine;

require __DIR__.'/../vendor/autoload.php';

kuiper\swoole\coroutine\Coroutine::enable();

Coroutine\run(static function () {
    // 在协程环境中运行 PHPUnit
    $argv = $_SERVER['argv'];
    array_shift($argv); // 移除当前脚本名

    // 调用 PHPUnit
    $_SERVER['argv'] = array_merge(['phpunit'], $argv);

    // 使用 PHPUnit 的应用程序入口
    $application = new PHPUnit\TextUI\Application();
    $application->run($_SERVER['argv']);
});
