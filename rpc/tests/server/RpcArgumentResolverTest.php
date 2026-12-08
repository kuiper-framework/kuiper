<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\rpc\server\RpcArgumentResolver;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\NormalizerInterface;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

class RpcArgumentResolverTest extends TestCase
{
    public function testClassNameParameterIsDenormalized(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->once())
            ->method('denormalize')
            ->with(['name' => 'demo'], $this->isInstanceOf(ReflectionTypeInterface::class))
            ->willReturn(new ResolverDemoDto('demo'));

        $resolver = new RpcArgumentResolver($normalizer, ReflectionDocBlockFactory::getInstance());

        $args = $resolver->resolve(new \ReflectionMethod(ResolverService::class, 'call'), [
            'dto' => ['name' => 'demo'],
        ]);

        $this->assertInstanceOf(ResolverDemoDto::class, $args['dto']);
    }

    public function testArrayAndScalarParametersAreUntouched(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->never())->method('denormalize');

        $resolver = new RpcArgumentResolver($normalizer, ReflectionDocBlockFactory::getInstance());
        $args = $resolver->resolve(new \ReflectionMethod(ResolverService::class, 'call'), [
            'dto' => new ResolverDemoDto('x'),
            'items' => [['name' => 'a']],
            'name' => 'demo',
        ]);

        $this->assertSame([['name' => 'a']], $args['items']);
        $this->assertSame('demo', $args['name']);
    }

    public function testArrayOfDtoParameterIsDenormalized(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->once())
            ->method('denormalize')
            ->with([['name' => 'a']], $this->isInstanceOf(ReflectionTypeInterface::class))
            ->willReturn([new ResolverDemoDto('a')]);

        $resolver = new RpcArgumentResolver($normalizer, ReflectionDocBlockFactory::getInstance());
        $args = $resolver->resolve(new \ReflectionMethod(ResolverService::class, 'callArray'), [
            'items' => [['name' => 'a']],
        ]);

        $this->assertInstanceOf(ResolverDemoDto::class, $args['items'][0]);
    }

    public function testPositionalArguments(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->once())
            ->method('denormalize')
            ->willReturn(new ResolverDemoDto('y'));

        $resolver = new RpcArgumentResolver($normalizer, ReflectionDocBlockFactory::getInstance());
        $args = $resolver->resolve(new \ReflectionMethod(ResolverService::class, 'call'), [['name' => 'y']]);

        $this->assertInstanceOf(ResolverDemoDto::class, $args[0]);
    }

    // --- enum 参数（TODO #48） ---

    public function testEnumNameIsResolvedByNamedArgument(): void
    {
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'login'), ['type' => 'Sms']);

        $this->assertSame(ResolverAuthType::Sms, $args['type']);
    }

    public function testEnumBackingValueIsResolvedByNamedArgument(): void
    {
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'login'), ['type' => 'password']);

        $this->assertSame(ResolverAuthType::Password, $args['type']);
    }

    public function testEnumArgumentsAreResolvedByPosition(): void
    {
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'login'), ['Sms', 1, 'bob']);

        $this->assertSame(ResolverAuthType::Sms, $args[0]);
        $this->assertSame(ResolverAuthScope::Read, $args[1]);
        $this->assertSame('bob', $args[2]);
    }

    public function testNullableEnumArguments(): void
    {
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'login'), ['type' => 'Password', 'scope' => null]);

        $this->assertSame(ResolverAuthType::Password, $args['type']);
        $this->assertNull($args['scope']);
    }

    public function testPureEnumIsResolvedByName(): void
    {
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'pure'), ['kind' => 'Beta']);

        $this->assertSame(ResolverPureKind::Beta, $args['kind']);
    }

    public function testDocblockTypeDoesNotBlockEnumResolution(): void
    {
        // tars-gen 生成的 servant 常把 enum 参数的 @param 写成 string：
        // 按 docblock 判断会漏还原，必须以方法签名为准
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'docblockString'), ['type' => 'Sms']);

        $this->assertSame(ResolverAuthType::Sms, $args['type']);
    }

    public function testUnknownEnumNameThrows(): void
    {
        $resolver = $this->enumResolver();

        // 非法枚举值在反序列化边界上必须报错（SerializeException 子类），
        // 服务端据此回 -32602；静默透传会让 validator 报 "string given"
        $this->expectException(SerializeException::class);

        $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'login'), ['type' => 'Nope']);
    }

    public function testEnumUnionWithScalarKeepsRawValue(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->never())->method('denormalize');

        $resolver = new RpcArgumentResolver($normalizer, ReflectionDocBlockFactory::getInstance());
        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'unionWithString'), ['type' => 'Sms']);

        $this->assertSame('Sms', $args['type']);
    }

    public function testScalarArgumentsOfEnumMethodStayUntouched(): void
    {
        $resolver = $this->enumResolver();

        $args = $resolver->resolve(new \ReflectionMethod(ResolverEnumService::class, 'login'), ['type' => 'Sms', 'name' => 'bob']);

        $this->assertSame('bob', $args['name']);
    }

    private function enumResolver(): RpcArgumentResolver
    {
        return new RpcArgumentResolver(
            new Serializer(normalizers: [\UnitEnum::class => new PhpEnumNormalizer()]),
            ReflectionDocBlockFactory::getInstance(),
        );
    }
}

class ResolverDemoDto
{
    public function __construct(public string $name)
    {
    }
}

class ResolverService
{
    public function call(ResolverDemoDto $dto, array $items = [], string $name = ''): void
    {
    }

    /**
     * @param ResolverDemoDto[] $items
     */
    public function callArray(array $items): void
    {
    }
}

enum ResolverAuthType: string
{
    case Password = 'password';
    case Sms = 'sms';
}

enum ResolverAuthScope: int
{
    case Read = 1;
    case Write = 2;
}

enum ResolverPureKind
{
    case Alpha;
    case Beta;
}

class ResolverEnumService
{
    public function login(ResolverAuthType $type, ?ResolverAuthScope $scope = null, string $name = ''): void
    {
    }

    public function pure(ResolverPureKind $kind): void
    {
    }

    /**
     * @param string $type
     */
    public function docblockString(ResolverAuthType $type): void
    {
    }

    public function unionWithString(ResolverAuthType|string $type): void
    {
    }
}
