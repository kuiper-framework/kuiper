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

use function kuiper\helper\env;

/**
 * 任务队列驱动选择.
 *
 * 选择优先级（同名环境变量一律读取当前进程环境）：
 *
 * 1. env `TASK_DRIVER` 显式指定（`file` / `swoole` / `beanstalkd` / `db` / `redis`）：
 *    - `swoole` 要求 `SERVER_MODE=swoole`，否则抛 InvalidArgumentException
 *      （php/frankenphp 进程模型下 swoole 队列无法投递，属配置矛盾，
 *      装配期失败优于运行期静默不可用）；
 *    - `beanstalkd` / `db` / `redis` 无 SERVER_MODE 约束（独立中间件服务 /
 *      应用自有数据库 / redis 实例，任何进程模型均可投递）；依赖
 *      pda/pheanstalk / kuiper/db / (ext-redis 或 predis)，缺失时由对应
 *      TaskConfiguration 装配期抛异常指引安装；
 * 2. 未指定时自动选择：`SERVER_MODE=swoole` 且 `SWOOLE_TASK_WORKER_NUM>0`
 *    → swoole 驱动（一期行为不变）；
 * 3. 其余（php/frankenphp 模式，或 swoole 模式未启用 task worker）
 *    → 进程文件队列（默认）.
 */
final class TaskDrivers
{
    public const DRIVER_FILE = 'file';

    public const DRIVER_SWOOLE = 'swoole';

    public const DRIVER_BEANSTALKD = 'beanstalkd';

    public const DRIVER_DB = 'db';

    public const DRIVER_REDIS = 'redis';

    /**
     * 显式驱动选择；未设置时按 SERVER_MODE / SWOOLE_TASK_WORKER_NUM 自动选择.
     */
    public const ENV_TASK_DRIVER = 'TASK_DRIVER';

    public const ENV_SERVER_MODE = 'SERVER_MODE';

    public const ENV_TASK_WORKER_NUM = 'SWOOLE_TASK_WORKER_NUM';

    private function __construct()
    {
    }

    /**
     * 解析当前环境应使用的队列驱动.
     *
     * @return self::DRIVER_*
     */
    public static function resolve(): string
    {
        $driver = env(self::ENV_TASK_DRIVER);
        if (\is_string($driver) && '' !== $driver) {
            if (!\in_array($driver, [self::DRIVER_FILE, self::DRIVER_SWOOLE, self::DRIVER_BEANSTALKD, self::DRIVER_DB, self::DRIVER_REDIS], true)) {
                throw new \InvalidArgumentException(sprintf('Invalid %s "%s": expected "%s", "%s", "%s", "%s" or "%s"', self::ENV_TASK_DRIVER, $driver, self::DRIVER_FILE, self::DRIVER_SWOOLE, self::DRIVER_BEANSTALKD, self::DRIVER_DB, self::DRIVER_REDIS));
            }
            if (self::DRIVER_SWOOLE === $driver && 'swoole' !== env(self::ENV_SERVER_MODE, 'php')) {
                throw new \InvalidArgumentException(sprintf('%s=%s requires %s=swoole, got %s=%s', self::ENV_TASK_DRIVER, self::DRIVER_SWOOLE, self::ENV_SERVER_MODE, self::ENV_SERVER_MODE, (string) env(self::ENV_SERVER_MODE, 'php')));
            }

            return $driver;
        }

        if ('swoole' === env(self::ENV_SERVER_MODE, 'php')
            && (int) env(self::ENV_TASK_WORKER_NUM, '0') > 0) {
            return self::DRIVER_SWOOLE;
        }

        return self::DRIVER_FILE;
    }
}
