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

namespace kuiper\db\event\listener;

use kuiper\db\event\StatementQueriedEvent;
use kuiper\event\attribute\EventListener;
use kuiper\event\EventListenerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Webmozart\Assert\Assert;

#[EventListener]
class LogStatementQuery implements EventListenerInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

    /** 超过该耗时（毫秒）的成功查询按 warning 记录 */
    private const SLOW_QUERY_THRESHOLD_MS = 1000;

    /** SQL 日志的最大长度，超出截断 */
    private const MAX_SQL_LENGTH = 500;

    /**
     * {@inheritdoc}
     */
    public function __invoke(object $event): void
    {
        Assert::isInstanceOf($event, StatementQueriedEvent::class);
        /** @var StatementQueriedEvent $event */
        $stmt = $event->getStatement();
        $timeMs = 1000 * (microtime(true) - $stmt->getStartTime());
        $exception = $event->getException();
        $level = null !== $exception
            ? 'error'
            : ($timeMs > self::SLOW_QUERY_THRESHOLD_MS ? 'warning' : 'debug');
        $message = null !== $exception ? 'fail query because '.$exception->getMessage() : 'query';

        $this->logger?->$level(self::TAG.$message.sprintf(' %s in %.2fms', self::normalizeSql($stmt->getStatement()), $timeMs), [
            // 绑定参数可能含口令/令牌，默认只记录数量，避免明文落盘
            'params_count' => count($stmt->getBindValues()),
        ]);
    }

    private static function normalizeSql(string $statement): string
    {
        $sql = preg_replace('/\s+/', ' ', $statement) ?? '';
        if (strlen($sql) > self::MAX_SQL_LENGTH) {
            // 提示截断后的总长度，避免误以为只有 MAX_SQL_LENGTH 个字符
            $sql = substr($sql, 0, self::MAX_SQL_LENGTH).sprintf('...(truncated, total %d chars)', strlen($sql));
        }

        return $sql;
    }

    /**
     * {@inheritdoc}
     */
    public function getSubscribedEvent(): string
    {
        return StatementQueriedEvent::class;
    }
}
