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

namespace kuiper\cache\stash\driver;

use kuiper\cache\stash\DriverInterface;
use kuiper\cache\stash\KeyValidator;

abstract class AbstractDriver implements DriverInterface
{
    /**
     * Initializes the driver.
     *
     * @param array<mixed> $options
     *                              An additional array of options to pass through to setOptions()
     */
    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    /**
     * 各驱动解析自己的选项.
     *
     * 原实现在此保存 $options 供子类复用，但所有子类都完整覆写本方法、
     * 从不读取父类保存的选项，故不再保存（避免恒为 [] 的死状态）.
     *
     * @param array<mixed> $options
     */
    protected function setOptions(array $options = []): void
    {
    }

    /**
     * PSR-6 要求非法键必须抛出 InvalidArgumentException；
     * 所有驱动共用同一套规则（见 {@see KeyValidator}），
     * 避免空键被映射成同一个存储键后互相覆盖.
     *
     * @throws \kuiper\cache\stash\InvalidArgumentException 键为空或不含任何有效分段时抛出
     */
    protected function assertValidKey(string $key): void
    {
        KeyValidator::assertValid($key);
    }

    /**
     * {@see DriverInterface::delete()} 的默认实现：降级为 clear($key) 兜底.
     *
     * 精确删除是后来追加到 DriverInterface 的方法；继承本基类的自定义驱动
     * 未覆写 delete() 时，用 clear($key) 的键树语义兜底（会多删该键的子键，
     * 但不会因为抽象方法未实现而致命），存量驱动不受接口扩展影响。
     */
    public function delete(string $key): bool
    {
        $this->assertValidKey($key);

        return $this->clear($key);
    }
}
