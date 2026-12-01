<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use PhpParser\Node;
use PhpParser\Node\Stmt\Namespace_ as NamespaceStatement;
use PhpParser\Node\Stmt\Use_ as UseStatement;
use PhpParser\NodeVisitorAbstract;

/**
 * @internal
 */
class UseStatementVisitor extends NodeVisitorAbstract
{
    private string $namespace = '';
    /**
     * @var array<string, string>
     */
    private array $classes = [];
    /**
     * @var array<string, string>
     */
    private array $functions = [];
    /**
     * @var array<string, string>
     */
    private array $constants = [];

    public function enterNode(Node $node): ?int
    {
        // Track namespace
        if ($node instanceof NamespaceStatement) {
            $this->namespace = $node->name ? $node->name->toString() : '';

            return null;
        }

        // Parse use statements
        if ($node instanceof UseStatement) {
            $this->parseUseStatement($node);
        }

        // Parse grouped use statements: use App\Models\{User, Product};
        if ($node instanceof Node\Stmt\GroupUse) {
            $this->parseGroupUseStatement($node);
        }

        return null;
    }

    private function parseUseStatement(UseStatement $node): void
    {
        $this->addByType(UseStatementCollector::collect($node->uses), $node->type);
    }

    private function parseGroupUseStatement(Node\Stmt\GroupUse $node): void
    {
        // For grouped imports like: use App\Models\{User, Product}
        $this->addByType(
            UseStatementCollector::collect($node->uses, $node->prefix->toString()),
            $node->type
        );
    }

    /**
     * @param array<string, string> $map alias => 全限定名
     */
    private function addByType(array $map, int $type): void
    {
        if (UseStatement::TYPE_FUNCTION === $type) {
            $this->functions = array_merge($this->functions, $map);
        } elseif (UseStatement::TYPE_CONSTANT === $type) {
            $this->constants = array_merge($this->constants, $map);
        } else {
            // TYPE_NORMAL (class, interface, trait)
            $this->classes = array_merge($this->classes, $map);
        }
    }

    public function getUseStatementMap(): UseStatementMap
    {
        return new UseStatementMap(
            $this->classes,
            $this->functions,
            $this->constants,
            $this->namespace
        );
    }
}
