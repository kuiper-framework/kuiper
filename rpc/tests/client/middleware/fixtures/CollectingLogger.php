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

namespace kuiper\rpc\client\middleware\fixtures;

use Psr\Log\AbstractLogger;

/**
 * 收集日志记录的测试用 Logger.
 */
class CollectingLogger extends AbstractLogger
{
    /**
     * @var array<int, array{level: mixed, message: string, context: array<mixed>}>
     */
    private array $records = [];

    /**
     * @param mixed[] $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * @return array<int, array{level: mixed, message: string, context: array<mixed>}>
     */
    public function getRecords(): array
    {
        return $this->records;
    }

    /**
     * 返回第一条指定级别的日志记录.
     *
     * @return array{level: mixed, message: string, context: array<mixed>}|null
     */
    public function findByLevel(string $level): ?array
    {
        foreach ($this->records as $record) {
            if ($record['level'] === $level) {
                return $record;
            }
        }

        return null;
    }

    /**
     * 返回指定级别的日志条数.
     */
    public function countByLevel(string $level): int
    {
        $count = 0;
        foreach ($this->records as $record) {
            if ($record['level'] === $level) {
                ++$count;
            }
        }

        return $count;
    }
}
