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

use kuiper\db\attribute\Convert;
use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\Table;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\converter\DateConverter;
use kuiper\db\converter\PrimitiveConverter;
use kuiper\db\Criteria;
use kuiper\db\criteria\Sort;
use kuiper\db\metadata\MetaModel;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\MetaModelInterface;
use kuiper\db\metadata\NamingStrategy;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

#[Embeddable]
class MetaModelTestAddress
{
    public string $city = '';

    public string $street = '';
}

#[Entity]
#[Table('meta_model_user')]
class MetaModelTestUser
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public int $id = 0;

    #[NaturalId('uk_code')]
    public string $code = '';

    #[NaturalId]
    public ?string $alias = null;

    #[CreationTimestamp]
    #[Convert(DateConverter::class)]
    public ?\DateTimeImmutable $createdAt = null;

    public ?MetaModelTestAddress $address = null;
}

#[Entity]
class MetaModelTestWithoutNaturalId
{
    #[Id]
    public int $id = 0;

    public string $name = '';
}

#[Entity]
#[Table('meta_model_null_default')]
class MetaModelTestNullDefaultEntity
{
    #[Id]
    public int $id = 0;

    public ?int $score = 0;
}

#[Entity]
#[Table('meta_model_explicit_primitive')]
class MetaModelTestExplicitPrimitiveEntity
{
    #[Id]
    public int $id = 0;

    #[Convert(PrimitiveConverter::class)]
    public int $count = 0;
}

#[Entity]
#[Table('meta_model_non_nullable_typed')]
class MetaModelTestNonNullableTypedEntity
{
    #[Id]
    public int $id = 0;

    // 非 nullable typed 属性：NULL 列值不允许写入（写 null 抛 TypeError）
    public int $count = 7;
}

#[Embeddable]
class MetaModelTestGeo
{
    public string $code = '';
}

#[Embeddable]
class MetaModelTestNestedAddress
{
    public string $city = '';

    public MetaModelTestGeo $geo;
}

#[Entity]
#[Table('meta_model_nested_user')]
class MetaModelTestNestedUser
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public int $id = 0;

    public MetaModelTestNestedAddress $address;
}

/**
 * 元模型：列映射、id/自然键取值、实体与列值互转以及条件翻译.
 */
class MetaModelTest extends TestCase
{
    private MetaModelInterface $metaModel;

