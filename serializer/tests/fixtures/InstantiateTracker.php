<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

/**
 * 实例化副作用探针：用于断言反序列化路径从未还原报文中注入的对象
 * （unserialize allowed_classes=false 防护）.
 *
 * 注意：unserialize 重建对象不会调用 __construct，副作用必须挂在
 * __wakeup（unserialize 完成还原时必然触发）才能观测到对象复活。
 */
class InstantiateTracker
{
    public static int $constructed = 0;

    public function __construct()
    {
        ++self::$constructed;
    }

    public function __wakeup(): void
    {
        ++self::$constructed;
    }
}
