<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\StaticClassAnalyzer;
use PHPUnit\Framework\TestCase;

class AttributeParsingTest extends TestCase
{
    private StaticClassAnalyzer $analyzer;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->analyzer = new StaticClassAnalyzer();
        $this->tempDir = sys_get_temp_dir().'/kuiper-attr-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempDir.'/*');
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tempDir);
    }

    private function createTestFile(string $name, string $code): string
    {
        $file = $this->tempDir.'/'.$name;
        file_put_contents($file, $code);

        return $file;
    }

    public function testParseSimpleAttribute(): void
    {
        $code = '<?php
        namespace App\\Models;
        #[Component]
        class User {
        }';

        $file = $this->createTestFile('User.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $this->assertTrue($classes[0]->hasAttribute('App\\Models\\Component'));
        $attrs = $classes[0]->getAttributes();
        $this->assertCount(1, $attrs);
        $this->assertEquals('App\\Models\\Component', $attrs[0]->getName());
    }

    public function testParseAttributeWithScalarArgument(): void
    {
        $code = '<?php
        namespace App\\Controllers;
        #[Route("/users")]
        class UserController {
        }';

        $file = $this->createTestFile('UserController.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $attrs = $classes[0]->getAttributes();
        $this->assertCount(1, $attrs);
        $this->assertEquals('App\\Controllers\\Route', $attrs[0]->getName());
        $args = $attrs[0]->getArguments();
        $this->assertCount(1, $args);
        $this->assertEquals('scalar', $args[0]['type']);
        $this->assertEquals('/users', $args[0]['value']);
    }

    public function testParseAttributeWithNamedArgument(): void
    {
        $code = '<?php
        namespace App\\Controllers;
        #[Route(path: "/users", methods: ["GET", "POST"])]
        class UserController {
        }';

        $file = $this->createTestFile('UserController.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $attrs = $classes[0]->getAttributes();
        $args = $attrs[0]->getArguments();

        $this->assertCount(2, $args);
        $this->assertEquals('path', $args[0]['name']);
        $this->assertEquals('/users', $args[0]['value']);
        $this->assertEquals('methods', $args[1]['name']);
        $this->assertEquals(['GET', 'POST'], $args[1]['value']);
    }

    public function testParseAttributeWithArrayArgument(): void
    {
        $code = '<?php
        namespace App;
        #[Cache(tags: ["user", "profile"], ttl: 3600)]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $attrs = $classes[0]->getAttributes();
        $args = $attrs[0]->getArguments();

        $this->assertCount(2, $args);
        $this->assertEquals('tags', $args[0]['name']);
        $this->assertEquals(['user', 'profile'], $args[0]['value']);
        $this->assertEquals('ttl', $args[1]['name']);
        $this->assertEquals(3600, $args[1]['value']);
    }

    public function testParseMultipleAttributes(): void
    {
        $code = '<?php
        namespace App\\Services;
        #[Component]
        #[Scope("request")]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $attrs = $classes[0]->getAttributes();
        $this->assertCount(2, $attrs);
        $this->assertEquals('App\\Services\\Component', $attrs[0]->getName());
        $this->assertEquals('App\\Services\\Scope', $attrs[1]->getName());
    }

    public function testParseAttributeWithConstant(): void
    {
        $code = '<?php
        namespace App;
        #[Entity(true)]
        class User {
        }';

        $file = $this->createTestFile('User.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $attrs = $classes[0]->getAttributes();
        $args = $attrs[0]->getArguments();

        $this->assertCount(1, $args);
        $this->assertEquals('constant', $args[0]['type']);
        $this->assertEquals('true', $args[0]['value']);
    }

    public function testParseAttributeWithClassConstant(): void
    {
        $code = '<?php
        namespace App;
        #[Configuration(UserRepository::class)]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $attrs = $classes[0]->getAttributes();
        $args = $attrs[0]->getArguments();

        $this->assertCount(1, $args);
        $this->assertEquals('class_constant', $args[0]['type']);
        $this->assertEquals('App\\UserRepository', $args[0]['class']);
        $this->assertEquals('class', $args[0]['constant']);
    }

    public function testParseFullyQualifiedAttribute(): void
    {
        $code = '<?php
        namespace App\\Models;
        #[\\kuiper\\di\\attribute\\Component("userService")]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $attrs = $classes[0]->getAttributes();
        $this->assertCount(1, $attrs);
        $this->assertEquals('kuiper\\di\\attribute\\Component', $attrs[0]->getName());
        $args = $attrs[0]->getArguments();
        $this->assertEquals('userService', $args[0]['value']);
    }

    public function testGetAttributesWithName(): void
    {
        $code = '<?php
        namespace App\\Services;
        #[Component]
        #[Route("/users")]
        #[Cache(tags: ["user"])]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $routeAttrs = $classes[0]->getAttributes('App\\Services\\Route');
        $this->assertCount(1, $routeAttrs);
        $this->assertEquals('App\\Services\\Route', $routeAttrs[0]->getName());

        $componentAttrs = $classes[0]->getAttributes('App\\Services\\Component');
        $this->assertCount(1, $componentAttrs);

        $nonExistent = $classes[0]->getAttributes('NonExistent');
        $this->assertCount(0, $nonExistent);
    }

    public function testHasAttribute(): void
    {
        $code = '<?php
        namespace App\\Services;
        #[Component("userService")]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertTrue($classes[0]->hasAttribute('App\\Services\\Component'));
        $this->assertFalse($classes[0]->hasAttribute('NonExistent'));
    }

    public function testParseInterfaceWithAttribute(): void
    {
        $code = '<?php
        namespace App\\Contracts;
        #[Singleton]
        interface UserRepositoryInterface {
        }';

        $file = $this->createTestFile('UserRepositoryInterface.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $this->assertTrue($classes[0]->hasAttribute('App\\Contracts\\Singleton'));
    }

    public function testParseTraitWithAttribute(): void
    {
        $code = '<?php
        namespace App\\Traits;
        #[Loggable]
        trait Cacheable {
        }';

        $file = $this->createTestFile('Cacheable.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $this->assertCount(1, $classes);
        $this->assertTrue($classes[0]->hasAttribute('App\\Traits\\Loggable'));
    }

    public function testParseNestedArrayArgument(): void
    {
        $code = '<?php
        namespace App;
        #[Cache(options: ["ttl" => 3600, "tags" => ["user", "profile"]])]
        class UserService {
        }';

        $file = $this->createTestFile('UserService.php', $code);
        $classes = $this->analyzer->analyzeFile($file);

        $attrs = $classes[0]->getAttributes();
        $args = $attrs[0]->getArguments();

        $this->assertEquals('options', $args[0]['name']);
        $this->assertEquals(['ttl' => 3600, 'tags' => ['user', 'profile']], $args[0]['value']);
    }
}
