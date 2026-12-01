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

namespace kuiper\db\tests\attribute;

use kuiper\db\attribute\Attribute;
use kuiper\db\attribute\Column;
use kuiper\db\attribute\Convert;
use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\Enumerated;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\Repository;
use kuiper\db\attribute\ShardKey;
use kuiper\db\attribute\Table;
use kuiper\db\attribute\Transient;
use kuiper\db\attribute\UpdateTimestamp;
use PHPUnit\Framework\TestCase;

/**
 * 实体属性（Attribute）的元数据契约.
 *
 * 每个属性类的 #[Attribute] Target 决定它能否标注在实体类/属性上，
 * 参数封装类的 getter 是 MetaModelFactory 解析实体元数据的依据.
 */
class DbAttributesTest extends TestCase
{
    private const CLASS_TARGETED = [Entity::class, Table::class, Embeddable::class, Repository::class];

    private const PROPERTY_TARGETED = [
        Column::class, Convert::class, CreationTimestamp::class, UpdateTimestamp::class,
        Enumerated::class, GeneratedValue::class, Id::class, NaturalId::class,
        ShardKey::class, Transient::class,
    ];

    private const ALL_ATTRIBUTES = [
        Entity::class, Table::class, Embeddable::class, Repository::class,
        Column::class, Convert::class, CreationTimestamp::class, UpdateTimestamp::class,
        Enumerated::class, GeneratedValue::class, Id::class, NaturalId::class,
        ShardKey::class, Transient::class,
    ];

    public function testClassAttributesTargetClassesOnly(): void
    {
        foreach (self::CLASS_TARGETED as $attributeClass) {
            $this->assertSame(
                \Attribute::TARGET_CLASS,
                $this->attributeFlags($attributeClass),
                $attributeClass.' 应只允许标注在类上'
            );
        }
    }

    public function testPropertyAttributesTargetPropertiesOnly(): void
    {
        foreach (self::PROPERTY_TARGETED as $attributeClass) {
            $this->assertSame(
                \Attribute::TARGET_PROPERTY,
                $this->attributeFlags($attributeClass),
                $attributeClass.' 应只允许标注在属性上'
            );
        }
    }

    public function testAllAttributesImplementTheMarkerInterface(): void
    {
        foreach (self::ALL_ATTRIBUTES as $attributeClass) {
            if (Repository::class === $attributeClass) {
                // Repository 继承 di 的 Service（走组件扫描），不实现 db 的标记接口
                $this->assertTrue(is_a($attributeClass, \kuiper\di\attribute\Service::class, true));
                continue;
            }
            $this->assertTrue(
                is_a($attributeClass, Attribute::class, true),
                $attributeClass.' 应实现 kuiper\db\attribute\Attribute'
            );
        }
    }

    public function testEntityAndMarkerAttributesTakeNoArguments(): void
    {
        foreach ([Entity::class, Embeddable::class, Id::class, ShardKey::class, Transient::class,
            CreationTimestamp::class, UpdateTimestamp::class, ] as $attributeClass) {
            $constructor = (new \ReflectionClass($attributeClass))->getConstructor();
            // 无显式构造器（getConstructor() 为 null）与零参构造器等价
            if (null !== $constructor) {
                $this->assertCount(0, $constructor->getParameters(), $attributeClass.' 不应带参数');
            }
            $this->assertInstanceOf($attributeClass, new $attributeClass());
        }
    }

    public function testColumnAndTableKeepTheirNames(): void
    {
        $this->assertSame('user_name', (new Column('user_name'))->getName());
        $this->assertSame('t_user', (new Table('t_user'))->getName());
    }

    public function testConvertKeepsItsConverterClassName(): void
    {
        $this->assertSame(\kuiper\db\converter\DateTimeConverter::class, (new Convert(\kuiper\db\converter\DateTimeConverter::class))->getConverter());
    }

    public function testGeneratedValueDefaultsToAuto(): void
    {
        $this->assertSame('AUTO', (new GeneratedValue())->getType());
    }

