<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * self/parent 类型参数代理测试的根类.
 *
 * 独立成文件是因为子进程回归测试需要通过 autoload 加载 fixture。
 * 三级继承（Root ← Base ← 叶子 SelfTypeConnection）让声明在中间基类的
 * self/parent 方法与被代理的叶子类分离：Base::withParent(parent) 的
 * parent 指向 Root，与「按被代理类解析」（叶子类的父类 = Base）结果不同，
 * 测试因此能判别代理生成器按声明方还是被代理方解析类型。
 */
class SelfTypeConnectionRoot
{
    public function ping(): string
    {
        return 'pong';
    }
}
