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

namespace kuiper\otel;

/**
 * 供 otel 包测试复用的协程执行助手（本地自备，不依赖 kuiper/swoole 的 autoload-dev）.
 *
 * 为什么不直接用 kuiper\swoole\RunsInCoroutine：该 trait 定义在 swoole 包的
 * autoload-dev（swoole/tests/），composer 不会把依赖方的 autoload-dev 下发给
 * 依赖方——拆包仓独立 CI 里 require-dev kuiper/swoole 也拿不到该 trait。
 * 按「不把测试助手搬进 src 污染公共 API」的原则，各包自备最小助手。
 *
 * 语义与 swoole/tests/RunsInCoroutine.php 一致：已在协程内直接执行，
 * 普通形态新起一个协程；另加 extension_loaded('swoole') 守卫——拆包仓 CI
 * 不装 swoole 扩展，守卫缺失会在 \Swoole\Coroutine 处致命错误。
 */
trait RunsInCoroutine
{
    /**
     * 在协程内执行回调：协程形态下直接执行（已在 \Swoole\Coroutine\run 内），
     * 普通形态新起一个协程.
     */
    private function runInCoroutine(callable $callback): void
    {
        if (!extension_loaded('swoole') || !class_exists(\Swoole\Coroutine::class)) {
            // 无 swoole 扩展：无从起协程，直接执行（调用方通常有
            // #[RequiresPhpExtension('swoole')] 守卫，这里只是兜底不致命）
            $callback();

            return;
        }

        if (\Swoole\Coroutine::getCid() > 0) {
            // 已在协程内：直接执行，避免嵌套 Coroutine\run（Fatal）
            $callback();

            return;
        }

        \Swoole\Coroutine\run($callback);
    }
}
