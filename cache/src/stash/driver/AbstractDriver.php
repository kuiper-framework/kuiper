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
     * @var array<mixed>
     */
    protected array $options = [];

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
     * @param array<mixed> $options
     */
    protected function setOptions(array $options = []): void
    {
        $this->options = $options;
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
}
