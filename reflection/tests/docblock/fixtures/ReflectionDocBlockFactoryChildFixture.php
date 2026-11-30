<?php

declare(strict_types=1);

namespace kuiper\reflection\docblock\fixtures;

class ReflectionDocBlockFactoryChildFixture extends ReflectionDocBlockFactoryParentFixture
{
    /**
     * @inheritdoc
     */
    public function inheritedMethod()
    {
    }
}
