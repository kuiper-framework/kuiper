<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\attribute\Command;
use PHPUnit\Framework\TestCase;

/**
 * v0.8 风格的命令 attribute：kuiper\di\attribute\Command.
 *
 * v0.8 的命令类用这个 attribute 声明命令名（kuiper\swoole\Application 扫描注册）；
 * v0.9 改用 Symfony 的 #[AsCommand]，但保留本 attribute 让 v0.8 的命令类无需改写。
 */
class LegacyCommandTest extends TestCase
{
    public function testCommandNameIsKept(): void
    {
        $attribute = new Command('query');

        $this->assertSame('query', $attribute->getName());
    }

    public function testCommandNameDefaultsToEmptyString(): void
    {
        $attribute = new Command();

        $this->assertSame('', $attribute->getName());
    }

    public function testComponentIdIsNotTakenFromCommandName(): void
    {
        // 命令名与组件 ID 是两回事：组件 ID 用类名，命令名只用于 console 注册
        $attribute = new Command('query');

        $this->assertNull($attribute->value);
    }
}
