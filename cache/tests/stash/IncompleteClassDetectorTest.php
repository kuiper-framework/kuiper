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

use PHPUnit\Framework\TestCase;

/**
 * 三个缓存驱动（Redis / 文件 / 内存）共用 __PHP_Incomplete_Class 检测器：
 * 检测必须覆盖嵌套数组与任意对象的属性（含 protected/private），
 * 命中即按 miss 处理.
 */
class IncompleteClassDetectorTest extends TestCase
{
    public function testDetectsTopLevelIncompleteClass(): void
    {
        $this->assertTrue(IncompleteClassDetector::contains(
            $this->incompleteClass()
        ));
    }

    public function testDetectsIncompleteClassInsideArray(): void
    {
        $this->assertTrue(IncompleteClassDetector::contains([
            'list' => [
                'nested' => $this->incompleteClass(),
            ],
        ]));
    }

    public function testDetectsIncompleteClassInsideStdClass(): void
    {
        $host = new \stdClass();
        $host->obj = $this->incompleteClass();

        $this->assertTrue(IncompleteClassDetector::contains($host));
    }

    public function testDetectsIncompleteClassInsideArbitraryObjectProperty(): void
    {
        // 只有 stdClass 之外的类也会被检查：白名单内的宿主对象里嵌着
        // 白名单外的对象是最常见的组合
        $host = new DetectorHostFixture();
        $host->inner = $this->incompleteClass();

        $this->assertTrue(IncompleteClassDetector::contains($host));
    }

    public function testDetectsIncompleteClassInsidePrivateProperty(): void
    {
        // (array) 强转能看到 private 属性；get_object_vars() 只看得到 public，
        // 漏检私有属性会让业务代码拿到哑对象而不是明确的 miss
        $host = new DetectorPrivateHostFixture($this->incompleteClass());

        $this->assertTrue(IncompleteClassDetector::contains($host));
    }

    public function testCleanPayloadIsNotFlagged(): void
    {
        $host = new DetectorHostFixture();
        $host->inner = new \DateTimeImmutable('2026-01-01');
        $host->secret = ['plain' => 'string', 1, 2.5, true, null];

        $this->assertFalse(IncompleteClassDetector::contains([
            'obj' => $host,
            'date' => new \DateTimeImmutable(),
        ]));
    }

    public function testScalarPayloadIsNotFlagged(): void
    {
        $this->assertFalse(IncompleteClassDetector::contains(['a' => 1, 'b' => 'x']));
        $this->assertFalse(IncompleteClassDetector::contains(null));
        $this->assertFalse(IncompleteClassDetector::contains('string'));
    }

    public function testRecursionDepthIsCapped(): void
    {
        // 深度上限 8：超深的异常结构返回 false（防御性上限，不无限递归）
        $deep = [];
        $cursor = &$deep;
        for ($i = 0; $i < 20; ++$i) {
            $cursor['next'] = [];
            $cursor = &$cursor['next'];
        }
        $cursor['obj'] = $this->incompleteClass();

        $this->assertFalse(IncompleteClassDetector::contains($deep));
    }

    private function incompleteClass(): object
    {
        // 模拟 allowed_classes 白名单外的类反序列化后的结果
        $value = unserialize(serialize(new DetectorMissingFixture()), ['allowed_classes' => false]);
        \assert($value instanceof \__PHP_Incomplete_Class);

        return $value;
    }
}

class DetectorHostFixture
{
    /** @var object|null */
    public $inner;

    /** @var array<mixed> */
    public array $secret = [];
}

class DetectorPrivateHostFixture
{
    /** @var object|null */
    private $hidden;

    public function __construct(?object $hidden = null)
    {
        $this->hidden = $hidden;
    }
}

/**
 * 白名单外的类（用于制造 __PHP_Incomplete_Class）.
 */
class DetectorMissingFixture
{
    public string $name = 'missing';
}
