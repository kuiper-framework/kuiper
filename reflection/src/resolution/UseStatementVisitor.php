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
        $type = $node->type;

        foreach ($node->uses as $use) {
            $fqcn = $use->name->toString();

            // Handle alias: use App\Models\User as UserModel;
            $alias = $use->alias ? $use->alias->toString() : $use->name->getLast();

            // Categorize by type
            if (UseStatement::TYPE_FUNCTION === $type) {
                $this->functions[$alias] = $fqcn;
            } elseif (UseStatement::TYPE_CONSTANT === $type) {
                $this->constants[$alias] = $fqcn;
            } else {
                // TYPE_NORMAL (class, interface, trait)
                $this->classes[$alias] = $fqcn;
            }
        }
    }

    private function parseGroupUseStatement(Node\Stmt\GroupUse $node): void
    {
        // For grouped imports like: use App\Models\{User, Product}
        // $node->prefix is 'App\Models'
        // $node->uses contains the individual imports (User, Product)
        $prefix = $node->prefix->toString();
        $type = $node->type;

        foreach ($node->uses as $use) {
            // Build the full qualified name: prefix + use name
            $fqcn = $prefix.'\\'.$use->name->toString();

            // Handle alias: use App\Models\{User as UserModel}
            $alias = $use->alias ? $use->alias->toString() : $use->name->toString();

            // Categorize by type
            if (UseStatement::TYPE_FUNCTION === $type) {
                $this->functions[$alias] = $fqcn;
            } elseif (UseStatement::TYPE_CONSTANT === $type) {
                $this->constants[$alias] = $fqcn;
            } else {
                // TYPE_NORMAL (class, interface, trait)
                $this->classes[$alias] = $fqcn;
            }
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
