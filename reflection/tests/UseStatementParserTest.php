<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\resolution\UseStatementParser;
use PHPUnit\Framework\TestCase;

class UseStatementParserTest extends TestCase
{
    private UseStatementParser $parser;

    protected function setUp(): void
    {
        $this->parser = new UseStatementParser();
    }

    public function testParseSimpleUseStatement(): void
    {
        $code = '<?php
        namespace App\Controllers;
        use App\Models\User;
        class UserController {
            public function show(User $user) {}
        }';

        $map = $this->parser->parse($code);

        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
        $this->assertEquals('App\Controllers', $map->getNamespace());
    }

    public function testParseAliasedUseStatement(): void
    {
        $code = '<?php
        namespace App\Services;
        use App\Models\User as UserModel;
        class UserService {
            public function find(UserModel $user) {}
        }';

        $map = $this->parser->parse($code);

        $this->assertEquals('App\Models\User', $map->resolveClass('UserModel'));
        $this->assertTrue($map->hasClassAlias('UserModel'));
    }

    public function testParseGroupedUseStatements(): void
    {
        $code = '<?php
        namespace App;
        use App\Models\{User, Product, Order as OrderModel};

        class Shop {
            public function getUser(User $user) {}
            public function getProduct(Product $product) {}
            public function getOrder(OrderModel $order) {}
        }';

        $map = $this->parser->parse($code);

        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
        $this->assertEquals('App\Models\Product', $map->resolveClass('Product'));
        $this->assertEquals('App\Models\Order', $map->resolveClass('OrderModel'));
    }

    public function testParseFunctionUseStatements(): void
    {
        $code = '<?php
        namespace App;
        use function App\Helpers\str_contains;
        use function App\Helpers\{json_encode, json_decode};';

        $map = $this->parser->parse($code);

        // Functions are stored separately, not in class aliases
        $this->assertEquals('App', $map->getNamespace());
    }

    public function testParseMixedUseStatements(): void
    {
        $code = '<?php
        namespace App\Services;
        use App\Models\User;
        use App\Models\Product as ProductModel;
        use App\Repositories\UserRepository;
        use function App\Helpers\array_get;
        use const App\Config\DEBUG;

        class UserService {
            public function get(User $user, ProductModel $product) {}
        }';

        $map = $this->parser->parse($code);

        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
        $this->assertEquals('App\Models\Product', $map->resolveClass('ProductModel'));
        $this->assertEquals('App\Repositories\UserRepository', $map->resolveClass('UserRepository'));
    }

    public function testParseNoNamespace(): void
    {
        $code = '<?php
        use App\Models\User;
        class GlobalClass {}';

        $map = $this->parser->parse($code);

        $this->assertEquals('', $map->getNamespace());
        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
    }

    public function testParseNoUseStatements(): void
    {
        $code = '<?php
        namespace App\Models;
        class User {}';

        $map = $this->parser->parse($code);

        $this->assertEquals('App\Models', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
    }

    public function testParseFullyQualifiedName(): void
    {
        $code = '<?php
        namespace App;
        use App\Models\User;

        function test(): void {
            $user = new \App\Models\User(); // Fully qualified
        }';

        $map = $this->parser->parse($code);

        $this->assertEquals('App\Models\User', $map->resolveClass('\\App\\Models\\User'));
        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
    }

    public function testParseEmptyCode(): void
    {
        $map = $this->parser->parse('');

        $this->assertEquals('', $map->getNamespace());
        $this->assertEmpty($map->getClassAliases());
    }

    public function testParseInvalidCode(): void
    {
        $invalidCode = '<?php
        class Broken {
            // Missing closing brace
        ';

        $map = $this->parser->parse($invalidCode);

        // Should return empty map, not throw exception
        $this->assertIsObject($map);
        $this->assertEquals('', $map->getNamespace());
    }

    public function testParseMultipleNamespaces(): void
    {
        $code = '<?php
        namespace App\Models {
            use App\Libs\Helper;
            class User {}
        }

        namespace App\Controllers {
            use App\Models\User;
            class UserController {}
        }';

        $map = $this->parser->parse($code);

        // Parser should capture the last namespace
        $this->assertEquals('App\Controllers', $map->getNamespace());
        $this->assertEquals('App\Models\User', $map->resolveClass('User'));
    }
}
