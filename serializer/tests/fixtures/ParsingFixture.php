<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

use kuiper\serializer\attribute\SerializeIgnore;
use kuiper\serializer\attribute\SerializeName;

/**
 * getter/setter 解析规则夹具（变异测试试点 #30 的幸存变异体修复）.
 *
 * 覆盖：命名约定（get/is/has/set + lcfirst）、参数个数、可见性与静态过滤、
 * SerializeIgnore、SerializeName 传播、属性类型回填，以及不应误伤的
 * "方法名内含 get" 场景。
 */
class ParsingFixture
{
    private string $foo = '';

    private bool $done = false;

    #[SerializeName('renamed')]
    private string $renamedField = '';

    /** 供 getSecret 返回；static 属性不进 metadata，也不得被属性派生收录 */
    private static string $secret = 's3cret';

    /** static 属性：isStatic 过滤的探针 */
    private static int $staticProp = 1;

    public function getFoo(): string
    {
        return $this->foo;
    }

    public function setFoo(string $foo): void
    {
        $this->foo = $foo;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    public function setDone(bool $done): void
    {
        $this->done = $done;
    }

    /** has 前缀：无对应属性，只由方法解析注册 */
    public function hasMeta(): bool
    {
        return true;
    }

    /** 无返回类型（type unknown）：验证属性类型向 getter 回填 */
    public function getRenamedField()
    {
        return $this->renamedField;
    }

    /** 无参数类型注解（type unknown）：验证属性类型向 setter 回填 */
    public function setRenamedField($renamedField): void
    {
        $this->renamedField = (string) $renamedField;
    }

    /** 两参数：不得注册为 setter */
    public function setCounter(int $counter, int $step): void
    {
    }

    /** 单参数但非 set 前缀：不得注册为 setter */
    public function annotate(string $label): void
    {
    }

    /** private：不得进 metadata */
    private function getSecret(): string
    {
        return self::$secret;
    }

    /** static：不得进 metadata */
    public static function getStaticValue(): int
    {
        return self::$staticProp;
    }

    #[SerializeIgnore]
    public function getIgnored(): string
    {
        return 'ignored';
    }

    /** 方法名内含 get 但不是 getter：无锚点误匹配的探针 */
    public function widgetGetter(): void
    {
    }
}
