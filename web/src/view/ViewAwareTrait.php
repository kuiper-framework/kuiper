<?php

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