    public function testGeneratedValueRejectsUnsupportedStrategy(): void
    {
        // 原断言固化了「任何字符串都静默等价 AUTO」的假配置开关：拼错的
        // 'auto' 也照常工作，使用者无从得知策略未生效
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only AUTO is implemented');

        new GeneratedValue('SEQUENCE');
    }

    public function testNaturalIdNameIsOptional(): void
    {
        $this->assertNull((new NaturalId())->getName());
        $this->assertSame('username', (new NaturalId('username'))->getName());
    }

    public function testEnumeratedKeepsItsConstants(): void
    {
        // 原断言直接访问 public readonly $value；现改为 getValue()（与兄弟
        // 属性类的 private + getter 风格一致）
        $this->assertSame(Enumerated::ORDINAL, (new Enumerated())->getValue());
        $this->assertSame(Enumerated::STRING, (new Enumerated(Enumerated::STRING))->getValue());
        $this->assertSame('ORDINAL', Enumerated::ORDINAL);
        $this->assertSame('STRING', Enumerated::STRING);
    }

    public function testRepositoryCarriesTheEntityClass(): void
    {
        $repository = new Repository(self::class);

        $this->assertSame(self::class, $repository->getEntityClass());
        // Repository 继承 di 的 Service：组件扫描时可作为 Bean 注册
        $this->assertInstanceOf(\kuiper\di\attribute\Service::class, $repository);
    }

    public function testAttributesCanBeReadBackFromAnnotatedEntity(): void
    {
        $reflection = new \ReflectionClass(EntityFixture::class);

        $this->assertNotNull($reflection->getAttributes(Entity::class));
        $this->assertSame(
            ['t_user'],
            array_map(static fn (\ReflectionAttribute $a) => $a->newInstance()->getName(), $reflection->getAttributes(Table::class))
        );

        $idProperty = $reflection->getProperty('id');
        $this->assertNotNull($idProperty->getAttributes(Id::class));
        $this->assertSame(
            ['AUTO'],
            array_map(static fn (\ReflectionAttribute $a) => $a->newInstance()->getType(), $idProperty->getAttributes(GeneratedValue::class))
        );

        $nameProperty = $reflection->getProperty('username');
        $this->assertSame(
            ['username'],
            array_map(static fn (\ReflectionAttribute $a) => $a->newInstance()->getName(), $nameProperty->getAttributes(Column::class))
        );
        $this->assertNotNull($nameProperty->getAttributes(NaturalId::class));

        $ignoredProperty = $reflection->getProperty('runtimeState');
        $this->assertNotNull($ignoredProperty->getAttributes(Transient::class));

        $createdAtProperty = $reflection->getProperty('createdAt');
        $this->assertNotNull($createdAtProperty->getAttributes(CreationTimestamp::class));

        $updatedAtProperty = $reflection->getProperty('updatedAt');
        $this->assertNotNull($updatedAtProperty->getAttributes(UpdateTimestamp::class));
    }

    /**
     * 属性类的 #[Attribute] Target 标志.
     */
    private function attributeFlags(string $attributeClass): int
    {
        $reflectionAttributes = (new \ReflectionClass($attributeClass))->getAttributes(\Attribute::class);
        $this->assertCount(1, $reflectionAttributes, $attributeClass.' 应声明 #[Attribute]');

        return $reflectionAttributes[0]->newInstance()->flags;
    }
}

#[Entity]
#[Table('t_user')]
class EntityFixture
{
    #[Id]
    #[GeneratedValue]
    private ?int $id = null;

    #[Column('username')]
    #[NaturalId]
    private string $username = '';

    #[Column('state')]
    private string $state = '';

    #[Transient]
    private ?string $runtimeState = null;

    #[CreationTimestamp]
    private ?\DateTimeInterface $createdAt = null;

    #[UpdateTimestamp]
    private ?\DateTimeInterface $updatedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }
}
