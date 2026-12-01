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

use kuiper\db\attribute\Column as ColumnAttribute;
use kuiper\db\attribute\Convert;
use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\Enumerated;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\Repository;
use kuiper\db\attribute\Table;
use kuiper\db\attribute\Transient;
use kuiper\db\attribute\UpdateTimestamp;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\converter\DateConverter;
use kuiper\db\converter\DateTimeConverter;
use kuiper\db\converter\JsonConverter;
use kuiper\db\converter\PhpEnumConverter;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

enum MetaModelFactoryStatus: string
{
    case Active = 'active';
}

#[Embeddable]
class MetaModelFactoryAddress
{
    public string $city = '';

    public string $street = '';
}

#[Entity]
#[Table('user_account')]
class MetaModelFactoryUser
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public int $id = 0;

    #[NaturalId('uk_name')]
    public string $name = '';

    #[NaturalId]
    public string $tenant = '';

    #[CreationTimestamp]
    #[Convert(DateConverter::class)]
    public ?\DateTimeImmutable $createdAt = null;

    #[UpdateTimestamp]
    #[Convert(DateConverter::class)]
    public ?\DateTimeImmutable $updatedAt = null;

    #[Convert(JsonConverter::class)]
    public array $meta = [];

    #[ColumnAttribute('custom_col')]
    public string $nickName = '';

    public MetaModelFactoryStatus $status = MetaModelFactoryStatus::Active;

    public ?MetaModelFactoryAddress $address = null;

    #[Transient]
    public string $temporary = '';

    public static string $staticProperty = '';
}

#[Entity]
class MetaModelFactoryEnumeratedEntity
{
    #[Id]
    public int $id = 0;

    #[Enumerated(Enumerated::STRING)]
    public MetaModelFactoryStatus $status = MetaModelFactoryStatus::Active;
}

#[Entity]
class MetaModelFactoryWithoutId
{
    public string $name = '';
}

#[Entity]
class MetaModelFactoryNoTable
{
    #[Id]
    public int $id = 0;
}

#[Entity]
class MetaModelFactoryUnsupportedType
{
    #[Id]
    public int $id = 0;

    public object $payload;
}

#[Entity]
class MetaModelFactoryNotEmbeddable
{
    #[Id]
    public int $id = 0;

    public \stdClass $payload;
}

#[Entity]
class MetaModelFactoryMissingConverter
{
    #[Id]
    public int $id = 0;

    #[Convert('kuiper\\db\\converter\\NotRegisteredConverter')]
    public string $name = '';
}

#[Entity]
class MetaModelFactoryDateTime
{
    #[Id]
    public int $id = 0;

    #[Convert(DateTimeConverter::class)]
    public ?\DateTimeInterface $createdAt = null;
}

#[Repository(MetaModelFactoryUser::class)]
class MetaModelFactoryUserRepository
{
}

class MetaModelFactoryPlainRepository
{
}

/**
 * 元模型工厂：按属性映射生成表名/列名，跳过 transient 与静态属性，内嵌对象展开为多列.
 */
class MetaModelFactoryTest extends TestCase
{
    private MetaModelFactory $factory;

    protected function setUp(): void
    {
        $this->factory = $this->createFactory();
    }

    private function createFactory(string $prefix = ''): MetaModelFactory
    {
        $registry = AttributeConverterRegistry::createDefault();
        $registry->register(DateConverter::class, new DateConverter(new \kuiper\db\DateTimeFactory()));
        // 与 DbConfiguration::attributeConverterRegistry 保持一致的注册方式
        $registry->register(\DateTimeInterface::class, new DateTimeConverter(new \kuiper\db\DateTimeFactory()));
        $registry->register(DateTimeConverter::class, new DateTimeConverter(new \kuiper\db\DateTimeFactory()));

        return new MetaModelFactory(
            $registry,
            new NamingStrategy($prefix),
            ReflectionDocBlockFactory::getInstance()
        );
    }

    public function testTableNameUsesAnnotation(): void
    {
        $this->assertSame('user_account', $this->factory->create(MetaModelFactoryUser::class)->getTable());
    }

    public function testTableNameFallsBackToEntityShortName(): void
    {
        $this->assertSame('meta_model_factory_no_table', $this->factory->create(MetaModelFactoryNoTable::class)->getTable());
    }

    public function testTablePrefixIsApplied(): void
    {
        $factory = $this->createFactory('pre_');

        $this->assertSame('pre_user_account', $factory->create(MetaModelFactoryUser::class)->getTable());
    }

    public function testColumnNamesAreSnakeCased(): void
    {
        $columns = $this->factory->create(MetaModelFactoryUser::class)->getColumnNames();

        $this->assertContains('created_at', $columns);
        $this->assertContains('updated_at', $columns);
        $this->assertContains('custom_col', $columns);
    }

    public function testTransientPropertyIsNotMapped(): void
    {
        $columns = $this->factory->create(MetaModelFactoryUser::class)->getColumnNames();

        $this->assertNotContains('temporary', $columns);
    }

