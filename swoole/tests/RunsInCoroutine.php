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

namespace kuiper\swoole;

use kuiper\swoole\coroutine\Coroutine;

/**
 * 供 swoole 包测试复用的协程执行助手.
 *
 * Swoole 禁区：协程内不能再嵌套 Coroutine\run()（Fatal Unable to call
 * Event::wait()）。协程形态（tests/run-with-coroutine.php）下整个
 * PHPUnit 已跑在 Coroutine\run() 内，直接执行回调；仅普通形态新起协程。
 *
 * 协程形态守卫语义（issue #8 条目 200 集中治理）：
 * 需要在协程内执行的用例统一通过 runInCoroutine() 包裹，形态自适应——
 * 普通形态真实新起协程覆盖「从非协程进入」路径，协程形态直接执行覆盖
 * 「已在协程内」路径，两种 CI 形态都不会踩嵌套 run 禁区。
 */
trait RunsInCoroutine
{
    /**
     * 在协程内执行回调：协程形态下直接执行（已在 Coroutine\run 内），
     * 普通形态新起一个协程.
     */
    private function runInCoroutine(callable $callback): void
    {
        if (Coroutine::isEnabled()) {
            $callback();

            return;
        }

        \Swoole\Coroutine\run($callback);
    }
}
