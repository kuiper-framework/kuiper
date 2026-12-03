<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * codec 误配探测：服务端显式设 RPC_SERVER_CODEC=json（严格 JSON-RPC 2.0）时，
 * v0.8 / TARS 客户端仍会带 @extended 请求——服务端按严格 JSON-RPC 响应，
 * 客户端不报错却拿到空字段（跨版本互操作验证报告 §7）。
 *
 * 探测只告警、不中断：纯 json 部署是合法形态；请求体含 @extended 才说明
 * 对端是 v0.8/TARS 客户端，而 kuiper 自己的 jsonrpcc 客户端从不输出该字段。
 */
class CodecMisconfigurationWarningTest extends TestCase
{
    public function testJsonCodecWarnsOnV08ClientRequest(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var array<int, array{level: string, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $codec = new HttpJsonRpcCodec();
        $codec->setLogger($logger);

        // v0.8 客户端请求特征：params 为位置数组 + @extended + 整数 id
        $codec->decodeRequest(new HttpTransportRequest(
            'http://rpc.test/rpc',
            'POST',
            '{"id":1,"jsonrpc":"2.0","method":"Demo.query","params":["1.1.1.1"],"@extended":"1.0"}',
            ['Content-Type' => 'application/json']
        ));

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => 'warning' === $r['level']));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('v0.8', $warnings[0]['message']);
        $this->assertStringContainsString('RPC_SERVER_CODEC=tars', $warnings[0]['message']);
    }

    public function testJsonCodecDoesNotWarnOnOwnClient(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var array<int, array{level: string, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };

        $codec = new HttpJsonRpcCodec();
        $codec->setLogger($logger);

        // kuiper v0.9 的 jsonrpc 客户端：不带 @extended
        $codec->decodeRequest(new HttpTransportRequest(
            'http://rpc.test/rpc',
            'POST',
            '{"jsonrpc":"2.0","method":"Demo.query","params":{"ip":"1.1.1.1"},"id":7}',
            ['Content-Type' => 'application/json']
        ));

        $this->assertSame([], $logger->records);
    }

    public function testTarsCodecDoesNotWarnOnExtendedRequest(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var array<int, array{level: string, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };

        $codec = new TarsHttpJsonRpcCodec();
        $codec->setLogger($logger);

        // TARS codec 复用父类解码，parent::decodeRequest 不能把 @extended 当成误配
        $codec->decodeRequest(new HttpTransportRequest(
            'http://rpc.test/rpc',
            'POST',
            '{"id":1,"jsonrpc":"2.0","method":"Demo.query","params":["1.1.1.1"],"@extended":"1.0"}',
            ['Content-Type' => 'application/json']
        ));

        $this->assertSame([], $logger->records);
    }

    public function testJsonCodecWithoutLoggerStillDecodes(): void
    {
        // 未注入 logger（代码里直接 new HttpJsonRpcCodec()）时探测不能引入失败
        $codec = new HttpJsonRpcCodec();
        $request = $codec->decodeRequest(new HttpTransportRequest(
            'http://rpc.test/rpc',
            'POST',
            '{"id":1,"jsonrpc":"2.0","method":"Demo.query","params":["1.1.1.1"],"@extended":"1.0"}',
            ['Content-Type' => 'application/json']
        ));

        $this->assertSame(['1.1.1.1'], $request->getRpcMethod()->getArguments());
    }
}
