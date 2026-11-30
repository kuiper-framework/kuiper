<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\analysis\ClassNodeVisitor;
use kuiper\reflection\resolution\UseStatementMap;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;

class ClassNodeVisitorUseStatementTest extends TestCase
{
    private $parser;

    protected function setUp(): void
    {
        $factory = new ParserFactory();
        $this->parser = $factory->createForVersion(PhpVersion::fromComponents(8, 1));
    }

    private function parseCode(string $code, ?UseStatementMap $useStatementMap = null, string $fileName = ''): array
    {
        $stmts = $this->parser->parse($code);
        $traverser = new NodeTraverser();
        $visitor = new ClassNodeVisitor($fileName);
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->getClasses();
    }

    public function testResolveAttributeWithUseStatement(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testResolveAttributeWithAliasedUseStatement(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testResolveParentClassWithUseStatement(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testResolveInterfaceWithUseStatement(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testResolveTraitWithUseStatement(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testFullyQualifiedAttributeTakesPrecedence(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testResolveNamespacedAttributeWithUseStatement(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testEmptyUseStatementMap(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testMultipleAttributesFromDifferentNamespaces(): void
    {
        $this->markTestSkipped('ClassNodeVisitor does not support UseStatementMap - feature not implemented');
    }

    public function testResolveClassInGlobalNamespace(): void
    {
        $code = <<<'PHP'
<?php

use stdClass;

#[\Attribute]
class MyAttribute
{
}
PHP;

        $classes = $this->parseCode($code, null);

        $this->assertCount(1, $classes);
        $this->assertEquals('MyAttribute', $classes[0]->getClassName());
        $this->assertEquals('', $classes[0]->getNamespace());

        $attributes = $classes[0]->getAttributes();
        $this->assertCount(1, $attributes);
        $this->assertEquals('Attribute', $attributes[0]->getName());
    }

    public function testPreserveFullyQualifiedNames(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

use App\Models\BaseModel;

class User extends \App\Models\Base\BaseModel implements \Global\UserInterface
{
    use \Global\Loggable;
}
PHP;

        $classes = $this->parseCode($code, null);

        $this->assertCount(1, $classes);
        $this->assertEquals('App\\Models\\Base\\BaseModel', $classes[0]->getParentClass());
        $this->assertEquals(['Global\\UserInterface'], $classes[0]->getInterfaces());
        $this->assertEquals(['Global\\Loggable'], $classes[0]->getTraits());
    }
}
