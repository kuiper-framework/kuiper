<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\resolution\UseStatementMap;
use PHPUnit\Framework\TestCase;

class UseStatementMapTest extends TestCase
{
    public function testResolveClassWithFullyQualifiedName(): void
    {
        $map = UseStatementMap::empty('App\Controllers');

        $this->assertEquals(
            'App\Models\User',
            $map->resolveClass('\\App\\Models\\User')
        );
    }

    public function testResolveClassWithSimpleAlias(): void
    {
        $map = new UseStatementMap(
            ['User' => 'App\Models\User'],
            [],
            [],
            'App\Controllers'
        );

        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
    }

    public function testResolveClassWithAliasedName(): void
    {
        $map = new UseStatementMap(
            ['UserModel' => 'App\Models\User'],
            [],
            [],
            'App\Controllers'
        );

        $this->assertEquals('App\Models\User', $map->resolveClass('UserModel'));
    }

    public function testResolveClassWithNamespacedAlias(): void
    {
        $map = new UseStatementMap(
            ['Models' => 'App\Models'],
            [],
            [],
            'App\Controllers'
        );

        $this->assertEquals('App\Models\User', $map->resolveClass('Models\\User'));
    }

    public function testResolveClassWithoutUseStatements(): void
    {
        $map = UseStatementMap::empty('App\\Models');

        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
    }

    public function testResolveClassInGlobalNamespace(): void
    {
        $map = UseStatementMap::empty('');

        $this->assertEquals('User', $map->resolveClass('User'));
    }

    public function testHasClassAlias(): void
    {
        $map = new UseStatementMap(
            ['User' => 'App\Models\User', 'Product' => 'App\Models\Product'],
            [],
            [],
            'App'
        );

        $this->assertTrue($map->hasClassAlias('User'));
        $this->assertTrue($map->hasClassAlias('Product'));
        $this->assertFalse($map->hasClassAlias('Order'));
    }

    public function testGetClassAliases(): void
    {
        $map = new UseStatementMap(
            ['User' => 'App\Models\User', 'Product' => 'App\Models\Product'],
            [],
            [],
            'App'
        );

        $aliases = $map->getClassAliases();

        $this->assertCount(2, $aliases);
        $this->assertArrayHasKey('User', $aliases);
        $this->assertArrayHasKey('Product', $aliases);
        $this->assertEquals('App\Models\User', $aliases['User']);
        $this->assertEquals('App\Models\Product', $aliases['Product']);
    }

    public function testGetNamespace(): void
    {
        $map = new UseStatementMap([], [], [], 'App\\Controllers');

        $this->assertEquals('App\\Controllers', $map->getNamespace());
    }

    public function testToArrayAndFromArray(): void
    {
        $original = new UseStatementMap(
            ['User' => 'App\Models\User'],
            ['str_contains' => 'App\\Helpers\\str_contains'],
            ['DEBUG' => 'App\\Config\\DEBUG'],
            'App\\Controllers'
        );

        $array = $original->toArray();
        $restored = UseStatementMap::fromArray($array);

        $this->assertEquals('App\Models\User', $restored->resolveClass('User'));
        $this->assertEquals('App\\Controllers', $restored->getNamespace());
    }

    public function testEmptyMap(): void
    {
        $map = UseStatementMap::empty('App\\Models');

        $this->assertEquals('App\\Models', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
        $this->assertEquals('App\\Models\\User', $map->resolveClass('User'));
    }

    public function testFromArrayWithEmptyData(): void
    {
        $map = UseStatementMap::fromArray([]);

        $this->assertEquals('', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
        $this->assertEquals('User', $map->resolveClass('User'));
    }

    public function testResolveClassWithBackslashPrefix(): void
    {
        $map = new UseStatementMap(
            ['User' => 'App\Models\User'],
            [],
            [],
            'App\Controllers'
        );

        // Test that leading backslash is removed
        $this->assertEquals('stdClass', $map->resolveClass('\\stdClass'));
        $this->assertEquals('App\\Models\\Product', $map->resolveClass('\\App\\Models\\Product'));
    }
}
