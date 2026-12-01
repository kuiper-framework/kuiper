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
}
