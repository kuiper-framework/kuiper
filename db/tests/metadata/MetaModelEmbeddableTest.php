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

namespace kuiper\db\tests\metadata;

use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\Table;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\MetaModelInterface;
use kuiper\db\metadata\NamingStrategy;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

#[Embeddable]
class MetaModelEmbeddableTestAddress
{
    public string $city = '';

    public string $street = '';
}

#[Entity]
#[Table('meta_model_embeddable_user')]
class MetaModelEmbeddableTestUser
{
    #[Id]
    public int $id = 0;

    /**
     * 非空 typed property，未赋值时处于「未初始化」状态.
     */
    public MetaModelEmbeddableTestAddress $address;
}

/**
 * 内嵌对象的属性声明为非空 typed property 时，未初始化的属性不能直接读取，
 * thaw() 需要自动 new 出内嵌实例，freeze() 需要把未赋值的内嵌列当作 null.
 */
class MetaModelEmbeddableTest extends TestCase
{
    private MetaModelInterface $metaModel;

    protected function setUp(): void
    {
        $factory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $this->metaModel = $factory->create(MetaModelEmbeddableTestUser::class);
    }

    public function testThawCreatesEmbeddableInstanceForUninitializedProperty(): void
    {
        $user = $this->metaModel->thaw([
            'id' => 3,
            'city' => 'SH',
            'street' => 'Rd',
        ]);

        $this->assertInstanceOf(MetaModelEmbeddableTestAddress::class, $user->address);
        $this->assertSame('SH', $user->address->city);
        $this->assertSame('Rd', $user->address->street);
    }

    public function testSetValueCreatesEmbeddableInstanceWhenUninitialized(): void
    {
        $user = new MetaModelEmbeddableTestUser();

        $this->metaModel->setValue($user, 'city', 'SH');

        $this->assertInstanceOf(MetaModelEmbeddableTestAddress::class, $user->address);
        $this->assertSame('SH', $user->address->city);
    }

    public function testSetValueReusesExistingEmbeddableInstance(): void
    {
        $user = new MetaModelEmbeddableTestUser();
        $address = new MetaModelEmbeddableTestAddress();
        $address->city = 'BJ';
        $user->address = $address;

        $this->metaModel->setValue($user, 'city', 'SH');

        $this->assertSame($address, $user->address);
        $this->assertSame('SH', $address->city);
    }

    public function testFreezeTreatsUninitializedEmbeddableAsNull(): void
    {
        $user = new MetaModelEmbeddableTestUser();
        $user->id = 3;

        $values = $this->metaModel->freeze($user);

        $this->assertSame(['id' => 3], $values);
    }

    public function testFreezeWithIgnoreNullDisabledKeepsUninitializedEmbeddableAsNull(): void
    {
        $user = new MetaModelEmbeddableTestUser();
        $user->id = 3;

        $values = $this->metaModel->freeze($user, false);

        $this->assertSame(['id' => 3, 'city' => null, 'street' => null], $values);
    }

    public function testGetValueOfUninitializedPropertyIsNull(): void
    {
        $user = new MetaModelEmbeddableTestUser();

        $this->assertNull($this->metaModel->getValue($user, 'city'));
    }
}
