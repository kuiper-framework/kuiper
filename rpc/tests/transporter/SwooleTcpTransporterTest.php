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

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\SwooleCoroutineTcpTransporter;
use kuiper\rpc\transporter\SwooleTcpTransporter;
use kuiper\rpc\transporter\TransporterInterface;
use kuiper\swoole\coroutine\Coroutine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SwooleTcpTransporter / SwooleCoroutineTcpTransporter 的报文收发与错误映射.
 *
 * 两个实现类代码完全一致（历史原因存在两份），因此用 data provider 同时覆盖。
 */
class SwooleTcpTransporterTest extends TestCase
{
    /**
     * @return array<string, array{class-string<TransporterInterface>}>
     */
    public static function transporterClassProvider(): array
    {
        return [
            'swoole tcp transporter' => [SwooleTcpTransporter::class],
            'swoole coroutine tcp transporter' => [SwooleCoroutineTcpTransporter::class],
        ];
    }

    /**
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendDirectRejectsNonSocketConnection(string $transporterClass): void
    {
        $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 12345));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected Swoole\Coroutine\Socket');

        $transporter->sendDirect('not-a-swoole-socket', new TcpTransportRequest('ping'));
    }

    /**
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendDirectSendsContentAndReturnsResponse(string $transporterClass): void
    {
        $this->requireSwoole();

        $socket = $this->createMock(\Swoole\Coroutine\Socket::class);
        // 发送内容带 4 字节长度前缀（TcpFrame 帧协议，与 SocketTcpTransporter 一致）
        $socket->expects($this->once())
            ->method('send')
            ->with(pack('N', 4).'ping')
            ->willReturn(8);
        // recv 按帧头、body 分两次返回
        $socket->expects($this->exactly(2))
            ->method('recv')
            ->willReturnOnConsecutiveCalls(pack('N', 4), 'pong');

        $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 12345));
        $response = $transporter->sendDirect($socket, new TcpTransportRequest('ping'));

        $this->assertSame('pong', $response->getContent());
    }

    /**
     * recv() 返回 false（对端关闭连接）时必须抛出连接异常，而不是伪装成空内容的成功响应.
     *
     * 原用例断言「返回空内容响应」固化了缺陷：连接断开/超时被伪装成空响应的“成功”，
     * 错误要推迟到 codec 解码时才暴露且语义错乱.
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendDirectThrowsWhenConnectionClosed(string $transporterClass): void
    {
        $this->requireSwoole();

        $socket = $this->createMock(\Swoole\Coroutine\Socket::class);
        $socket->method('send')->willReturn(4);
        $socket->method('recv')->willReturn(false);

        $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 12345));

        $this->expectException(ConnectionException::class);
        $transporter->sendDirect($socket, new TcpTransportRequest('ping'));
    }

    /**
     * send() 返回 false（写入失败）时必须抛出连接异常.
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendDirectThrowsWhenSendFails(string $transporterClass): void
    {
        $this->requireSwoole();

        $socket = $this->createMock(\Swoole\Coroutine\Socket::class);
        $socket->method('send')->willReturn(false);

        $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 12345));

        $this->expectException(ConnectionException::class);
        $transporter->sendDirect($socket, new TcpTransportRequest('ping'));
    }

    /**
     * socket 层抛出的异常必须原样透传（transporter 不吞错误）.
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendDirectPropagatesSocketFailure(string $transporterClass): void
    {
        $this->requireSwoole();

        $socket = $this->createMock(\Swoole\Coroutine\Socket::class);
        $socket->method('send')->willThrowException(new \RuntimeException('send failed'));

        $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 12345));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('send failed');

        $transporter->sendDirect($socket, new TcpTransportRequest('ping'));
    }

    /**
     * 未建立连接时 close() 必须是安全的 no-op.
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testCloseWithoutConnectionIsSafe(string $transporterClass): void
    {
        $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 12345));

        $transporter->close();

        $this->addToAssertionCount(1);
    }

    /**
     * 真实 TCP 回环测试：随机端口 + 用完立即关闭 + 断言端口已释放.
     *
     * 前置条件：需要 Swoole 扩展（协程 socket 只能在协程内使用）与本地回环网络。
     * 回环服务端放在独立的短生命周期子进程里（Swoole 6.2.3 在同进程内同时持有
     * 服务端与客户端协程 socket 时会在进程退出阶段 core dump）。
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendDirectRoundTripsOverLoopbackSocket(string $transporterClass): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }

        $server = $this->startEchoServer();
        try {
            $port = $server['port'];
            $roundTrip = null;
            $closedError = null;

            $this->runInCoroutine(function () use ($port, $transporterClass, &$roundTrip, &$closedError): void {
                $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', $port));

                $client = $this->createClientSocket($port);
                try {
                    $response = $transporter->sendDirect($client, new TcpTransportRequest('ping'));
                    $roundTrip = $response->getContent();
                } finally {
                    $client->close();
                }

                // 第二次连接：服务端不回写直接关闭 -> recv() 返回 false -> 连接异常（不能伪装成空响应）
                $client = $this->createClientSocket($port);
                try {
                    $transporter->sendDirect($client, new TcpTransportRequest('ping'));
                } catch (ConnectionException $e) {
                    $closedError = $e;
                } finally {
                    $client->close();
                }
            });

            $this->assertSame('ping', $roundTrip);
            $this->assertInstanceOf(ConnectionException::class, $closedError);
        } finally {
            $server['stop']();
        }

        // 用完立即关闭后，端口必须已释放（可重新监听）
        $rebound = @stream_socket_server('tcp://127.0.0.1:'.$server['port'], $errno, $errstr);
        if (false !== $rebound) {
            fclose($rebound);
        }
        $this->assertNotFalse(
            $rebound,
            sprintf('port %d should be released after use (errno: %s)', $server['port'], (string) $errno)
        );
    }

    /**
     * send() 自行建连的回环测试（Swoole 6 兼容性修复后 send() 必须可用）.
     *
     * Swoole >= 6 的 `Swoole\Coroutine\Socket` 构造签名改为 domain/type/protocol 并要求显式 connect()，
     * 旧行为直接用 host/port/timeout 构造会抛 TypeError。此处走 transporter 内部的 connect() 路径。
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendRoundTripsOverLoopbackSocket(string $transporterClass): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }

        $server = $this->startEchoServer();
        try {
            $roundTrip = null;
            $closedError = null;

            // 单协程、单通道，不用 Channel/sleep（Swoole 6.2.3 在多协程共享 Channel
            // 或嵌套挂起时进程退出会崩溃）
            $this->runInCoroutine(function () use ($server, $transporterClass, &$roundTrip, &$closedError): void {
                $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', $server['port']));
                $roundTrip = $transporter->send(new TcpTransportRequest('ping'))->getContent();
                $transporter->close();

                // 第二条连接：服务端不回写直接关闭 -> recv() 返回 false -> 连接异常（不能伪装成空响应）
                $other = new $transporterClass(new Endpoint('tcp', '127.0.0.1', $server['port']));
                try {
                    $other->send(new TcpTransportRequest('ping'));
                } catch (ConnectionException $e) {
                    $closedError = $e;
                } finally {
                    $other->close();
                }
            });

            $this->assertSame('ping', $roundTrip);
            $this->assertInstanceOf(ConnectionException::class, $closedError);
        } finally {
            $server['stop']();
        }
    }

    /**
     * send() 建连失败必须抛出明确的异常，而不是静默返回空响应.
     *
     * @param class-string<TransporterInterface> $transporterClass
     */
    #[DataProvider('transporterClassProvider')]
    public function testSendThrowsWhenConnectFails(string $transporterClass): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }

        $exception = null;
        $this->runInCoroutine(function () use ($transporterClass, &$exception): void {
            $transporter = new $transporterClass(new Endpoint('tcp', '127.0.0.1', 1));
            try {
                $transporter->send(new TcpTransportRequest('ping'));
            } catch (\RuntimeException $e) {
                $exception = $e;
            }
        });

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('connect 127.0.0.1:1 failed', (string) $exception->getMessage());
    }

    /**
     * 启动一个短生命周期的回环回显服务端（独立子进程），返回端口与停止回调.
     *
     * 服务端：第一条连接按帧原样回显收到的字节（客户端发送的已是带
     * 4 字节长度前缀的完整帧），第二条连接直接关闭（模拟对端断开）。
     *
     * @return array{port: int, stop: callable(): void}
     */
    private function startEchoServer(): array
    {
        $serverCode = <<<'PHP'
            $server = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
            if (!$server) { fwrite(STDERR, "bind failed: $errstr\n"); exit(1); }
            $name = stream_socket_get_name($server, false);
            fwrite(STDOUT, (int) substr($name, strrpos($name, ':') + 1) . "\n");
            fflush(STDOUT);
            for ($i = 0; $i < 2; $i++) {
                $conn = @stream_socket_accept($server, 10);
                if (!$conn) { break; }
                $data = fread($conn, 4096);
                if (0 === $i) { fwrite($conn, $data); }
                fclose($conn);
            }
            fclose($server);
            PHP;

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, '-r', $serverCode], $descriptors, $pipes);
        if (!is_resource($process)) {
            self::fail('cannot start the loopback echo server');
        }

        $port = (int) trim((string) fgets($pipes[1]));
        if ($port <= 0) {
            proc_terminate($process);
            proc_close($process);
            self::fail('the loopback echo server did not report a port');
        }

        return [
            'port' => $port,
            'stop' => static function () use ($process, $pipes): void {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($process);
            },
        ];
    }

    /**
     * 在协程内执行回调，兼容"普通形态"与"协程形态"两种执行环境.
     *
     * 协程形态（tests/run-with-coroutine.php 把整个 PHPUnit 放进 Swoole\Coroutine\run()）
     * 下测试方法体本身已运行在协程上下文内，此时再调 Coroutine\run() 属于嵌套事件循环：
     * Swoole 不支持，内层 Scheduler::start() 会 Fatal
     * "Unable to call Event::wait() in coroutine"，整个测试进程 exit 255.
     * 这种情况下直接在当前协程内执行回调即可（Swoole\Coroutine\Socket 本就只在协程内可用）。
     *
     * @param callable(): void $callback
     */
    private function runInCoroutine(callable $callback): void
    {
        if (Coroutine::isEnabled()) {
            $callback();

            return;
        }

        \Swoole\Coroutine\run($callback);
    }

    /**
     * 兼容 Swoole 5（构造函数为 host/port/timeout）与 Swoole 6（domain/type/protocol + connect）两种 API.
     */
    private function createClientSocket(int $port): \Swoole\Coroutine\Socket
    {
        $constructor = new \ReflectionMethod(\Swoole\Coroutine\Socket::class, '__construct');
        if ('int' === (string) $constructor->getParameters()[0]->getType()) {
            // Swoole >= 6.0：new Socket(domain, type) + connect()
            $client = new \Swoole\Coroutine\Socket(AF_INET, SOCK_STREAM);
        } else {
            // Swoole <= 5.x：new Socket(host, port, timeout) 自带连接
            $client = new \Swoole\Coroutine\Socket('127.0.0.1', $port, 2.0);
        }

        $this->assertTrue($client->connect('127.0.0.1', $port, 2.0), 'connect the client socket');

        return $client;
    }

    /**
     * \Swoole\Coroutine\Socket 只在 Swoole 扩展存在时可用（没有扩展时无法 mock）.
     */
    private function requireSwoole(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }
    }
}
