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

namespace kuiper\web\logging;

interface LogFormatterInterface
{
    /**
     * @param LogContextInterface $context
     *
     * @return array        formatted message and extra info
     * @return array<mixed>
     */
    public function format(LogContextInterface $context): array;
}
