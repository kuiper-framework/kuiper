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

namespace kuiper\cache;

use kuiper\cache\support\FailingCache;
use PHPUnit\Framework\TestCase;

/**
 * ChainedCache 的失败传播：任一层失败，整体返回 false（写失败不被静默吞掉）。
 *
 * 与此同时，失败层不阻断其它层：所有层都会被访问，聚合结果后返回。
 */
class ChainedCacheFailurePropagationTest extends TestCase
{
    public function testSetPropagatesFailure(): void
    {
        [$chained, $failing, $healthy] = $this->chain();

        self::assertFalse($chained->set('key', 'value'));
        self::assertTrue($failing->setCalls > 0, '失败层也应被访问');
        self::assertSame('value', $healthy->get('key'), '失败层不应阻断其它层的写入');
    }

    public function testDeletePropagatesFailure(): void
    {
        [$chained, $failing, $healthy] = $this->chain();
        $healthy->set('key', 'value');

        self::assertFalse($chained->delete('key'));
        self::assertTrue($failing->deleteCalls > 0);
        self::assertFalse($healthy->has('key'), '失败层不应阻断其它层的删除');
    }

    public function testClearPropagatesFailure(): void
    {
        [$chained, $failing, $healthy] = $this->chain();
        $healthy->set('key', 'value');

        self::assertFalse($chained->clear());
        self::assertTrue($failing->clearCalls > 0);
        self::assertFalse($healthy->has('key'), '失败层不应阻断其它层的清空');
    }

    public function testSetMultiplePropagatesFailure(): void
    {
        [$chained, $failing, $healthy] = $this->chain();

        self::assertFalse($chained->setMultiple(['a' => 1, 'b' => 2]));
        self::assertTrue($failing->setCalls > 0);
        self::assertSame(1, $healthy->get('a'));
        self::assertSame(2, $healthy->get('b'));
    }

    public function testDeleteMultiplePropagatesFailure(): void
    {
        [$chained, $failing, $healthy] = $this->chain();
        $healthy->set('a', 1);
        $healthy->set('b', 2);

        self::assertFalse($chained->deleteMultiple(['a', 'b']));
        self::assertTrue($failing->deleteCalls > 0);
        self::assertFalse($healthy->has('a'));
        self::assertFalse($healthy->has('b'));
    }

    /**
     * 全部层都成功时返回 true.
     */
    public function testAllLayersSucceedReturnsTrue(): void
    {
        $healthy = new ArrayCache();
        $chained = new ChainedCache([$healthy]);

        self::assertTrue($chained->set('key', 'value'));
        self::assertTrue($chained->delete('key'));
        self::assertTrue($chained->clear());
        self::assertTrue($chained->setMultiple(['a' => 1]));
        self::assertTrue($chained->deleteMultiple(['a']));
    }

    /**
     * @return array{0: ChainedCache, 1: FailingCache, 2: ArrayCache}
     */
    private function chain(): array
    {
        $failing = new FailingCache();
        $healthy = new ArrayCache();

        return [new ChainedCache([$healthy, $failing]), $failing, $healthy];
    }
}