    public function testStaticPropertyIsNotMapped(): void
    {
        $columns = $this->factory->create(MetaModelFactoryUser::class)->getColumnNames();

        $this->assertNotContains('static_property', $columns);
    }

    public function testEmbeddablePropertyIsFlattenedIntoColumns(): void
    {
        $columns = $this->factory->create(MetaModelFactoryUser::class)->getColumnNames();

        $this->assertContains('city', $columns);
        $this->assertContains('street', $columns);
    }

    public function testEnumPropertyUsesEnumConverter(): void
    {
        $property = $this->factory->create(MetaModelFactoryUser::class)->getProperty('status');

        $this->assertNotNull($property);
        $this->assertInstanceOf(PhpEnumConverter::class, $property->getColumns()[0]->getConverter());
    }

    public function testEnumeratedAttributeTriggersDeprecation(): void
    {
        // #[Enumerated] 自 v0.9 起不再被读取，v0.7 用户升级后存储语义会静默改变，
        // 需要运行期提示而不是无声失效
        $factory = $this->createFactory();

        set_error_handler(static function (int $errno, string $errstr): void {
            throw new \RuntimeException($errstr);
        }, E_USER_DEPRECATED);
        try {
            $factory->create(MetaModelFactoryEnumeratedEntity::class);
            $this->fail('deprecated #[Enumerated] must trigger E_USER_DEPRECATED');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('deprecated #[Enumerated]', $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testExplicitConverterAttributeIsHonoured(): void
    {
        $property = $this->factory->create(MetaModelFactoryUser::class)->getProperty('meta');

        $this->assertNotNull($property);
        $this->assertInstanceOf(JsonConverter::class, $property->getColumns()[0]->getConverter());
    }

    public function testAutoIncrementColumnIsDetected(): void
    {
        $this->assertSame('id', $this->factory->create(MetaModelFactoryUser::class)->getAutoIncrement());
    }

    public function testNaturalIdIndexIsRead(): void
    {
        $this->assertSame('uk_name', $this->factory->create(MetaModelFactoryUser::class)->getNaturalIdIndex());
    }

    public function testTimestampColumnsAreDetected(): void
    {
        $model = $this->factory->create(MetaModelFactoryUser::class);

        $this->assertSame('created_at', $model->getCreationTimestamp());
        $this->assertSame('updated_at', $model->getUpdateTimestamp());
    }

    public function testNestedPropertyPathIsResolved(): void
    {
        $property = $this->factory->create(MetaModelFactoryUser::class)->getProperty('address.city');

        $this->assertNotNull($property);
        $this->assertSame('address.city', $property->getPath());
    }

    public function testUnknownPropertyReturnsNull(): void
    {
        $this->assertNull($this->factory->create(MetaModelFactoryUser::class)->getProperty('nope'));
    }

    public function testEntityWithoutIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not contain id');

        $this->factory->create(MetaModelFactoryWithoutId::class);
    }

    public function testUnsupportedPropertyTypeIsRejected(): void
    {
        $this->expectException(\kuiper\db\exception\MetaModelException::class);
        $this->expectExceptionMessage('Unsupported type');

        $this->factory->create(MetaModelFactoryUnsupportedType::class);
    }

    public function testClassWithoutEmbeddableAttributeIsRejected(): void
    {
        $this->expectException(\kuiper\db\exception\MetaModelException::class);
        $this->expectExceptionMessage('is not annotated with');

        $this->factory->create(MetaModelFactoryNotEmbeddable::class);
    }

    public function testUnknownConverterIsRejected(): void
    {
        $this->expectException(\kuiper\db\exception\MetaModelException::class);
        $this->expectExceptionMessage('Converter kuiper\db\converter\NotRegisteredConverter for '.MetaModelFactoryMissingConverter::class.' property name is not registered');

        $this->factory->create(MetaModelFactoryMissingConverter::class);
    }

    public function testConverterAnnotatedByClassNameIsResolved(): void
    {
        // #[Convert(DateTimeConverter::class)] 按类名查注册表，转换器需注册在自身类名下
        $property = $this->factory->create(MetaModelFactoryDateTime::class)->getProperty('createdAt');

        $this->assertNotNull($property);
        $this->assertInstanceOf(DateTimeConverter::class, $property->getColumns()[0]->getConverter());
    }

    public function testModelIsCachedPerEntityClass(): void
    {
        $first = $this->factory->create(MetaModelFactoryUser::class);
        $second = $this->factory->create(MetaModelFactoryUser::class);

        $this->assertSame($first, $second);
    }

    public function testModelCanBeCreatedFromRepository(): void
    {
        $model = $this->factory->createFromRepository(MetaModelFactoryUserRepository::class);

        $this->assertSame('user_account', $model->getTable());
        $this->assertSame(MetaModelFactoryUser::class, $model->getEntityClass()->getName());
    }

    public function testRepositoryWithoutRepositoryAttributeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('should annotation with');

        $this->factory->createFromRepository(MetaModelFactoryPlainRepository::class);
    }
}
