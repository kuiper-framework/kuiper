<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\analysis\ClassNodeVisitor;
use kuiper\reflection\analysis\ClassMetadata;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;

class ClassNodeVisitorTest extends TestCase
{
    private $parser;

    protected function setUp(): void
    {
        $factory = new ParserFactory();
        $this->parser = $factory->createForVersion(PhpVersion::fromComponents(8, 1));
    }

    private function parseCode(string $code, string $fileName = ''): array
    {
        $stmts = $this->parser->parse($code);
        $traverser = new NodeTraverser();
        $visitor = new ClassNodeVisitor($fileName);
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->getClasses();
    }

    public function testExtractSimpleClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class User
{
}
PHP;

        $classes = $this->parseCode($code, '/path/to/User.php');

        $this->assertCount(1, $classes);
        $this->assertEquals('App\Models\User', $classes[0]->getClassName());
        $this->assertEquals('App\Models', $classes[0]->getNamespace());
        $this->assertEquals('/path/to/User.php', $classes[0]->getFileName());
        $this->assertEquals('class', $classes[0]->getType());
    }

    public function testExtractClassWithParent(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class Admin extends User
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals('App\Models\Admin', $classes[0]->getClassName());
        $this->assertEquals('App\Models\User', $classes[0]->getParentClass());
    }

    public function testExtractClassWithInterfaces(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class User implements Serializable, JsonSerializable
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals(['App\Models\Serializable', 'App\Models\JsonSerializable'], $classes[0]->getInterfaces());
    }

    public function testExtractInterface(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Contracts;

interface UserRepositoryInterface
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals('App\Contracts\UserRepositoryInterface', $classes[0]->getClassName());
        $this->assertEquals('interface', $classes[0]->getType());
    }

    public function testExtractTrait(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Traits;

trait Loggable
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals('App\Traits\Loggable', $classes[0]->getClassName());
        $this->assertEquals('trait', $classes[0]->getType());
    }

    public function testExtractClassWithTraits(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class User
{
    use Loggable;
    use Serializable;
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals(['App\Models\Loggable', 'App\Models\Serializable'], $classes[0]->getTraits());
    }

    public function testExtractAbstractClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

abstract class BaseModel
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertTrue($classes[0]->isAbstract());
    }

    public function testExtractFinalClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

final class Singleton
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertTrue($classes[0]->isFinal());
    }

    public function testExtractReadonlyClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

readonly class DataTransferObject
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertTrue($classes[0]->isReadonly());
    }

    public function testExtractClassInGlobalNamespace(): void
    {
        $code = <<<'PHP'
<?php

class GlobalClass
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals('GlobalClass', $classes[0]->getClassName());
        $this->assertEquals('', $classes[0]->getNamespace());
    }

    public function testExtractMultipleClassesInSameFile(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class User
{
}

class Admin extends User
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(2, $classes);
        $this->assertEquals('App\Models\User', $classes[0]->getClassName());
        $this->assertEquals('App\Models\Admin', $classes[1]->getClassName());
    }

    public function testIgnoreAnonymousClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class Factory
{
    public function create()
    {
        return new class() {
            public function test() {}
        };
    }
}
PHP;

        $classes = $this->parseCode($code);

        // Should only extract Factory, not the anonymous class
        $this->assertCount(1, $classes);
        $this->assertEquals('App\Factory', $classes[0]->getClassName());
    }

    public function testExtractFullyQualifiedParent(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class Admin extends \Global\User
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals('Global\User', $classes[0]->getParentClass());
    }

    public function testExtractFullyQualifiedInterface(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class User implements \Global\Serializable
{
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals(['Global\Serializable'], $classes[0]->getInterfaces());
    }

    public function testGetClassesReturnsEmptyArrayInitially(): void
    {
        $visitor = new ClassNodeVisitor();
        $this->assertEquals([], $visitor->getClasses());
    }

    public function testExtractClassWithFullyQualifiedTrait(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

class User
{
    use \Global\Loggable;
}
PHP;

        $classes = $this->parseCode($code);

        $this->assertCount(1, $classes);
        $this->assertEquals(['Global\Loggable'], $classes[0]->getTraits());
    }
}
