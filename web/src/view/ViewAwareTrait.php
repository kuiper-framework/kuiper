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

// @phpstan-ignore trait.unused
trait ViewAwareTrait
{
    protected ?ViewInterface $view = null;

    public function setView(ViewInterface $view): void
    {
        $this->view = $view;
    }
}
