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

namespace kuiper\cache\stash;

use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use PHPUnit\Framework\TestCase;

/**
 * 删除语义的两条边界：
 * - delete()/deleteItem() 是**精确删除**（只删该键，不动子键）；
 * - clear($key) 是**键树语义**（删该键及其 '/' 分隔的子键，
 *   但不误删仅共享前缀字符的兄弟键）。
 */
class KeyTreeDeleteTest extends TestCase
{
    public function testClearRemovesTheKeyAndItsChildren(): void
    {
        $driver = new Ephemeral();
        $this->seed($driver);

        self::assertTrue($driver->clear('a'));

        self::assertSame([], $driver->getData('a'));
        self::assertSame([], $driver->getData('a/b'));
        self::assertSame([], $driver->getData('a/b/c'));
    }

    public function testClearDoesNotRemoveSiblingsSharingOnlyThePrefix(): void
    {
        $driver = new Ephemeral();
        $this->seed($driver);

        $driver->clear('a');

        self::assertNotSame([], $driver->getData('ab'), '裸前缀匹配会误删 ab 这样的兄弟键');
        self::assertSame([], $driver->getData('a/b2'), 'a/b2 是 a 的子键，应按分段边界被删除');
    }

    public function testDeleteRemovesOnlyTheExactKey(): void
    {
        $driver = new Ephemeral();
        $this->seed($driver);

        self::assertTrue($driver->delete('a'));

        self::assertSame([], $driver->getData('a'));
        self::assertNotSame([], $driver->getData('a/b'), '精确删除不应级联到子键');
        self::assertNotSame([], $driver->getData('ab'));
    }

    public function testDeleteOfMissingKeySucceeds(): void
    {
        $driver = new Ephemeral();

        self::assertTrue($driver->delete('missing/key'));
    }

    /**
     * 池层的 deleteItem() 走驱动的精确删除，不走键树语义.
     */
    public function testPoolDeleteItemRemovesOnlyTheExactKey(): void
    {
        $pool = new CacheItemPool(new Composite(['drivers' => [new Ephemeral()]]));
        foreach (['user/1', 'user/1/profile', 'userx'] as $key) {
            $item = $pool->getItem($key);
            $item->set($key);
            $pool->save($item);
        }

        self::assertTrue($pool->deleteItem('user/1'));

        self::assertFalse($pool->hasItem('user/1'));
        self::assertTrue($pool->hasItem('user/1/profile'), 'deleteItem 不应级联删除子键');
        self::assertTrue($pool->hasItem('userx'), 'deleteItem 不应误删同前缀兄弟键');
    }

    /**
     * 写入 a / a/b / a/b/c / ab / a/b2 作为键树边界用例.
     */
    private function seed(Ephemeral $driver): void
    {
        foreach (['a', 'a/b', 'a/b/c', 'ab', 'a/b2'] as $key) {
            $driver->storeData($key, $key, time() + 3600);
        }
    }
}
