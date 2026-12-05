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
use kuiper\task\command\TaskCleanupCommand;
use kuiper\task\fixture\DbTaskTableTrait;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use kuiper\task\db\DbQueue;

/**
 * task-cleanup 命令专项测试：buried 保留策略清理 / dry-run 预览 /
 * kick 重放 / 非 db 驱动拒绝执行（真实 MySQL，连不上整类 skip）.
 */
class TaskCleanupCommandTest extends TestCase
{
    use DbTaskTableTrait;

    private const DEFAULT_DSN = 'mysql:dbname=kuiper_test;host=127.0.0.1;port=23306;charset=utf8mb4';

    private const DEFAULT_USER = 'root';

    private const DEFAULT_PASS = 'root';

    private string $table;

    private int $now;

    private \PDO $pdo;

    private DbQueue $queue;

    private CommandTester $tester;

    protected function setUp(): void
    {
        $dsn = (string) (getenv('KUIPER_TEST_MYSQL_DSN') ?: self::DEFAULT_DSN);
        $user = (string) (getenv('KUIPER_TEST_MYSQL_USER') ?: self::DEFAULT_USER);
        $pass = (string) (getenv('KUIPER_TEST_MYSQL_PASS') ?: self::DEFAULT_PASS);
        try {
            $probe = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]);
            $probe->query('SELECT 1')->closeCursor();
        } catch (\PDOException $e) {
            $this->markTestSkipped("MySQL 不可用（{$dsn}）：{$e->getMessage()}");
        }

        $this->table = 'kuiper_task_cleanup_'.bin2hex(random_bytes(4));
        $this->now = 1700000000;
        $this->createTaskTable($probe, $this->table);
        $this->pdo = $probe;
        $queue = new DbQueue(new Connection($dsn, $user, $pass), $this->table, ['default'], fn (): int => $this->now);
        $queue->setLogger(new \Psr\Log\NullLogger());
        // put 投递预检需要解析处理器（本测试只关心清理链路）
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());
        $this->queue = $queue;
        $this->tester = new CommandTester(new TaskCleanupCommand($queue));
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->exec('DROP TABLE IF EXISTS '.$this->table);
    }

    public function testCleanupDeletesExpiredBuriedTasksOnly(): void
    {
        $this->putBuried('old', $this->now - 8 * 86400);
        $this->putBuried('fresh', $this->now - 86400);

        $this->tester->execute(['--buried-days' => '7']);

        self::assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        self::assertSame('deleted 1 buried task(s) older than 7 day(s)', trim($this->tester->getDisplay()));
        self::assertSame(1, $this->countRows(), '仅过期行被删除');
    }

    public function testDryRunCountsWithoutDeleting(): void
    {
        $this->putBuried('old', $this->now - 8 * 86400);

        $this->tester->execute(['--buried-days' => '7', '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        self::assertSame('1 buried task(s) older than 7 day(s) would be deleted', trim($this->tester->getDisplay()));
        self::assertSame(1, $this->countRows(), 'dry-run 不删除');
    }

    public function testKickReDeliversBuriedTask(): void
    {
        $this->putBuried('kicked', $this->now);

        $this->tester->execute(['--kick' => '1']);

        self::assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        self::assertSame('task 1 kicked back to ready', trim($this->tester->getDisplay()));
        $row = $this->fetchRow(1);
        self::assertNotNull($row);
        self::assertSame('ready', $row['state']);
        self::assertSame(1, (int) $row['kicks']);
    }

    public function testKickRejectsNonNumericId(): void
    {
        $this->tester->execute(['--kick' => 'abc']);

        self::assertSame(Command::INVALID, $this->tester->getStatusCode());
        self::assertStringContainsString('numeric task id', $this->tester->getDisplay());
    }

    public function testKickReportsMissingTask(): void
    {
        $this->tester->execute(['--kick' => '42']);

        self::assertSame(Command::FAILURE, $this->tester->getStatusCode());
        self::assertStringContainsString('not found or not in buried state', $this->tester->getDisplay());
    }

    public function testRejectsNonDbDriverQueue(): void
    {
        $queue = new class() implements QueueInterface {
            public function put(TaskInterface $task, ?PutOptions $options = null): TaskHandle
            {
                return new TaskHandle('0');
            }

            public function capabilities(): TaskCapabilities
            {
                return new TaskCapabilities(false, false, false, false, false, false);
            }
        };
        $tester = new CommandTester(new TaskCleanupCommand($queue));
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('TASK_DRIVER=db', $tester->getDisplay());
    }

    private function putBuried(string $arg, int $updatedAt): TaskHandle
    {
        $handle = $this->queue->put(new FooTask($arg));
        $stmt = $this->pdo->prepare('UPDATE '.$this->table." SET state = 'buried', updated_at = ? WHERE id = ?");
        $stmt->execute([$updatedAt, (int) $handle->getId()]);

        return $handle;
    }

    private function countRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM '.$this->table)->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRow(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT state, kicks FROM '.$this->table.' WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return false === $row ? null : $row;
    }
}
