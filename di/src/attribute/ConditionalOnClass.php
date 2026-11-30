<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

/**
 * 仅当指定类/接口存在时注册该 Bean 或整个配置类.
 *
 * 标在 Bean 方法上：类不存在时跳过该 Bean；
 * 标在配置类上：类不存在时跳过该配置类的全部 Bean（`getDefinitions()` 也不会执行）。
 *
 * 用于把可选依赖从 composer 的 require 移到 suggest：
 * 应用不安装对应包时，依赖该包的组件整体不装配，而不是抛出类不存在的错误。
 *
 * 多个 #[ConditionalOnClass] 之间是「与」关系；参数给数组时是「或」关系
 * （任一实现存在即可，例如 PSR-7 工厂有 slim/psr7、nyholm/psr7、laminas/diactoros 三种选择）。
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class ConditionalOnClass
{
    /**
     * @param string|string[] $className
     */
    public function __construct(public readonly string|array $className)
    {
    }

    /**
     * 条件是否满足（数组为「或」关系）.
     */
    public function matches(): bool
    {
        foreach ((array) $this->className as $className) {
            if (class_exists($className) || interface_exists($className)) {
                return true;
            }
        }

        return false;
    }
}
