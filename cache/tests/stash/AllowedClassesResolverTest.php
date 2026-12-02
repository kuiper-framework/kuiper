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

namespace kuiper\cache\tests\stash;

use kuiper\cache\stash\AllowedClassesResolver;
use PHPUnit\Framework\TestCase;

class WildcardDtoUser
{
    public object $child;

    private string $hidden = 'secret';
}

class WildcardDtoOrder
{
    public string $no = 'A-1';
}

class WildcardDtoItem
{
    public string $sku = 'sku-1';
}

/**
 * 通配 payload 探针：藏在字符串值里的伪对象头即使被列入白名单，
 * unserialize 也不会实例化它（不在结构位置）——用 __wakeup 计数证明.
 */
class WildcardPayloadProbe
{
    public static int $wakeupCount = 0;

    public function __wakeup(): void
    {
        ++self::$wakeupCount;
    }
}

/**
 * AllowedClassesResolver 的通配展开语义.
 */
class AllowedClassesResolverTest extends TestCase
{
    protected function setUp(): void
    {
        WildcardPayloadProbe::$wakeupCount = 0;
    }

    /**
     * false / true 原样透传：语义不变，也不扫描 payload.
     */
    public function testFalseAndTruePassThroughWithoutScanningPayload(): void
    {
        $this->assertFalse(AllowedClassesResolver::resolve('', false));
        $this->assertTrue(AllowedClassesResolver::resolve('', true));
        $this->assertTrue(AllowedClassesResolver::resolve(serialize(new \stdClass()), true));
    }

    /**
     * 纯精确类名列表原样透传（顺序也保持）：现有路径行为零变化.
     */
    public function testExactOnlyListPassesThroughUntouched(): void
    {
        $payload = serialize(new WildcardDtoUser());
        $exact = [WildcardDtoUser::class, \stdClass::class];

        $this->assertSame($exact, AllowedClassesResolver::resolve($payload, $exact));
    }

    /**
     * 通配命中：嵌套子类与宿主类（含私有属性）都按具体类名展开.
     */
    public function testWildcardExpandsToMatchingClassNamesIncludingNestedOnes(): void
    {
        $user = new WildcardDtoUser();
        $user->child = new WildcardDtoItem();
        $payload = serialize(['u' => $user, 'o' => new WildcardDtoOrder()]);

        $resolved = AllowedClassesResolver::resolve($payload, ['kuiper\cache\tests\stash\WildcardDto*']);
        $this->assertIsArray($resolved);
        $this->assertContains(WildcardDtoUser::class, $resolved);
        $this->assertContains(WildcardDtoItem::class, $resolved);
        $this->assertContains(WildcardDtoOrder::class, $resolved);

        // 展开结果直接可用：整棵对象树被还原
        $restored = unserialize($payload, ['allowed_classes' => $resolved]);
        $this->assertIsArray($restored);
        $this->assertInstanceOf(WildcardDtoUser::class, $restored['u']);
        $this->assertInstanceOf(WildcardDtoItem::class, $restored['u']->child);
        $this->assertHiddenSecret($restored['u']);
    }

    /**
     * 命名空间边界："Foo\*" 只匹配子命名空间，不误伤同前缀的类名.
     */
    public function testWildcardDoesNotMatchClassNameSharingTheSamePrefix(): void
    {
        $payload = 'O:9:"WildcardX":0:{}'; // 形如 WildcardDto* 前缀但不落在命名空间边界

        $this->assertSame([], AllowedClassesResolver::resolve($payload, ['Wildcard\*']));
        // 反向确认：落在命名空间边界的前缀能命中
        $payload = 'O:16:"Wildcard\RealDto":0:{}';
        $this->assertSame(
            ['Wildcard\RealDto'],
            AllowedClassesResolver::resolve($payload, ['Wildcard\*']),
            '命中前缀须落在命名空间边界：Wildcard\* 应提取 Wildcard\\RealDto'
        );
    }

    /**
     * 精确 + 通配混用：精确条目原样保留，通配条目展开为命中的具体类名.
     */
    public function testExactAndWildcardEntriesCanBeMixed(): void
    {
        $payload = serialize(new WildcardDtoOrder());

        $resolved = AllowedClassesResolver::resolve(
            $payload,
            [\DateTimeImmutable::class, 'kuiper\cache\tests\stash\WildcardDto*']
        );
        $this->assertIsArray($resolved);

        $this->assertSame(\DateTimeImmutable::class, $resolved[0]);
        $this->assertContains(WildcardDtoOrder::class, $resolved);
        $this->assertNotContains(WildcardDtoUser::class, $resolved);
    }

