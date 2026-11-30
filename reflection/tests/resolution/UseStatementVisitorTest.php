<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use kuiper\reflection\resolution\UseStatementMap;
use kuiper\reflection\resolution\UseStatementVisitor;
use PhpParser\Node;
use PhpParser\Node\Stmt\Namespace_ as NamespaceStatement;
use PhpParser\Node\Stmt\Use_ as UseStatement;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Name as FName;
use PhpParser\Node\Stmt\UseUse;
use PHPUnit\Framework\TestCase;

class UseStatementVisitorTest extends TestCase
{
    private UseStatementVisitor $visitor;

    protected function setUp(): void
    {
        $this->visitor = new UseStatementVisitor();
    }

    // ========== Namespace 处理测试 ==========

    public function testEnterNodeWithNamespaceDeclaration(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Models'));

        $this->visitor->enterNode($namespace);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models', $map->getNamespace());
    }

    public function testEnterNodeWithNamespaceWithoutName(): void
    {
        $namespace = new NamespaceStatement(null);

        $this->visitor->enterNode($namespace);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('', $map->getNamespace());
    }

    public function testEnterNodeUpdatesNamespaceOnMultipleCalls(): void
    {
        $namespace1 = new NamespaceStatement(new FName('App\\Models'));
        $namespace2 = new NamespaceStatement(new FName('App\\Controllers'));

        $this->visitor->enterNode($namespace1);
        $this->visitor->enterNode($namespace2);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Controllers', $map->getNamespace());
    }

    // ========== Use Statement 测试 ==========

    public function testEnterNodeWithUseStatementClass(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
    }

