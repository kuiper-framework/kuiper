<?php

declare(strict_types=1);

namespace kuiper\reflection\docblock\fixtures;

use DateTime as DT;
use kuiper\reflection\docblock\fixtures\ReflectionDocBlockFactoryParentFixture as ParentFixture;

/**
 * Test fixture class
 */
class ReflectionDocBlockFactoryTestFixture implements ReflectionDocBlockFactoryTestInterface
{
    private string $typedProperty;

    /**
     * @var int
     */
    private $untypedProperty;

    /**
     * @var string|null
     */
    private $nullableProperty;

    /**
     * @var string|int
     */
    private $unionTypeProperty;

    /**
     * @var self
     */
    private $selfTypeProperty;

    /**
     * @var DT
     */
    private $aliasedDateTimeProperty;

    /**
     * @var ParentFixture
     */
    private $aliasedClassProperty;

    public function typedMethod(string $param): void
    {
    }

    /**
     * @param string $stringParam
     * @param int $intParam
     * @return array
     */
    public function methodWithParameters($stringParam, $intParam)
    {
    }

    /**
     * @return array
     */
    public function methodWithReturnAnnotation(): array
    {
        return [];
    }

    /**
     * @return array
     */
    public function methodWithDocBlockReturn()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function inheritedMethod()
    {
    }

    public function interfaceMethod()
    {
    }
}