    protected function setUp(): void
    {
        $registry = AttributeConverterRegistry::createDefault();
        $registry->register(DateConverter::class, new DateConverter(new \kuiper\db\DateTimeFactory()));

        $factory = new MetaModelFactory(
            $registry,
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $this->metaModel = $factory->create(MetaModelTestUser::class);
    }

    public function testTableAndEntityClassAreExposed(): void
    {
        $this->assertSame('meta_model_user', $this->metaModel->getTable());
        $this->assertSame(MetaModelTestUser::class, $this->metaModel->getEntityClass()->getName());
    }

    public function testColumnNamesAndColumnsAreConsistent(): void
    {
        $names = $this->metaModel->getColumnNames();
        $columns = $this->metaModel->getColumns();

        $this->assertSame($names, array_map(static function ($column): string {
            return $column->getName();
        }, $columns));
        $this->assertContains('code', $names);
        $this->assertContains('city', $names);
    }

    public function testAutoIncrementColumnIsDetected(): void
    {
        $this->assertSame('id', $this->metaModel->getAutoIncrement());
    }

    public function testCreationTimestampColumnIsDetected(): void
    {
        $this->assertSame('created_at', $this->metaModel->getCreationTimestamp());
        $this->assertNull($this->metaModel->getUpdateTimestamp());
    }

    public function testNaturalIdIndexIsRead(): void
    {
        $this->assertSame('uk_code', $this->metaModel->getNaturalIdIndex());
    }

    public function testGetIdReturnsPropertyValue(): void
    {
        $user = new MetaModelTestUser();
        $user->id = 42;

        $this->assertSame(42, $this->metaModel->getId($user));
    }

    public function testGetIdValuesReturnsColumnValues(): void
    {
        $user = new MetaModelTestUser();
        $user->id = 42;

        $this->assertSame(['id' => 42], $this->metaModel->getIdValues($user));
    }

    public function testGetNaturalIdValuesReturnsColumnValues(): void
    {
        $user = new MetaModelTestUser();
        $user->code = 'C1';
        $user->alias = 'a';

        $this->assertSame(['code' => 'C1', 'alias' => 'a'], $this->metaModel->getNaturalIdValues($user));
    }

    public function testGetUniqueKeyJoinsNaturalIdValues(): void
    {
        $user = new MetaModelTestUser();
        $user->code = 'C1';
        $user->alias = 'a';

        $this->assertSame("c1\x01a", $this->metaModel->getUniqueKey($user));
    }

    public function testGetUniqueKeyDefaultJoinerMatchesTheInterface(): void
    {
        $implementation = new \ReflectionMethod(MetaModel::class, 'getUniqueKey');
        $contract = new \ReflectionMethod(MetaModelInterface::class, 'getUniqueKey');

        $this->assertSame(
            $contract->getParameters()[1]->getDefaultValue(),
            $implementation->getParameters()[1]->getDefaultValue()
        );
        $this->assertSame("\x01", $implementation->getParameters()[1]->getDefaultValue());
    }

    public function testGetUniqueKeyKeepsCaseWhenIgnoreCaseIsDisabled(): void
    {
        $user = new MetaModelTestUser();
        $user->code = 'C1';
        $user->alias = 'a';

        $this->assertSame("C1\x01a", $this->metaModel->getUniqueKey($user, "\x01", false));
    }

    public function testGetUniqueKeyAcceptsCustomJoiner(): void
    {
        $user = new MetaModelTestUser();
        $user->code = 'C1';
        $user->alias = 'a';

        $this->assertSame('c1|a', $this->metaModel->getUniqueKey($user, '|'));
    }

    public function testNullValueInNaturalIdColumnsIsRejected(): void
    {
        $user = new MetaModelTestUser();
        $user->code = 'C1';
        $user->alias = null;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Entity contains null value in unique key columns: alias');

        $this->metaModel->getUniqueKey($user);
    }

    public function testEntityWithoutNaturalIdIsRejected(): void
    {
        $registry = AttributeConverterRegistry::createDefault();
        $factory = new MetaModelFactory($registry, new NamingStrategy(''), ReflectionDocBlockFactory::getInstance());
        $model = $factory->create(MetaModelTestWithoutNaturalId::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not have natural id');

        $model->getUniqueKey(new MetaModelTestWithoutNaturalId());
    }

    public function testForeignEntityIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected '.MetaModelTestUser::class.', got stdClass');

        $this->metaModel->getId(new \stdClass());
    }

    public function testFreezeSkipsNullColumnsByDefault(): void
    {
        $user = $this->createUser();

        $this->assertSame([
            'id' => 7,
            'code' => 'C1',
            'alias' => 'a',
            'city' => 'SH',
            'street' => 'Rd',
        ], $this->metaModel->freeze($user));
    }

    public function testFreezeKeepsNullColumnsWhenIgnoreNullIsDisabled(): void
    {
        $user = $this->createUser();

        $values = $this->metaModel->freeze($user, false);

        $this->assertArrayHasKey('created_at', $values);
        $this->assertNull($values['created_at']);
    }

    public function testThawRestoresEntityFromColumnValues(): void
    {
        $user = $this->metaModel->thaw([
            'id' => 9,
            'code' => 'C2',
            'alias' => 'b',
            'city' => 'BJ',
            'street' => 'St',
        ]);

        $this->assertSame(9, $user->id);
        $this->assertSame('C2', $user->code);
        $this->assertSame('b', $user->alias);
        $this->assertNotNull($user->address);
        $this->assertSame('BJ', $user->address->city);
        $this->assertSame('St', $user->address->street);
    }

    public function testThawWritesNullValuesIntoNullableProperties(): void
    {
        // 原实现 isset($columns[$column], $value) 把「DB 值为 NULL」与
        // 「未知列」一起吞掉：nullable 属性停留声明默认值（0）而不是 null
        $factory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $metaModel = $factory->create(MetaModelTestNullDefaultEntity::class);

        $entity = $metaModel->thaw(['id' => 1, 'score' => null]);

        $this->assertNull($entity->score);
    }

    public function testThawSkipsNullForNonNullableTypedProperty(): void
    {
        // 原实现无条件把 NULL 列值写进实体：非 nullable typed 属性（如
        // public int \$count = 7）抛 PHP 原生 TypeError，catch(\Exception)
        // 接不住。非 nullable 属性跳过赋值，保持声明默认值（旧行为）
        $factory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $metaModel = $factory->create(MetaModelTestNonNullableTypedEntity::class);

        $entity = $metaModel->thaw(['id' => 1, 'count' => null]);

        $this->assertSame(7, $entity->count);
        // 非 null 值仍正常写入
        $entity = $metaModel->thaw(['id' => 1, 'count' => 3]);
        $this->assertSame(3, $entity->count);
    }

    public function testExplicitPrimitiveConverterAnnotationIsResolved(): void
    {
        // 键空间统一前 PrimitiveConverter 只注册类型名键，
        // #[Convert(PrimitiveConverter::class)] 在 MetaModel 构建期即抛 is not registered
        $factory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $metaModel = $factory->create(MetaModelTestExplicitPrimitiveEntity::class);

        $entity = $metaModel->thaw(['id' => 2, 'count' => '5']);
        $this->assertSame(5, $entity->count);

        $columnValues = $metaModel->freeze($entity, false);
        $this->assertSame(5, $columnValues['count']);
    }

    public function testThawIgnoresUnknownColumns(): void
    {
        $user = $this->metaModel->thaw(['id' => 9, 'unknown_column' => 'x']);

        $this->assertSame(9, $user->id);
    }

    public function testThawCreatesTwoLevelEmbeddableInstances(): void
    {
        // 原缺陷：ancestors 按「最近父级优先」收集，setValue() 从根实体开始遍历时
        // 先拿内层属性访问根实体，两级内嵌的列在 thaw 时抛
        // ReflectionException: Given object is not an instance of the class this
        // property was declared in（单级内嵌不受影响）
        $factory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $metaModel = $factory->create(MetaModelTestNestedUser::class);

        $user = $metaModel->thaw(['id' => 1, 'city' => 'BJ', 'code' => 'X']);

        $this->assertSame('BJ', $user->address->city);
        $this->assertSame('X', $user->address->geo->code);
    }

    public function testUnknownColumnNameIsRejectedWithClearMessage(): void
    {
        // 原实现直接访问 \$this->columns[\$columnName]：未知列名先触发 PHP
        // Warning 再抛 "on null"，无法定位原因
        $user = new MetaModelTestUser();

        try {
            $this->metaModel->setValue($user, 'no_such_column', 1);
            $this->fail('setValue() must reject unknown column');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('no_such_column', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->metaModel->getValue($user, 'no_such_column');
    }

    public function testGetValueAndSetValueRoundTrip(): void
    {
        $user = new MetaModelTestUser();

        $this->metaModel->setValue($user, 'code', 'C3');

        $this->assertSame('C3', $this->metaModel->getValue($user, 'code'));
    }

    public function testGetPropertyResolvesNestedPath(): void
    {
        $property = $this->metaModel->getProperty('address.city');

        $this->assertNotNull($property);
        $this->assertSame('address.city', $property->getPath());
    }

    public function testGetPropertyReturnsNullForUnknownPath(): void
    {
        $this->assertNull($this->metaModel->getProperty('address.unknown'));
        $this->assertNull($this->metaModel->getProperty('unknown'));
    }

    public function testFilterCriteriaTranslatesPropertyNameToColumnName(): void
    {
        $criteria = $this->metaModel->filterCriteria(Criteria::create()->where('id', 3));

        $this->assertSame(['id = ?', 3], $criteria->getQuery());
    }

    public function testFilterCriteriaKeepsUnknownColumnUntouched(): void
    {
        $criteria = $this->metaModel->filterCriteria(Criteria::create()->where('unknown_col', 3));

        $this->assertSame(['unknown_col = ?', 3], $criteria->getQuery());
    }

    public function testFilterCriteriaAliasesSelectedColumns(): void
    {
        $criteria = $this->metaModel->filterCriteria(
            Criteria::create()->select('id')->orderBy([Sort::descend('id')])
        );

        $this->assertSame(['id'], $criteria->getColumns());
        $this->assertSame('id DESC', (string) $criteria->getOrderBy()[0]);
    }

    private function createUser(): MetaModelTestUser
    {
        $user = new MetaModelTestUser();
        $user->id = 7;
        $user->code = 'C1';
        $user->alias = 'a';
        $address = new MetaModelTestAddress();
        $address->city = 'SH';
        $address->street = 'Rd';
        $user->address = $address;

        return $user;
    }
}
