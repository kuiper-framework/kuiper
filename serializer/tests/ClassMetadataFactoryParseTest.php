<?php

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\resolution\UseStatementCache;
use kuiper\serializer\fixtures\ParsingFixture;
use PHPUnit\Framework\TestCase;

/**
 * ClassMetadata 的 getter/setter 解析规则测试（变异测试试点 #30 的幸存变异体修复）.
 *
 * Infection 显示 substr 偏移、lcfirst、正则锚点、参数个数、可见性过滤等
 * 变异全部幸存——此前的断言只数个数（assertCount(2)），不锁字段名与键集合，
 * 解析规则的任何回归都测不出来。本文件把解析契约锁成精确集合断言。
 */
class ClassMetadataFactoryParseTest extends TestCase
{
    private ClassMetadataFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new ClassMetadataFactory(
            new ReflectionDocBlockFactory(1000, new UseStatementCache())
        );
    }

    /**
     * @return array<string, string>
     */
    private function getterNames(ClassMetadata $metadata): array
    {
        $names = [];
        foreach ($metadata->getGetters() as $field) {
            $names[$field->getName()] = (string) $field->getGetter();
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private function setterNames(ClassMetadata $metadata): array
    {
        $names = [];
        foreach ($metadata->getSetters() as $field) {
            $names[$field->getName()] = (string) $field->getSetter();
        }

        return $names;
    }

    public function testGetterAndSetterNamingContract(): void
    {
        $metadata = $this->factory->create(ParsingFixture::class);

        // 方法解析：getFoo/isDone/hasMeta 按约定取字段名（substr 偏移与
        // lcfirst 必须精确）；无锚点正则不得误伤 widgetGetter
        $this->assertSame([
            'foo' => 'getFoo',
            'done' => 'isDone',
            'meta' => 'hasMeta',
            'renamedField' => 'getRenamedField',
        ], $this->getterNames($metadata));

        // setFoo/setRenamedField 注册；两参数 setCounter、非 set 前缀的
        // annotate 不得注册；renamedField 来自属性派生（无 setter 的可写属性）
        $this->assertSame([
            'foo' => 'setFoo',
            'done' => 'setDone',
            'renamedField' => 'setRenamedField',
        ], $this->setterNames($metadata));
    }

    public function testIgnoredAndNonPublicMethodsAreExcluded(): void
    {
        $metadata = $this->factory->create(ParsingFixture::class);

        $this->assertArrayNotHasKey('ignored', $this->getterNames($metadata), 'SerializeIgnore 的 getter 不得注册');
        $this->assertArrayNotHasKey('staticValue', $this->getterNames($metadata), 'static 方法不得注册');
        $this->assertArrayNotHasKey('secretMethod', $this->getterNames($metadata), 'private getter 不得注册');
        $this->assertArrayNotHasKey('counter', $this->setterNames($metadata), '多参数 setter 不得注册');
    }

    public function testSerializeNamePropagationToAccessor(): void
    {
        $metadata = $this->factory->create(ParsingFixture::class);

        // 属性上的 SerializeName 必须传播到 method 解析出的 accessor
        $getter = $metadata->getGetter('renamedField');
        $this->assertNotNull($getter);
        $this->assertSame('renamed', $getter->getSerializeName());

        $setter = $metadata->getSetter('renamedField');
        $this->assertNotNull($setter);
        $this->assertSame('renamed', $setter->getSerializeName());
    }

    public function testPropertyTypeFillsUnknownAccessorType(): void
    {
        $metadata = $this->factory->create(ParsingFixture::class);

        // getRenamedField/setRenamedField 无类型标注（unknown），
        // 必须从属性原生类型 string 回填
        $getter = $metadata->getGetter('renamedField');
        $this->assertNotNull($getter);
        $this->assertNotNull($getter->getType(), 'unknown 类型的 getter 必须从属性回填类型');
        $this->assertFalse($getter->getType()->isUnknown());

        $setter = $metadata->getSetter('renamedField');
        $this->assertNotNull($setter);
        $this->assertNotNull($setter->getType(), 'unknown 类型的 setter 必须从属性回填类型');
        $this->assertFalse($setter->getType()->isUnknown());

        // 带类型的方法保持自身类型（string）
        $fooGetter = $metadata->getGetter('foo');
        $this->assertNotNull($fooGetter);
        $this->assertNotNull($fooGetter->getType());
        $this->assertSame('string', $fooGetter->getType()->getName());
    }

    public function testExceptionMetadataExcludesTraceGetters(): void
    {
        // 异常类的 getter 白名单必须剔除 getTrace/getTraceAsString：
        // trace 数组随 RPC 报文下发既浪费又泄露服务器路径
        $metadata = $this->factory->create(\RuntimeException::class);

        $this->assertSame([
            'message' => 'getMessage',
            'code' => 'getCode',
            'file' => 'getFile',
            'line' => 'getLine',
            'previous' => 'getPrevious',
        ], $this->getterNames($metadata));
    }

    public function testStaticPropertyIsNotCollectedAsGetter(): void
    {
        // 属性派生必须跳过 static 属性
        $metadata = $this->factory->create(ParsingFixture::class);

        $this->assertArrayNotHasKey('staticProp', $this->getterNames($metadata));
    }
}
