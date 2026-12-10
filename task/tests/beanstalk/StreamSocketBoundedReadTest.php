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

use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\SocketFactory;
use Pheanstalk\Values\SocketImplementation;
use Pheanstalk\Values\Timeout;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;

/**
 * beanstalkd 连接读超时回归测试：显式 STREAM 实现的服务端无响应读必须有界.
 *
 * 背景：Pheanstalk 5.1.0 默认实现探测在有 ext-sockets 时选 SocketSocket，
 * 其 getLine() 用 socket_read(..., PHP_NORMAL_READ) 逐字节读
 * （vendor/pda/pheanstalk v5.1.0 src/Socket/SocketSocket.php:96-109）——
 * PHP ext-sockets 对该模式在 EAGAIN/EWOULDBLOCK（SO_RCVTIMEO 到期）时
 * 无限重试、无视超时，服务端无响应时连接永久阻塞、10s 的
 * receiveTimeout 完全失效。CI 全服务形态的 unit 套件曾因此整批 job
 * 挂死（phpunit 与 service 容器抢 2 核，beanstalkd 响应一慢就无限等待，
 * SIGSTOP beanstalkd + strace 实测 recvfrom 连续 EAGAIN 无限循环）。
 *
 * BeanstalkQueue::getConnection() 显式选 SocketImplementation::STREAM
 * 绕开该库缺陷（StreamSocket 走 stream_set_timeout，fgets 超时返回
 * false → 抛 ConnectionException）。本用例用「监听但永不响应」的本地
 * TCP 服务锁定该有界语义。
 *
 * 注：SocketSocket 的挂死路径无法在本套件内断言（断言它就等于让测试
 * 进程复现挂死），故只锁定修复后的 STREAM 有界行为。
 */
class StreamSocketBoundedReadTest extends TestCase
{
    public function testStreamImplementationBoundedReadOnSilentServer(): void
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped("本地监听 socket 建立失败：$errstr");
        }
        $name = (string) stream_socket_get_name($server, false);
        $colon = strrpos($name, ':');
        self::assertNotFalse($colon, '监听地址应含端口段');
        $port = (int) substr($name, $colon + 1);

        // 与 BeanstalkQueue::getConnection() 同构：显式 STREAM 实现 +
        // connectTimeout；receiveTimeout 用 2s（生产 10s，这里收短让
        // 用例总耗时可控——超时值本身不参与断言，断言的是「有界返回」）
        $pheanstalk = Pheanstalk::createWithFactory(new SocketFactory(
            '127.0.0.1',
            $port,
            SocketImplementation::STREAM,
            new Timeout(1),
            new Timeout(2),
        ));

        $start = microtime(true);
        try {
            $pheanstalk->useTube(new TubeName('kuiper-test-silent'));
            self::fail('无响应服务端的读操作应在 receiveTimeout 到期时抛 ConnectionException');
        } catch (ConnectionException) {
            $elapsed = microtime(true) - $start;
            self::assertLessThan(
                5.0,
                $elapsed,
                '读操作应在 receiveTimeout 附近有界返回，实测 '.round($elapsed, 2).'s（永久阻塞 = 库缺陷回归）',
            );
        } finally {
            fclose($server);
        }
    }
}
