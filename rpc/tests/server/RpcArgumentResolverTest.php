<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\rpc\server\RpcArgumentResolver;
use kuiper\serializer\NormalizerInterface;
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
