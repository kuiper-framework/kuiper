<?php

namespace kuiper\di\fixtures;

class PhpDiFoo
{
    public function __construct(private readonly PhpDiBar $bar)
    {
    }
}
