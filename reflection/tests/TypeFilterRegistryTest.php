<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\DefaultTypeFilterRegistry;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\TypeFilterInterface;
use kuiper\reflection\TypeFilterRegistryInterface;
use kuiper\reflection\fixtures\AlternativeFilter;
use kuiper\reflection\fixtures\CustomFilter;
use kuiper\reflection\fixtures\CustomType;
use PHPUnit\Framework\TestCase;

class TypeFilterRegistryTest extends TestCase
{
    public function testGetDefaultFilterRegistry(): void
    {
        $registry = ReflectionType::getFilterRegistry();

        $this->assertInstanceOf(DefaultTypeFilterRegistry::class, $registry);
        $this->assertInstanceOf(TypeFilterRegistryInterface::class, $registry);
    }

    public function testDefaultRegistryHasBuiltInTypes(): void
    {
        $registry = ReflectionType::getFilterRegistry();

        // 检查内置类型已注册
        $this->assertTrue($registry->has(\kuiper\reflection\type\ArrayType::class));
        $this->assertTrue($registry->has(\kuiper\reflection\type\StringType::class));
        $this->assertTrue($registry->has(\kuiper\reflection\type\IntegerType::class));
    }

    public function testCustomTypeRegistration(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        // 注册自定义类型
        $registry->register(CustomType::class, CustomFilter::class);

        // 验证注册成功
        $this->assertTrue($registry->has(CustomType::class));
        $this->assertContains(CustomType::class, $registry->getRegisteredTypes());
    }

    public function testGetCustomFilter(): void
    {
        $registry = new DefaultTypeFilterRegistry();
        $registry->register(CustomType::class, CustomFilter::class);

        $type = new CustomType();
        $filter = $registry->getFilter($type);

        $this->assertInstanceOf(CustomFilter::class, $filter);
        $this->assertTrue($filter->isValid('test'));
    }

    public function testRegisterInvalidTypeClass(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Type class "NonExistentType" does not exist');

        $registry->register('NonExistentType', CustomFilter::class);
    }

    public function testRegisterTypeNotImplementingInterface(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        $registry->register(\stdClass::class, CustomFilter::class);
    }

    public function testRegisterInvalidFilterClass(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Filter class "NonExistentFilter" does not exist');

        $registry->register(CustomType::class, 'NonExistentFilter');
    }

    public function testRegisterFilterNotImplementingInterface(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        $registry->register(CustomType::class, \stdClass::class);
    }

    public function testReflectionTypeUsesCustomRegistry(): void
    {
        // 创建自定义注册表
        $customRegistry = new DefaultTypeFilterRegistry();
        $customRegistry->register(CustomType::class, CustomFilter::class);

        // 设置自定义注册表
        ReflectionType::setFilterRegistry($customRegistry);

        // 验证类型系统使用自定义注册表
        $type = new CustomType();
        $this->assertTrue($type->isValid('test'));

        // 重置为默认注册表
        ReflectionType::setFilterRegistry(new DefaultTypeFilterRegistry());
    }

    public function testReplaceExistingRegistration(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        // 注册自定义类型
        $registry->register(CustomType::class, CustomFilter::class);

        // 替换为新的过滤器
        $registry->register(CustomType::class, AlternativeFilter::class);

        $type = new CustomType();
        $filter = $registry->getFilter($type);

        $this->assertInstanceOf(AlternativeFilter::class, $filter);
        $this->assertFalse($filter->isValid('test')); // AlternativeFilter 返回 false
    }

    public function testGetFilterForUnregisteredType(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        // 创建未注册的类型
        $type = new CustomType();

        // 应该返回 null
        $this->assertNull($registry->getFilter($type));
    }

    public function testGetRegisteredTypesIncludesCustomTypes(): void
    {
        $registry = new DefaultTypeFilterRegistry();

        $initialCount = count($registry->getRegisteredTypes());

        $registry->register(CustomType::class, CustomFilter::class);

        $this->assertCount($initialCount + 1, $registry->getRegisteredTypes());
        $this->assertContains(CustomType::class, $registry->getRegisteredTypes());
    }
}
