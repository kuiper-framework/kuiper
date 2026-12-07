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

namespace kuiper\task;

use kuiper\db\Connection;
use kuiper\task\db\DbQueue;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * DbQueue 断连自愈的判定范围（评审 #8）.
 *
 * withReconnect 只对连接层异常（\PDOException / \ErrorException，与 db 包
 * Connection::exec() 口径一致）重连重试；业务异常必须原样抛出——put() 的
 * INSERT 非幂等，对业务失败重试会产生重复任务。
 *
 * 不依赖真实 MySQL：Connection 子类覆写 getPdo() 返回脚本化 PDO，
 * prepare() 按脚本依次抛指定异常，用调用计数验证「是否重连 / 是否重试」。
 */
class DbQueueReconnectScopeTest extends TestCase
{
    public function testBusinessExceptionWithDisconnectKeywordIsNotRetried(): void
    {
        $pdo = new ScriptedPdo([new \RuntimeException('上游接口失败：mysql server has gone away')]);
        $connection = new SpyConnection($pdo);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('上游接口失败：mysql server has gone away');
        try {
            $this->createQueue($connection)->put(new FooTask('business'));
        } finally {
            self::assertSame(1, $pdo->prepareCalls, '业务异常不重试（否则 INSERT 重复）');
            self::assertSame(0, $connection->disconnectCalls, '业务异常不重连');
            self::assertSame(0, $connection->connectCalls, '业务异常不重连');
        }
    }

    public function testNonDisconnectPdoExceptionIsNotRetried(): void
    {
        $pdo = new ScriptedPdo([new \PDOException('SQLSTATE[42000]: Syntax error')]);
        $connection = new SpyConnection($pdo);

        $this->expectException(\PDOException::class);
        try {
            $this->createQueue($connection)->put(new FooTask('syntax'));
        } finally {
            self::assertSame(1, $pdo->prepareCalls, '非断连的 PDO 错误不重试');
            self::assertSame(0, $connection->disconnectCalls, '非断连的 PDO 错误不重连');
        }
    }

    public function testPdoDisconnectErrorStillReconnectsAndRetriesOnce(): void
    {
        $pdo = new ScriptedPdo([new \PDOException('SQLSTATE[HY000] [2006] MySQL server has gone away')]);
        $connection = new SpyConnection($pdo);

        $handle = $this->createQueue($connection)->put(new FooTask('disconnect'));

        self::assertSame('1', $handle->getId());
        self::assertSame(2, $pdo->prepareCalls, '断连后重试一次');
        self::assertSame(1, $connection->disconnectCalls, '重建连接');
        self::assertSame(1, $connection->connectCalls, '重建连接');
    }

    public function testErrorExceptionFromMysqlndWarningStillReconnectsAndRetriesOnce(): void
    {
        $pdo = new ScriptedPdo([new \ErrorException('Packets out of order. Expected 1 received 0. Packet size=145')]);
        $connection = new SpyConnection($pdo);

        $handle = $this->createQueue($connection)->put(new FooTask('warning'));

        self::assertSame('1', $handle->getId());
        self::assertSame(2, $pdo->prepareCalls, '断连后重试一次');
        self::assertSame(1, $connection->disconnectCalls, '重建连接');
        self::assertSame(1, $connection->connectCalls, '重建连接');
    }

    private function createQueue(Connection $connection): DbQueue
    {
        $queue = new DbQueue($connection, 'kuiper_task', ['default'], static fn (): int => 1700000000);
        $queue->setContainer(new class() implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new FooTaskProcessor();
            }

            public function has(string $id): bool
            {
                return true;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());

        return $queue;
    }
}

/**
 * 记录重连调用的 Connection：getPdo() 返回注入的脚本化 PDO，不建真实连接.
 */
class SpyConnection extends Connection
{
    public int $disconnectCalls = 0;

    public int $connectCalls = 0;

    public function __construct(private readonly \PDO $scriptedPdo)
    {
        parent::__construct('sqlite::memory:');
    }

    public function getPdo(): \PDO
    {
        return $this->scriptedPdo;
    }

    public function disconnect(): void
    {
        ++$this->disconnectCalls;
    }

    public function connectToDatabase(): void
    {
        ++$this->connectCalls;
    }
}

/**
 * 脚本化 PDO：每次 prepare() 依次抛出 $failures 里的异常，用尽后返回成功语句.
 */
class ScriptedPdo extends \PDO
{
    public int $prepareCalls = 0;

    /**
     * @param list<\Throwable> $failures
     */
    public function __construct(private readonly array $failures)
    {
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        ++$this->prepareCalls;
        $failure = $this->failures[$this->prepareCalls - 1] ?? null;
        if (null !== $failure) {
            throw $failure;
        }

        return ScriptedStatement::create();
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return '1';
    }
}

/**
 * 脚本化 PDOStatement：execute() 成功、rowCount() 为 1.
 */
class ScriptedStatement extends \PDOStatement
{
    public static function create(): self
    {
        return new self();
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function rowCount(): int
    {
        return 1;
    }
}
