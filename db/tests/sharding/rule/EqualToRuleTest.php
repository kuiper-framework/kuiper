<?php

declare(strict_types=1);

namespace kuiper\db\sharding\rule;

use PHPUnit\Framework\TestCase;

/**
 * 分片字段缺失或类型不符必须报错，不能静默路由到 0 号分片。
 */
class EqualToRuleTest extends TestCase
{
    private EqualToRule $rule;

    protected function setUp(): void
    {
        $this->rule = new EqualToRule('user_id');
    }

    public function testReturnsStringFieldValue(): void
    {
        $this->assertSame('u1', $this->rule->getPartition(['user_id' => 'u1']));
    }

    public function testReturnsIntFieldValue(): void
    {
        $this->assertSame(7, $this->rule->getPartition(['user_id' => 7]));
    }

    public function testMissingFieldThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Sharding field "user_id" is missing');

        $this->rule->getPartition(['other' => 'x']);
    }

    public function testNullFieldThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be int or string, null given');

        $this->rule->getPartition(['user_id' => null]);
    }
}
