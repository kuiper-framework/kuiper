<?php

declare(strict_types=1);

namespace kuiper\di;

/**
 * 提供组件类的反射持有与访问.
 *
 * @deprecated 与 kuiper\di\Component 的职责重复：Component 已通过构造器
 *             注入 ReflectionClassInterface。两者同名方法返回类型不同
 *             （\ReflectionClass vs ReflectionClassInterface），同时使用
 *             会让 trait 方法覆盖继承方法、内部状态互不相通。新代码请
 *             直接继承 Component。
 */
trait ComponentTrait
{
    /**
     * @var \ReflectionClass<object>
     */
    private \ReflectionClass $componentClass;

    /**
     * @return \ReflectionClass<object>
     */
    public function getComponentClass(): \ReflectionClass
    {
        return $this->componentClass;
    }

    /**
     * @param \ReflectionClass<object> $componentClass
     */
    public function setComponentClass(\ReflectionClass $componentClass): void
    {
        $this->componentClass = $componentClass;
    }
}
