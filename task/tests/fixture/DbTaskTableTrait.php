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

namespace kuiper\task\fixture;

/**
 * db 驱动队列表建表辅助（测试与组件文档「db 驱动」节的 DDL 同款）.
 *
 * 框架不自动建表——安装时手工执行组件文档给出的 DDL；测试照同款结构
 * 建临时表（每个用例独立随机表名，互不污染）.
 */
trait DbTaskTableTrait
{
    /**
     * 建队列表（已存在则先删）.
     */
    protected function createTaskTable(\PDO $pdo, string $table): void
    {
        $pdo->exec(sprintf(
            'CREATE TABLE %s (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                tube VARCHAR(128) NOT NULL DEFAULT %s,
                payload BLOB NOT NULL,
                priority INT UNSIGNED NOT NULL DEFAULT 1024,
                state ENUM(%s) NOT NULL DEFAULT %s,
                available_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                reserved_at BIGINT UNSIGNED NULL DEFAULT NULL,
                ttr INT UNSIGNED NOT NULL DEFAULT 60,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                reserves INT UNSIGNED NOT NULL DEFAULT 0,
                timeouts INT UNSIGNED NOT NULL DEFAULT 0,
                buries INT UNSIGNED NOT NULL DEFAULT 0,
                kicks INT UNSIGNED NOT NULL DEFAULT 0,
                created_at BIGINT UNSIGNED NOT NULL,
                updated_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (id),
                KEY idx_task_poll (tube, state, priority, id),
                KEY idx_task_reclaim (state, reserved_at),
                KEY idx_task_cleanup (state, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            $table,
            $pdo->quote('default'),
            implode(', ', array_map(static fn (string $s): string => $pdo->quote($s), ['ready', 'reserved', 'buried'])),
            $pdo->quote('ready')
        ));
    }
}
