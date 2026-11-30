<?php

declare(strict_types=1);

namespace kuiper\swoole\pool;

/**
 * Represents a dynamically generated proxy class.
 * Used by ProxyGenerator to return generated class information.
 */
class GeneratedClass
{
    public function __construct(
        private readonly string $className,
        private readonly string $code,
    ) {
    }

    /**
     * Get the fully qualified class name of the generated proxy.
     */
    public function getClassName(): string
    {
        return $this->className;
    }

    /**
     * Get the PHP source code of the generated proxy class.
     */
    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Evaluate the generated PHP code to define the proxy class.
     * Skips evaluation if the class already exists.
     */
    public function eval(): void
    {
        if (!class_exists($this->className, false)) {
            // Strip <?php opening tag since eval() cannot accept it
            $code = preg_replace('/^<\?php\s*/', '', $this->code) ?? $this->code;
            // Extract namespace from the code and wrap in curly braces for eval
            // (namespace declarations cannot be used inside eval)
            // Use \n as anchor to avoid matching "namespace" inside "declare"
            if (preg_match('/\n\s*namespace\s+([\w\\\\]+);/', $code, $matches)) {
                $namespace = ltrim($matches[1], '\\');
                $code = preg_replace('/\n\s*namespace\s+[\w\\\\]+;\s*/', "\n", $code) ?? $code;
                // Keep declare statements before namespace block
                $declare = '';
                if (preg_match('/^\s*declare\s*\([^)]+\);/', $code, $dMatch)) {
                    $declare = $dMatch[0]."\n";
                    $code = substr($code, strlen($dMatch[0]));
                }
                $code = $declare."namespace $namespace { ".trim($code).' }';
            }
            eval($code);
        }
    }
}
