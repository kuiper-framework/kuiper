<?php

declare(strict_types=1);

namespace kuiper\serializer;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\serializer\adapter\ValinorSerializerAdapter;
use kuiper\serializer\adapter\valinor\DateTimeTransformer;
use PHPUnit\Framework\TestCase;

/**
 * Valinor transformer 必须以实例注册：传类字符串会被登记为“属性型 transformer”，全局转换失效。
 */
class ValinorTransformerRegistrationTest extends TestCase
{
    public function testDateTimeIsNormalizedAsRfc3339WithoutMicroseconds(): void
    {
        $builder = new ContainerBuilder(new ClassLoader(), Config::create());
        $builder->addConfiguration(new SerializerConfiguration());
        $serializer = $builder->build()->get(ValinorSerializerAdapter::class);
        $this->assertInstanceOf(ValinorSerializerAdapter::class, $serializer);

        $json = $serializer->toJson(new \DateTimeImmutable('2024-01-02T03:04:05+08:00', new \DateTimeZone('+08:00')));

        $this->assertSame('"2024-01-02T03:04:05+08:00"', $json);
    }

    public function testTransformerIsInvokableObjectNotCallableClassString(): void
    {
        $this->assertTrue(is_callable(new DateTimeTransformer()));
        $this->assertFalse(is_callable(DateTimeTransformer::class));
    }
}
