<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution;

use PhpParser\NodeTraverser;
use PhpParser\Parser;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;

/**
 * Parses use statements from PHP file content.
 * Uses PHP-Parser to extract use declarations.
 */
class UseStatementParser implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private Parser $parser;

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? $this->createDefaultParser();
        $this->logger = new NullLogger();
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
            // 语法错误静默变成"无 use 语句"会让下游 FQCN 解析错到别的类，
            // 至少记录警告带出根因
            $this->logger?->warning('Failed to parse use statements, falling back to empty map', [
                'error' => $e->getMessage(),
            ]);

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