    /**
     * 裸 "*" 等于放行一切类，必须显式改用 true：抛出 InvalidArgumentException.
     */
    public function testBareWildcardEntryIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_classes=true');

        AllowedClassesResolver::resolve(serialize(new \stdClass()), ['*']);
    }

    /**
     * 空串条目作为前缀会匹配一切类名（无声放开白名单），同样拒绝.
     */
    public function testEmptyEntryIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty class name strings');

        AllowedClassesResolver::resolve(serialize(new \stdClass()), ['']);
    }

    /**
     * 对抗性 payload：长度正确的伪对象头藏在字符串值里时，
     * 提取会把它多列入白名单（无害），但 unserialize 不会实例化它——
     * 它不在结构位置上，__wakeup 计数保持为 0.
     */
    public function testObjectHeaderInsideStringValueIsNeverInstantiated(): void
    {
        $fakeHeader = sprintf('O:%d:"%s":1:{s:1:"a";i:1;}', strlen(WildcardPayloadProbe::class), WildcardPayloadProbe::class);
        $payload = serialize(['x' => $fakeHeader]);

        $resolved = AllowedClassesResolver::resolve($payload, ['kuiper\cache\tests\stash\WildcardPayload*']);
        $this->assertIsArray($resolved);

        // 多列：伪对象头的类名被列入白名单（宁多勿漏）
        $this->assertContains(WildcardPayloadProbe::class, $resolved);

        $restored = unserialize($payload, ['allowed_classes' => $resolved]);
        $this->assertIsArray($restored);
        $this->assertSame($fakeHeader, $restored['x']);
        $this->assertSame(0, WildcardPayloadProbe::$wakeupCount);
    }

    /**
     * 畸形（长度声明与实际不符）的伪对象头被跳过：unserialize 自身也
     * 解析不了它，不存在实例化风险.
     */
    public function testMalformedObjectHeaderIsSkipped(): void
    {
        $payload = 'O:999:"Wildcard\NoSuch":0:{}';

        $this->assertSame([], AllowedClassesResolver::resolve($payload, ['Wildcard\*']));
    }

    /**
     * 私有属性名的 \0Class\0prop 形态：属性名的类名部分不会被实例化，
     * 但宿主类的对象头必须被覆盖（嵌套对象的还原见通配命中用例）.
     */
    public function testPrivatePropertyNameFormDoesNotHideTheHostClass(): void
    {
        $payload = serialize(new WildcardDtoUser());
        // 宿主类的对象头 + 私有属性 \0Class\0hidden 都出现在 payload 中
        $resolved = AllowedClassesResolver::resolve($payload, ['kuiper\cache\tests\stash\WildcardDto*']);
        $this->assertIsArray($resolved);
        $this->assertContains(WildcardDtoUser::class, $resolved);
        $restored = unserialize($payload, ['allowed_classes' => $resolved]);
        $this->assertHiddenSecret($restored);
    }

    /**
     * 大小写不敏感：与 PHP 白名单对精确类名的比较语义一致.
     */
    public function testWildcardMatchIsCaseInsensitive(): void
    {
        $payload = serialize(new WildcardDtoOrder());

        $resolved = AllowedClassesResolver::resolve($payload, ['kuiper\CACHE\tests\STASH\wildcarddto*']);
        $this->assertIsArray($resolved);

        $this->assertContains(WildcardDtoOrder::class, $resolved);
    }

    /**
     * 前导反斜杠的完全限定名写法（IDE 补全常见形态）被接受.
     */
    public function testLeadingBackslashInWildcardIsAccepted(): void
    {
        $payload = serialize(new WildcardDtoOrder());

        $resolved = AllowedClassesResolver::resolve($payload, ['\kuiper\cache\tests\stash\WildcardDto*']);
        $this->assertIsArray($resolved);

        $this->assertContains(WildcardDtoOrder::class, $resolved);
    }

    /**
     * 私有属性经反射读取（serialize 只关心属性名，不关心可见性）.
     */
    private function assertHiddenSecret(mixed $user): void
    {
        $prop = new \ReflectionProperty(WildcardDtoUser::class, 'hidden');
        $this->assertSame('secret', $prop->getValue($user));
    }
}
