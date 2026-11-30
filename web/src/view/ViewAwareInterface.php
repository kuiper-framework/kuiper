<?php

declare(strict_types=1);

namespace kuiper\web\view;

interface ViewAwareInterface
{
    public function setView(ViewInterface $view): void;
}
