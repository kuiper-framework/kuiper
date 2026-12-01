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

namespace kuiper\cache\support;

/**
 * 记录全部日志的 PSR-3 替身，供断言驱动新增的告警路径.
 */
final class RecordingLogger extends \Psr\Log\AbstractLogger
{
    /**
     * @var array<int, array{level: string, message: string, context: array<mixed>}>
     */
    public array $records = [];

    /**
     * @param mixed        $level
     * @param string       $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => $message,
            'context' => $context,
        ];
    }

    /**
     * @return array<int, array{level: string, message: string, context: array<mixed>}>
     */
    public function recordsOf(string $level): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['level'] === $level
        ));
    }

    public function hasRecord(string $level, string $messagePart): bool
    {
        foreach ($this->recordsOf($level) as $record) {
            if (str_contains($record['message'], $messagePart)) {
                return true;
            }
        }

        return false;
    }
}
