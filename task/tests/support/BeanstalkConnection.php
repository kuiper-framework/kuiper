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

namespace kuiper\task\support;

use Pheanstalk\Pheanstalk;
use Pheanstalk\SocketFactory;
use Pheanstalk\Values\SocketImplementation;
use Pheanstalk\Values\Timeout;

/**
 * 测试侧 beanstalkd 连接的统一入口：显式 stream socket 实现.
 *
 * Pheanstalk 5.1.0 默认探测在有 ext-sockets 时选 SocketSocket，其
 * getLine() 用 socket_read(..., PHP_NORMAL_READ) 逐字节读
 * （vendor/pda/pheanstalk v5.1.0 src/Socket/SocketSocket.php:96-109）——
 * PHP ext-sockets 对该模式在 EAGAIN/EWOULDBLOCK（SO_RCVTIMEO 到期）时
 * 无限重试、无视超时：服务端无响应时连接永久阻塞，receiveTimeout 完全
 * 失效。CI 全服务形态的 unit 套件曾因此整批 job 挂死（beanstalkd 响应
 * 一慢即无限等待，SIGSTOP + strace 实测 recvfrom 连续 EAGAIN 无限循环）。
 *
 * StreamSocket 走 stream_set_timeout，fgets 超时返回 false → 抛
 * ConnectionException，读操作有界。生产侧 BeanstalkQueue::getConnection()
 * 已作同样选择；测试侧统一走本入口，避免默认探测重新引入该库缺陷。
 */
final class BeanstalkConnection
{
    /**
     * 建立显式 stream 实现的 pheanstalk 连接.
     *
     * @param int $connectTimeout 连接超时（秒）
     * @param int $receiveTimeout 读超时（秒）
     */
    public static function connect(
        string $host,
        int $port,
        int $connectTimeout = 2,
        int $receiveTimeout = 10,
    ): Pheanstalk {
        return Pheanstalk::createWithFactory(new SocketFactory(
            $host,
            $port,
            SocketImplementation::STREAM,
            new Timeout($connectTimeout),
            new Timeout($receiveTimeout),
        ));
    }
}
