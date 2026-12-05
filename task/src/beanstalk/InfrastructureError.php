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

namespace kuiper\task\beanstalk;

use Pheanstalk\Exception\ServerException;

/**
 * beanstalkd 基础设施类错误的识别（自 job-queue 生产实践平移）.
 *
 * binlog 写失败、磁盘满等非确定性故障，语义上应与连接失败同等对待
 * （多端点投递时切换下一实例重试），保证任务至少投递一次；
 * JOB_TOO_BIG、FORMATTING 等确定性错误与实例健康无关，直接抛给业务方.
 */
final class InfrastructureError
{
    private const PATTERNS = ['/ioerror/i', '/out_of_memory/i'];

    public static function isInfrastructure(ServerException $e): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $e->getMessage())) {
                return true;
            }
        }

        return false;
    }
}
