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

namespace kuiper\task\consumer;

use PHPUnit\Framework\TestCase;

class HealthFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir().'/kuiper-healthfile-test-'.getmypid();
        @mkdir($dir, 0777, true);
        $this->path = $dir.'/health';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path.'*') ?: [] as $file) {
            @unlink((string) $file);
        }
        @rmdir(\dirname($this->path));
    }

    public function testTouchWritesAtomicTimestampRecord(): void
    {
        HealthFile::touch($this->path, 7);

        self::assertFileExists($this->path);
        $content = (string) file_get_contents($this->path);
        self::assertMatchesRegularExpression('/^\d+\|7$/', $content, '内容为 time()|workerId');
        self::assertStringEndsWith('|7', $content);
        self::assertSame(time(), HealthFile::lastTouch($this->path), 'mtime 为刚写入的时刻');
    }

    public function testLastTouchReturnsNullForMissingFile(): void
    {
        self::assertNull(HealthFile::lastTouch($this->path.'/not-exists'));
    }

    public function testIsStaleWhenFileNeverTouched(): void
    {
        self::assertTrue(HealthFile::isStale($this->path.'/not-exists', time()), '文件不存在判定不健康');
    }

    public function testIsStaleAfterLimitExceeded(): void
    {
        $now = 1_700_000_000;
        HealthFile::touch($this->path, 1);
        // 把 mtime 拨回 121 秒前
        touch($this->path, $now - HealthFile::STALENESS_LIMIT - 1);

        self::assertTrue(HealthFile::isStale($this->path, $now), '超过 120s 无刷新判定不健康');
        self::assertFalse(HealthFile::isStale($this->path, $now - 2), '边界内判定健康');
    }

    public function testCustomLimitParameter(): void
    {
        $now = 1_700_000_000;
        HealthFile::touch($this->path, 2);
        touch($this->path, $now - 30);

        self::assertTrue(HealthFile::isStale($this->path, $now, 10), '自定义上限 10s：30s 前的刷新不健康');
        self::assertFalse(HealthFile::isStale($this->path, $now, 60));
    }
}