    public function testEnterNodeWithUseStatementFunction(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Helpers\\formatDate')),
        ], UseStatement::TYPE_FUNCTION);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        // Functions are stored but not directly accessible via public methods
        // They are included in toArray()
        $data = $map->toArray();
        $this->assertEquals('App\\Helpers\\formatDate', $data['functions']['formatDate']);
    }

    public function testEnterNodeWithUseStatementConstant(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Constants\\API_VERSION')),
        ], UseStatement::TYPE_CONSTANT);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        // Constants are stored but not directly accessible via public methods
        $data = $map->toArray();
        $this->assertEquals('App\\Constants\\API_VERSION', $data['constants']['API_VERSION']);
    }

    public function testEnterNodeWithUseStatementWithAlias(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User'), 'UserModel'),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('UserModel'));
        $this->assertFalse($map->hasClassAlias('User'));
    }

    public function testEnterNodeWithMultipleUseStatements(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
            new UseUse(new FName('App\\Models\\Product')),
            new UseUse(new FName('App\\Models\\Order')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
        $this->assertEquals('App\\Models\\Product', $map->resolveClass('Product'));
        $this->assertEquals('App\\Models\\Order', $map->resolveClass('Order'));
    }

    public function testEnterNodeWithMultipleUseStatementsOfDifferentTypes(): void
    {
        // Class use
        $classUse = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        // Function use
        $functionUse = new UseStatement([
            new UseUse(new FName('App\\Helpers\\str_format')),
        ], UseStatement::TYPE_FUNCTION);

        // Constant use
        $constantUse = new UseStatement([
            new UseUse(new FName('App\\Constants\\APP_NAME')),
        ], UseStatement::TYPE_CONSTANT);

        $this->visitor->enterNode($classUse);
        $this->visitor->enterNode($functionUse);
        $this->visitor->enterNode($constantUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));

        $data = $map->toArray();
        $this->assertEquals('App\\Helpers\\str_format', $data['functions']['str_format']);
        $this->assertEquals('App\\Constants\\APP_NAME', $data['constants']['APP_NAME']);
    }

    // ========== Group Use Statement 测试 ==========

    public function testEnterNodeWithGroupUseStatement(): void
    {
        $groupUse = new GroupUse(
            new FName('App\\Models'),
            [
                new UseUse(new FName('User')),
                new UseUse(new FName('Product')),
            ],
            UseStatement::TYPE_NORMAL
        );

        $this->visitor->enterNode($groupUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
        $this->assertEquals('App\\Models\\Product', $map->resolveClass('Product'));
    }

    public function testEnterNodeWithGroupUseWithAlias(): void
    {
        $groupUse = new GroupUse(
            new FName('App\\Models'),
            [
                new UseUse(new FName('User'), 'UserModel'),
            ],
            UseStatement::TYPE_NORMAL
        );

        $this->visitor->enterNode($groupUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('UserModel'));
    }

    public function testEnterNodeWithGroupUseWithMixedTypes(): void
    {
        $groupUse = new GroupUse(
            new FName('App\\Models'),
            [
                new UseUse(new FName('User')),
            ],
            UseStatement::TYPE_FUNCTION
        );

        $this->visitor->enterNode($groupUse);

        $map = $this->visitor->getUseStatementMap();
        // Functions are stored in the functions array
        $data = $map->toArray();
        $this->assertEquals('App\\Models\\User', $data['functions']['User']);
        $this->assertFalse($map->hasClassAlias('User'));
    }

    public function testEnterNodeWithGroupUseForConstants(): void
    {
        $groupUse = new GroupUse(
            new FName('App\\Constants'),
            [
                new UseUse(new FName('API_VERSION')),
                new UseUse(new FName('APP_NAME')),
            ],
            UseStatement::TYPE_CONSTANT
        );

        $this->visitor->enterNode($groupUse);

        $map = $this->visitor->getUseStatementMap();
        $data = $map->toArray();
        $this->assertEquals('App\\Constants\\API_VERSION', $data['constants']['API_VERSION']);
        $this->assertEquals('App\\Constants\\APP_NAME', $data['constants']['APP_NAME']);
    }

    public function testEnterNodeWithGroupUseWithMultipleItems(): void
    {
        $groupUse = new GroupUse(
            new FName('App\\Models'),
            [
                new UseUse(new FName('User')),
                new UseUse(new FName('Product')),
                new UseUse(new FName('Order'), 'OrderModel'),
            ],
            UseStatement::TYPE_NORMAL
        );

        $this->visitor->enterNode($groupUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
        $this->assertEquals('App\\Models\\Product', $map->resolveClass('Product'));
        $this->assertEquals('App\\Models\\Order', $map->resolveClass('OrderModel'));
    }

    // ========== getUseStatementMap() 测试 ==========

    public function testGetUseStatementMapReturnsCorrectMap(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Controllers'));
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($namespace);
        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        $this->assertInstanceOf(UseStatementMap::class, $map);
        $this->assertEquals('App\\Controllers', $map->getNamespace());
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
    }

    public function testGetUseStatementMapWithEmptyUseStatements(): void
    {
        $map = $this->visitor->getUseStatementMap();

        $this->assertInstanceOf(UseStatementMap::class, $map);
        $this->assertEquals('', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
    }

    public function testMultipleCallsReturnDifferentMapInstances(): void
    {
        $namespace = new NamespaceStatement(new FName('App'));
        $this->visitor->enterNode($namespace);

        $map1 = $this->visitor->getUseStatementMap();
        $map2 = $this->visitor->getUseStatementMap();

        // Each call creates a new UseStatementMap instance
        $this->assertNotSame($map1, $map2);
        // But they have the same content
        $this->assertEquals($map1->toArray(), $map2->toArray());
    }

    public function testGetUseStatementMapAccumulatesAllUses(): void
    {
        $namespace = new NamespaceStatement(new FName('App'));
        $use1 = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $use2 = new UseStatement([
            new UseUse(new FName('App\\Services\\UserService')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($namespace);
        $this->visitor->enterNode($use1);
        $this->visitor->enterNode($use2);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App', $map->getNamespace());
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
        $this->assertEquals('App\\Services\\UserService', $map->resolveClass('UserService'));
    }

    // ========== 集成测试 ==========

    public function testComplexScenarioWithMultipleNamespacesAndUses(): void
    {
        // First namespace
        $namespace1 = new NamespaceStatement(new FName('App\\Controllers'));
        $use1 = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
            new UseUse(new FName('App\\Services\\UserService')),
        ], UseStatement::TYPE_NORMAL);

        // Second namespace (updates the namespace)
        $namespace2 = new NamespaceStatement(new FName('App\\Models'));
        $use2 = new UseStatement([
            new UseUse(new FName('Illuminate\\Database\\Eloquent\\Model'), 'EloquentModel'),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($namespace1);
        $this->visitor->enterNode($use1);
        $this->visitor->enterNode($namespace2);
        $this->visitor->enterNode($use2);

        // Last namespace wins
        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Models', $map->getNamespace());
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
        $this->assertEquals('App\\Services\\UserService', $map->resolveClass('UserService'));
        $this->assertEquals('Illuminate\\Database\\Eloquent\\Model', $map->resolveClass('EloquentModel'));
    }

    public function testScenarioWithNamespaceGroupUseAndRegularUse(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Controllers'));

        $groupUse = new GroupUse(
            new FName('App\\Http'),
            [
                new UseUse(new FName('Request')),
                new UseUse(new FName('Response')),
            ],
            UseStatement::TYPE_NORMAL
        );

        $regularUse = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($namespace);
        $this->visitor->enterNode($groupUse);
        $this->visitor->enterNode($regularUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Controllers', $map->getNamespace());
        $this->assertEquals('App\\Http\\Request', $map->resolveClass('Request'));
        $this->assertEquals('App\\Http\\Response', $map->resolveClass('Response'));
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
    }

    public function testScenarioWithFunctionsConstantsAndClasses(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Utils'));

        $classUse = new UseStatement([
            new UseUse(new FName('App\\Models\\Model')),
        ], UseStatement::TYPE_NORMAL);

        $functionUse = new UseStatement([
            new UseUse(new FName('App\\Helpers\\format_date')),
        ], UseStatement::TYPE_FUNCTION);

        $constantUse = new UseStatement([
            new UseUse(new FName('App\\Config\\MAX_ITEMS')),
        ], UseStatement::TYPE_CONSTANT);

        $this->visitor->enterNode($namespace);
        $this->visitor->enterNode($classUse);
        $this->visitor->enterNode($functionUse);
        $this->visitor->enterNode($constantUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Utils', $map->getNamespace());
        $this->assertEquals('App\\Models\\Model', $map->resolveClass('Model'));

        $data = $map->toArray();
        $this->assertEquals('App\\Helpers\\format_date', $data['functions']['format_date']);
        $this->assertEquals('App\\Config\\MAX_ITEMS', $data['constants']['MAX_ITEMS']);
    }

    // ========== 边界条件测试 ==========

    public function testEnterNodeWithNonRelevantNodeType(): void
    {
        // enterNode should handle non-relevant node types gracefully
        $randomNode = $this->createMock(Node::class);

        $result = $this->visitor->enterNode($randomNode);

        // Should return null (no action)
        $this->assertNull($result);

        // Map should still be empty
        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
    }

    public function testEnterNodeIgnoresNonNamespaceNode(): void
    {
        $classNode = $this->createMock(Node::class);

        $this->visitor->enterNode($classNode);

        // Namespace should remain empty
        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('', $map->getNamespace());
    }

    public function testUseStatementWithLeadingBackslash(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('\\App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        // The leading backslash is preserved in storage
        $data = $map->toArray();
        $this->assertEquals('\\App\\Models\\User', $data['classes']['User']);
    }

    public function testGroupUseWithNestedNamespace(): void
    {
        $groupUse = new GroupUse(
            new FName('App\\Domain\\Models'),
            [
                new UseUse(new FName('User')),
                new UseUse(new FName('Profile')),
            ],
            UseStatement::TYPE_NORMAL
        );

        $this->visitor->enterNode($groupUse);

        $map = $this->visitor->getUseStatementMap();
        $this->assertEquals('App\\Domain\\Models\\User', $map->resolveClass('User'));
        $this->assertEquals('App\\Domain\\Models\\Profile', $map->resolveClass('Profile'));
    }

    public function testAliasOverridesPreviousImport(): void
    {
        $use1 = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $use2 = new UseStatement([
            new UseUse(new FName('App\\Entities\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use1);
        $this->visitor->enterNode($use2);

        $map = $this->visitor->getUseStatementMap();
        // Later import should override earlier one
        $this->assertEquals('App\\Entities\\User', $map->resolveClass('User'));
    }

    // ========== resolveClass 测试 ==========

    public function testResolveClassWithFullyQualifiedName(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        // Fully qualified names should have leading backslash removed
        $this->assertEquals('GlobalClass', $map->resolveClass('\\GlobalClass'));
    }

    public function testResolveClassWithNamespaceFallback(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Controllers'));
        $this->visitor->enterNode($namespace);

        $map = $this->visitor->getUseStatementMap();
        // Unknown class should get namespace prepended
        $this->assertEquals('App\\Controllers\\UnknownClass', $map->resolveClass('UnknownClass'));
    }

    public function testResolveClassWithoutFallback(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Controllers'));
        $this->visitor->enterNode($namespace);

        $map = $this->visitor->getUseStatementMap();
        // Without fallback, unknown class is returned as-is
        $this->assertEquals('UnknownClass', $map->resolveClassWithoutFallback('UnknownClass'));
    }

    public function testHasClassAlias(): void
    {
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
            new UseUse(new FName('App\\Models\\Product'), 'Item'),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        $this->assertTrue($map->hasClassAlias('User'));
        $this->assertTrue($map->hasClassAlias('Item'));
        $this->assertFalse($map->hasClassAlias('NonExistent'));
    }

    // ========== toArray 和 fromArray 测试 ==========

    public function testToArray(): void
    {
        $namespace = new NamespaceStatement(new FName('App\\Test'));
        $use = new UseStatement([
            new UseUse(new FName('App\\Models\\User')),
        ], UseStatement::TYPE_NORMAL);

        $this->visitor->enterNode($namespace);
        $this->visitor->enterNode($use);

        $map = $this->visitor->getUseStatementMap();
        $data = $map->toArray();

        $this->assertIsArray($data);
        $this->assertArrayHasKey('classes', $data);
        $this->assertArrayHasKey('functions', $data);
        $this->assertArrayHasKey('constants', $data);
        $this->assertArrayHasKey('namespace', $data);

        $this->assertEquals(['User' => 'App\\Models\\User'], $data['classes']);
        $this->assertEquals('App\\Test', $data['namespace']);
    }

    public function testFromArrayCreatesCorrectMap(): void
    {
        $data = [
            'classes' => ['User' => 'App\\Models\\User'],
            'functions' => ['format' => 'App\\Helpers\\format'],
            'constants' => ['API_KEY' => 'App\\Config\\API_KEY'],
            'namespace' => 'App\\Controllers',
        ];

        $map = UseStatementMap::fromArray($data);

        $this->assertEquals('App\\Controllers', $map->getNamespace());
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
        $this->assertTrue($map->hasClassAlias('User'));
    }

    public function testEmptyCreatesEmptyMap(): void
    {
        $map = UseStatementMap::empty('App\\Test');

        $this->assertEquals('App\\Test', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
        $this->assertEmpty($map->toArray()['classes']);
    }
}
