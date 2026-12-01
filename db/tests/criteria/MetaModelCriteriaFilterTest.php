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

namespace kuiper\db\tests\criteria;

use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\Table;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\criteria\MetaModelCriteriaFilter;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

#[Embeddable]
class MetaModelCriteriaFilterAddress
{
    public string $city = '';

    public string $street = '';
}

#[Embeddable]
class MetaModelCriteriaFilterEmpty
{
}

#[Entity]
#[Table('filter_user')]
class MetaModelCriteriaFilterUser
{
    #[Id]
    public int $id = 0;

    public ?MetaModelCriteriaFilterAddress $address = null;

    public ?MetaModelCriteriaFilterEmpty $empty = null;
}

/**
 * 依据 MetaModel 把实体属性名翻译为列名，并把内嵌对象展开为多列条件.
 */
class MetaModelCriteriaFilterTest extends TestCase
{
    private \kuiper\db\metadata\MetaModelInterface $metaModel;

    protected function setUp(): void
    {
        $factory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );
        $this->metaModel = $factory->create(MetaModelCriteriaFilterUser::class);
    }

    public function testUnknownColumnIsKeptAsIs(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);

        $clause = $filter->filter(new \kuiper\db\criteria\ExpressionClause('unknown_col', '=', 1));

        $this->assertInstanceOf(\kuiper\db\criteria\ExpressionClause::class, $clause);
        $this->assertSame('unknown_col', $clause->getColumn());
    }

    public function testSingleColumnPropertyIsRenamedToColumnName(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);

        $clause = $filter->filter(new \kuiper\db\criteria\ExpressionClause('id', '=', 3));

        $this->assertSame('id', $clause->getColumn());
        $this->assertSame(3, $clause->getValue());
    }

    public function testEmbeddablePropertyIsExpandedToMultipleColumns(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);
        $address = new MetaModelCriteriaFilterAddress();
        $address->city = 'SH';
        $address->street = 'Rd';

        $clause = $filter->filter(new \kuiper\db\criteria\ExpressionClause('address', '=', $address));

        $this->assertInstanceOf(\kuiper\db\criteria\AndClause::class, $clause);
        $this->assertSame('city', $clause->getLeft()->getColumn());
        $this->assertSame('street', $clause->getRight()->getColumn());
    }

    public function testUnsupportedOperatorOnEmbeddablePropertyIsRejected(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);
        $address = new MetaModelCriteriaFilterAddress();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only = or in can apply to');

        $filter->filter(new \kuiper\db\criteria\ExpressionClause('address', 'LIKE', '%x%'));
    }

    public function testPropertyWithoutColumnsIsRejected(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column not found');

        $filter->filter(new \kuiper\db\criteria\ExpressionClause('empty', '=', new MetaModelCriteriaFilterEmpty()));
    }

    public function testInClauseWithNonArrayValueIsRejected(): void
    {
        // 原实现把非数组值静默置空数组，生成 `id IN ()` 非法 SQL，到数据库执行期才报错
        $filter = new MetaModelCriteriaFilter($this->metaModel);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty array');

        $filter->filter(new \kuiper\db\criteria\ExpressionClause('id', 'IN', 3));
    }

    public function testInClauseWithEmptyArrayValueIsRejected(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty array');

        $filter->filter(new \kuiper\db\criteria\ExpressionClause('id', 'IN', []));
    }

    public function testInClauseOnEmbeddablePropertyWithNonArrayValueIsRejected(): void
    {
        // 多列路径原实现把非数组值置空后回退为原始子句（列名仍是属性路径），
        // 生成引用不存在列的 SQL
        $filter = new MetaModelCriteriaFilter($this->metaModel);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty array');

        $filter->filter(new \kuiper\db\criteria\ExpressionClause('address', 'IN', 3));
    }

    public function testNonExpressionClauseIsReturnedUnchanged(): void
    {
        $filter = new MetaModelCriteriaFilter($this->metaModel);
        $raw = new \kuiper\db\criteria\RawClause('NOW()', []);

        $this->assertSame($raw, $filter->filter($raw));
    }
}
