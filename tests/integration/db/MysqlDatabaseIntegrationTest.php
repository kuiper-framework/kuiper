<?php

declare(strict_types=1);

namespace kuiper\integration\db;

use function kuiper\helper\env;

/**
 * MySQL 集成测试（真实连接）.
 *
 * 连接参数可用 KUIPER_TEST_MYSQL_DSN / KUIPER_TEST_MYSQL_USER /
 * KUIPER_TEST_MYSQL_PASS 覆盖；连不上时整类 skip。
 */
final class MysqlDatabaseIntegrationTest extends AbstractDatabaseIntegrationTestCase
{
    protected function getDriver(): string
    {
        return 'mysql';
    }

    protected function getDsn(): string
    {
        return (string) env('KUIPER_TEST_MYSQL_DSN', 'mysql:dbname=kuiper_test;host=127.0.0.1;port=3306;charset=utf8mb4');
    }

    protected function getUsername(): string
    {
        return (string) env('KUIPER_TEST_MYSQL_USER', 'root');
    }

    protected function getPassword(): string
    {
        return (string) env('KUIPER_TEST_MYSQL_PASS', '');
    }

    protected function createTables(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS integration_users');
        $pdo->exec(
            'CREATE TABLE integration_users (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(64) NOT NULL,
                status INT NOT NULL DEFAULT 0,
                meta JSON NULL,
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * 服务端断连后 Statement 路径自愈：disconnect + 重连 + 重试一次
     * （doQuery 的断连判定含 ErrorException——mysqlnd 告警被全局
     * error handler 升级成的 ErrorException 也参与重建判定）.
     */
    public function testStatementRecoversAfterServerKillsConnection(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if (0 === (error_reporting() & $severity)) {
                return false;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $connection = $this->pool->take();
            $clientId = (int) $connection->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
            // 服务端主动关闭（等价 wait_timeout 到期的硬断）
            $this->pool->take()->getPdo()->exec('SET SESSION wait_timeout = 3');
            sleep(4);

            // 空闲期间服务端已关闭连接：builder 的 Statement 路径
            // （prepare + execute，与 Connection::query/exec 同样裸露于
            // mysqlnd 层）自动断连重连并成功
            $repository = $this->createUserRepository();
            $user = self::makeUser('after-disconnect', 3);
            $repository->insert($user);
            self::assertNotNull($user->id);

            $found = $repository->findById((int) $user->id);
            self::assertNotNull($found);
            self::assertSame('after-disconnect', $found->name);

            // 重建发生在同一个 Connection bean 内部：连接 id 已更换
            $newClientId = (int) $connection->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
            self::assertNotSame($clientId, $newClientId, '断连重试应重建物理连接');
        } finally {
            restore_error_handler();
        }
    }
}
