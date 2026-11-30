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

namespace kuiper\logger\processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class CoroutineIdProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        foreach ($this->get() as $name => $val) {
            $record->extra[$name] = $val;
        }

        return $record;
    }

    /**
     * @return array<mixed>
     */
    public function get(): array
    {
        return array_filter([
            'pid' => getmypid(),
            'cid' => $this->getCoroutineId(),
        ]);
    }

    /**
     * 协程 ID；非 Swoole 协程环境返回 0（与 kuiper\swoole\coroutine\Coroutine 的语义一致）.
     *
     * 这里用运行时探测而不是依赖 swoole 包：logger 作为底层组件不应反向依赖 swoole。
     */
    private function getCoroutineId(): int
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            return 0;
        }
        try {
            $cid = \Swoole\Coroutine::getCid();
        } catch (\Throwable) {
            return 0;
        }

        return is_int($cid) && $cid > 0 ? $cid : 0;
    }
}
