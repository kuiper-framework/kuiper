<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * 被代理的叶子类.
 *
 * 自身不声明任何 self/parent 类型方法（全部继承自中间基类
 * SelfTypeConnectionBase）——这是判别性的关键：代理生成器若把
 * self/parent 按【被代理类】（本类）解析，生成的代理签名相对基类声明
 * 被收窄，加载代理即编译期 fatal；按【声明方】解析则得到
 * SelfTypeConnectionBase / SelfTypeConnectionRoot，加载与调用都正常。
 *
 * 代理类继承本类时：
 * - 参数照抄 "self $other" 会让 self 指向代理类，参数类型相对父类被收窄，
 *   PHP 编译期直接 fatal；
 * - 返回类型照抄 "self"/"static" 会让代理方法声明返回代理类，而方法体
 *   返回的是被代理的连接实例，运行期 TypeError。
 */
class SelfTypeConnection extends SelfTypeConnectionBase
{
}
