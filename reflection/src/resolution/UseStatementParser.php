<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use PhpParser\NodeTraverser;
use PhpParser\Parser;

/**
 * Parses use statements from PHP file content.
 * Uses PHP-Parser to extract use declarations.
 */
class UseStatementParser
{
    private Parser $parser;

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? $this->createDefaultParser();
    }

    /**
     * Parses use statements from PHP code.
     *
     * @param string $code PHP file content
     *
     * @return UseStatementMap Parsed use statements
     */
    public function parse(string $code): UseStatementMap
    {
        try {
            $ast = $this->parser->parse($code);
            if (null === $ast) {
                return UseStatementMap::empty();
            }

            $visitor = new UseStatementVisitor();
            $traverser = new NodeTraverser();
            $traverser->addVisitor($visitor);
            $traverser->traverse($ast);

            return $visitor->getUseStatementMap();
        } catch (\PhpParser\Error $e) {
            // Return empty map on parse error
            return UseStatementMap::empty();
        }
    }

    /**
     * Parses use statements from a file.
     *
     * @param string $filePath Path to PHP file
     *
     * @return UseStatementMap Parsed use statements
     */
    public function parseFile(string $filePath): UseStatementMap
    {
        if (!file_exists($filePath)) {
            return UseStatementMap::empty();
        }

        $code = file_get_contents($filePath);
        if (false === $code) {
            return UseStatementMap::empty();
        }

        return $this->parse($code);
    }

    private function createDefaultParser(): Parser
    {
        $factory = new \PhpParser\ParserFactory();

        return $factory->createForVersion(\PhpParser\PhpVersion::fromComponents(8, 1));
    }
}
