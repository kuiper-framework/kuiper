<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\server\RpcArgumentValidator;
use PHPUnit\Framework\TestCase;

class RpcArgumentValidatorTest extends TestCase
{
    private RpcArgumentValidator $validator;
    private ValidatorFixture $fixture;

    protected function setUp(): void
    {
        $this->validator = new RpcArgumentValidator();
        $this->fixture = new ValidatorFixture();
    }

    public function testRequiredNullableAcceptsExplicitNull(): void
    {
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'requiredNullable'), ['value' => null]);

        $this->addToAssertionCount(1);
    }

    public function testMissingRequiredParameterThrows(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('missing required parameter');
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'requiredNullable'), []);
    }

    public function testNullForNonNullableThrows(): void
    {
        $this->expectException(\TypeError::class);
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'nonNullable'), ['value' => null]);
    }

    public function testUnionTypeAcceptsEachMember(): void
    {
        $method = new \ReflectionMethod($this->fixture, 'unionType');
        $this->validator->validate($method, ['value' => 1]);
        $this->validator->validate($method, ['value' => 'a']);

        $this->expectException(\TypeError::class);
        $this->validator->validate($method, ['value' => true]);
    }

    public function testIterableAndCallableTypes(): void
    {
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'iterableType'), ['value' => [1, 2]]);
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'callableType'), ['value' => static fn () => null]);

        $this->expectException(\TypeError::class);
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'iterableType'), ['value' => 'nope']);
    }

    public function testMixedAcceptsAnything(): void
    {
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'mixedType'), ['value' => new \stdClass()]);

        $this->addToAssertionCount(1);
    }

    public function testEnumType(): void
    {
        $method = new \ReflectionMethod($this->fixture, 'enumType');
        $this->validator->validate($method, ['value' => ValidatorSuit::Hearts]);

        $this->expectException(\TypeError::class);
        $this->validator->validate($method, ['value' => 'Hearts']);
    }

    public function testVariadicParameters(): void
    {
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'variadic'), ['a', 'b']);

        $this->expectException(\TypeError::class);
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'variadic'), ['a', 1]);
    }

    public function testByReferenceParameterIsAcceptedAsOutParam(): void
    {
        // 引用参数是 TARS 的 out 参数，由服务端回填，校验器不应拒绝
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'byReference'), ['value' => 'a']);

        $this->expectNotToPerformAssertions();
    }

    public function testUnknownNamedParameterIsRejected(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Unknown named parameter');
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'nonNullable'), ['other' => 'a']);
    }

    public function testTooManyPositionalArgumentsAreRejected(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Too many arguments');
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'nonNullable'), ['a', 'b']);
    }

    public function testPositionalArguments(): void
    {
        $this->validator->validate(new \ReflectionMethod($this->fixture, 'nonNullable'), ['a']);

        $this->addToAssertionCount(1);
    }
}

class ValidatorFixture
{
    public function requiredNullable(?string $value): void
    {
    }

    public function nonNullable(string $value): void
    {
    }

    public function unionType(int|string $value): void
    {
    }

    public function iterableType(iterable $value): void
    {
    }

    public function callableType(callable $value): void
    {
    }

    public function mixedType(mixed $value): void
    {
    }

    public function enumType(ValidatorSuit $value): void
    {
    }

    public function variadic(string ...$values): void
    {
    }

    public function byReference(string &$value): void
    {
    }
}

enum ValidatorSuit
{
    case Hearts;
    case Spades;
}
