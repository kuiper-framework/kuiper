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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 可路由任务 id 编解码单测（无需 beanstalkd 服务）：编码/解析往返、
 * hash 跨进程稳定性、非本格式输入（含旧版裸数字 handle）解析拒绝.
 */
class JobIdCodecTest extends TestCase
{
    public function testEncodeProducesRoutableFormat(): void
    {
        $id = JobIdCodec::encode('2be81134b304', 42, '900150983cd2');
        self::assertSame('e2be81134b304:42:900150983cd2', $id);
    }

    public function testEncodeNormalizesIntJobId(): void
    {
        // pheanstalk JobId::getId() 返回数字串：int 与数字串形态等价
        self::assertSame(
            JobIdCodec::encode('2be81134b304', 42, '900150983cd2'),
            JobIdCodec::encode('2be81134b304', '42', '900150983cd2'),
        );
    }

    public function testParseRoundTrip(): void
    {
        $parsed = JobIdCodec::parse('e6701125a3aef:12345:900150983cd2');
        self::assertNotNull($parsed);
        self::assertSame('6701125a3aef', $parsed->endpointHash);
        self::assertSame('12345', $parsed->jobId);
        self::assertSame('900150983cd2', $parsed->payloadHash);
    }

    /**
     * 旧版本签发的裸数字 handle：不带前缀，必须解析为 null（走兼容扫描路径）.
     */
    public function testParseRejectsLegacyBareNumericId(): void
    {
        self::assertNull(JobIdCodec::parse('12345'));
    }

    #[DataProvider('provideMalformedIds')]
    public function testParseRejectsMalformedIds(string $id): void
    {
        self::assertNull(JobIdCodec::parse($id), "格式非法的 id 必须解析为 null: {$id}");
    }

    public static function provideMalformedIds(): iterable
    {
        yield '空串' => [''];
        yield '缺 payload 段' => ['e2be81134b304:42'];
        yield '缺 jobId 段' => ['e2be81134b304::900150983cd2'];
        yield '端点 hash 非十六进制' => ['ezzzzzzzzzzz:42:900150983cd2'];
        yield '端点 hash 过长' => ['e2be81134b304a:42:900150983cd2'];
        yield 'payload 摘要过短' => ['e2be81134b304:42:900150983cd'];
        yield 'jobId 非数字' => ['e2be81134b304:4x2:900150983cd2'];
        yield 'jobId 负数' => ['e2be81134b304:-1:900150983cd2'];
        yield '大写十六进制' => ['E2BE81134B304:42:900150983CD2'];
        yield '多余段' => ['e2be81134b304:42:900150983cd2:extra'];
        yield '纯字母' => ['default'];
    }

    /**
     * 端点 hash 是 host:port 的纯函数：同配置任何进程算出同值（跨进程
     * stat 路由一致性的依据）.
     */
    public function testEndpointHashIsStableAcrossProcesses(): void
    {
        self::assertSame('2be81134b304', JobIdCodec::endpointHash('127.0.0.1', 11300));
        self::assertSame('6701125a3aef', JobIdCodec::endpointHash('127.0.0.1', 11301));
        // 不同端口不同 hash（多实例路由互不混淆）
        self::assertNotSame(JobIdCodec::endpointHash('127.0.0.1', 11300), JobIdCodec::endpointHash('127.0.0.1', 11301));
        // 同 host:port 恒等（重复计算稳定性）
        self::assertSame(JobIdCodec::endpointHash('beanstalk.infra.svc', 11300), JobIdCodec::endpointHash('beanstalk.infra.svc', 11300));
    }

    public function testPayloadHashMatchesMd5Prefix(): void
    {
        self::assertSame('900150983cd2', JobIdCodec::payloadHash('abc'));
        self::assertNotSame(JobIdCodec::payloadHash('abc'), JobIdCodec::payloadHash('abd'));
    }
}
