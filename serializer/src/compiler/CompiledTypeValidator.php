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

namespace kuiper\serializer\compiler;

use kuiper\reflection\ReflectionTypeInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * 编译后的类型验证器.
 *
 * 通过 TypeValidationCodeGenerator 组合的类型校验闭包进行验证并缓存，
 * 提升重复类型的校验性能。
 */
class CompiledTypeValidator implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /** @var array<string, callable> */
    private array $compiledValidators = [];

    public function __construct(
        private readonly TypeValidationCodeGenerator $generator,
    ) {
    }

    public function validate(ReflectionTypeInterface $type, mixed $value): bool
    {
        // 以类型名的 sha256 为缓存键：str_replace('\\', '_') 会让 A\B_C 与
        // A_B\C 碰撞出同一个键（UseStatementCache 的 sha256 是正确范式）
        $cacheKey = hash('sha256', $type->getName());
        $validator = $this->compiledValidators[$cacheKey] ?? null;
        if (null === $validator) {
            $validator = $this->generator->generateValidator($type);
            $this->compiledValidators[$cacheKey] = $validator;
            $this->logger?->debug('Compiled type validator', ['type' => $type->getName()]);
        }

        return $validator($value);
    }
}
