<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\reflection\parser;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\CompositeType;
use kuiper\reflection\type\MapType;
use kuiper\reflection\type\MixedType;
use kuiper\reflection\type\ObjectShapeType;
use kuiper\reflection\type\ShapedArrayType;
use kuiper\reflection\TypeParserInterface;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class PhpstanTypeParser implements TypeParserInterface
{
    private Lexer $typeLexer;
    private TypeParser $typeParser;
    private SimpleTypeParser $simpleTypeParser;
    private LoggerInterface $logger;
    private bool $fallbackToSimpleParser;

    public function __construct(?LoggerInterface $logger = null, bool $fallbackToSimpleParser = true)
    {
        // 创建默认配置用于 PHPStan 解析器
        $config = new \PHPStan\PhpDocParser\ParserConfig(
            usedAttributes: []
        );
        $this->typeLexer = new Lexer($config);
        $constExprParser = new ConstExprParser($config);
        $this->typeParser = new TypeParser($config, $constExprParser);
        $this->simpleTypeParser = new SimpleTypeParser();
        $this->logger = $logger ?? new NullLogger();
        $this->fallbackToSimpleParser = $fallbackToSimpleParser;
    }

    private function fromTypeNode(TypeNode $typeNode): ReflectionTypeInterface
    {
        if ($typeNode instanceof NullableTypeNode) {
            return $this->fromTypeNode($typeNode->type)->withAllowsNull(true);
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            return $this->simpleTypeParser->parse($typeNode->name);
        }

        if ($typeNode instanceof ArrayTypeNode) {
            return ArrayType::create($this->fromTypeNode($typeNode->type));
        }

        if (($typeNode instanceof GenericTypeNode)
            && $typeNode->type instanceof IdentifierTypeNode
            && 'array' === $typeNode->type->name) {
            $variances = array_unique($typeNode->variances);
            if (1 === count($variances) && GenericTypeNode::VARIANCE_INVARIANT === $variances[0]) {
                if (1 === count($typeNode->genericTypes)) {
                    return ArrayType::create($this->fromTypeNode($typeNode->genericTypes[0]));
                }

                if (2 === count($typeNode->genericTypes)) {
                    return new MapType(
                        $this->fromTypeNode($typeNode->genericTypes[0]),
                        $this->fromTypeNode($typeNode->genericTypes[1])
                    );
                }
            }
        }

        if ($typeNode instanceof UnionTypeNode) {
            $types = [];
            foreach ($typeNode->types as $type) {
                $types[] = $this->fromTypeNode($type);
            }

            return CompositeType::create($types);
        }

        if ($typeNode instanceof ArrayShapeNode) {
            return $this->parseArrayShape($typeNode);
        }

        if ($typeNode instanceof ObjectShapeNode) {
            return $this->parseObjectShape($typeNode);
        }

        return new MixedType();
    }

    public function parse(string $typeString): ReflectionTypeInterface
    {
        try {
            $tokens = new TokenIterator($this->typeLexer->tokenize($typeString));
            $typeNode = $this->typeParser->parse($tokens);

            return $this->fromTypeNode($typeNode);
        } catch (\PHPStan\PhpDocParser\Parser\ParserException $e) {
            // Catch only parser-specific exceptions
            $this->logger->debug('PHPStan type parser failed, falling back to simple parser', [
                'type' => $typeString,
                'error' => $e->getMessage(),
            ]);

            if (!$this->fallbackToSimpleParser) {
                throw new \RuntimeException(sprintf('Failed to parse type "%s": %s', $typeString, $e->getMessage()), 0, $e);
            }

            return $this->simpleTypeParser->parse($typeString);
        } catch (\Throwable $e) {
            // Log but don't hide serious errors (memory issues, system errors, etc.)
            $this->logger->error('Unexpected error in type parser', [
                'type' => $typeString,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * 解析 ArrayShapeNode.
     */
    private function parseArrayShape(ArrayShapeNode $node): ReflectionTypeInterface
    {
        $fields = [];
        $optionalFields = [];

        foreach ($node->items as $item) {
            $keyName = null;
            if (null !== $item->keyName) {
                $keyName = $this->parseKeyName($item->keyName);
            }

            $valueType = $this->fromTypeNode($item->valueType);

            // 对于列表类型（list），使用整数索引
            if (null === $keyName) {
                $keyName = count($fields);
            }

            $fields[$keyName] = $valueType;
            $optionalFields[$keyName] = $item->optional;
        }

        $type = new ShapedArrayType(
            $fields,
            $optionalFields,
            $node->kind,
            $node->sealed
        );

        return $type;
    }

    /**
     * 解析 ObjectShapeNode.
     */
    private function parseObjectShape(ObjectShapeNode $node): ReflectionTypeInterface
    {
        $properties = [];
        $optionalProperties = [];

        foreach ($node->items as $item) {
            $keyName = (string) $item->keyName;
            $valueType = $this->fromTypeNode($item->valueType);

            $properties[$keyName] = $valueType;
            $optionalProperties[$keyName] = $item->optional;
        }

        return new ObjectShapeType($properties, $optionalProperties);
    }

    /**
     * 解析键名.
     *
     * @param mixed $keyName
     *
     * @return string
     */
    private function parseKeyName($keyName): string
    {
        if ($keyName instanceof IdentifierTypeNode) {
            return $keyName->name;
        }

        // 处理字符串和整数常量表达式
        return is_scalar($keyName) ? (string) $keyName : '';
    }
}
