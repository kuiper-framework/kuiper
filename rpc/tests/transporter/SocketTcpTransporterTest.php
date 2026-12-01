<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\SocketTcpTransporter;
use PHPUnit\Framework\TestCase;

class SocketTcpTransporterTest extends TestCase
{
    public function testCloseWithoutConnect(): void
    {
        $endpoint = new Endpoint('tcp', '127.0.0.1', 12345);
        $transporter = new SocketTcpTransporter($endpoint);
        $transporter->close();
        $this->assertTrue(true);
    }

    public function testSendInvalidRequestThrows(): void
    {
        $endpoint = new Endpoint('tcp', '127.0.0.1', 12345);
        $transporter = new SocketTcpTransporter($endpoint);
        $request = $this->createMock(\kuiper\rpc\transporter\message\TransportRequestInterface::class);

        $this->expectException(\InvalidArgumentException::class);
        $transporter->send($request);
    }

    public function testEndpointInfo(): void
    {
        $endpoint = new Endpoint('tcp', '192.168.1.1', 9999, 3.0, 10.0);
        $transporter = new SocketTcpTransporter($endpoint);
        $this->assertSame($endpoint, $endpoint);
    }

    public function testRejectsResponseFrameLargerThanLimit(): void
    {
        // 帧长度直接取自对端 4 字节前缀且无上限时，恶意/故障对端可声明 2GB 长度打爆内存
        $serverCode = <<<'PHP'
            $s = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
            $name = stream_socket_get_name($s, false);
            fwrite(STDOUT, (int) substr($name, strrpos($name, ':') + 1) . "\n");
            fflush(STDOUT);
            $c = stream_socket_accept($s, 10);
            if ($c) {
                fread($c, 4096);
                fwrite($c, pack('N', 0x7FFFFFFF)); // 2GB 帧长，远超上限
                fflush($c);
                sleep(1);
                fclose($c);
            }
            fclose($s);
            PHP;

        $process = proc_open([PHP_BINARY, '-r', $serverCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process, 'start the fake server');
        $port = (int) trim((string) fgets($pipes[1]));
        $this->assertGreaterThan(0, $port, 'the fake server did not report a port');

        try {
            $transporter = new SocketTcpTransporter(new Endpoint('tcp', '127.0.0.1', $port));

            $this->expectException(ConnectionException::class);
            $this->expectExceptionMessage('exceeds limit');
            $transporter->send(new TcpTransportRequest('ping'));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }
}
