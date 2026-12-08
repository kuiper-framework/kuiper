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

namespace kuiper\web\view;

/**
 * 延迟构造的视图代理.
 *
 * AbstractController 默认实现 ViewAwareInterface 后（TODO #56），容器会给
 * 所有控制器注入视图；若立即构造真实视图（如 Twig 环境），未配置模板目录的
 * API 形态应用会在控制器创建期就抛 LoaderError。LazyView 把真实视图的构造
 * 推迟到首次 render()：API 应用完全不付出视图成本，渲染应用在首次渲染时
 * 才解析（此时模板目录缺失的报错也发生在语义正确的位置）。
 *
 * @internal 由 WebConfiguration 的 BeanAware 注入装配，业务一般无需直接使用
 */
final class LazyView implements ViewInterface
{
    private ?ViewInterface $view = null;

    /**
     * @param \Closure(): ViewInterface $factory 首次渲染时调用的视图工厂
     */
    public function __construct(private readonly \Closure $factory)
    {
    }

    public function render(string $name, array $context = []): string
    {
        return $this->getView()->render($name, $context);
    }

    private function getView(): ViewInterface
    {
        return $this->view ??= ($this->factory)();
    }
}
