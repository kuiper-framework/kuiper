<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client;

use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactoryInterface;
use kuiper\rpc\client\RpcExecutorInterface;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

class ProxyGeneratorTest extends TestCase
{
    public function testGenerateProxyClass(): void
    {
        $factory = $this->createMock(RpcExecutorFactoryInterface::class);
        $generator = new ProxyGenerator();

        $generated = $generator->generate(TestServiceInterface::class);

        $this->assertStringEndsWith('Proxy', $generated->getClassName());
        $this->assertStringContainsString('TestServiceInterface', $generated->getClassName());
        $shortName = substr($generated->getClassName(), (int) strrpos($generated->getClassName(), '\\') + 1);
        $this->assertStringContainsString('class '.$shortName, $generated->getCode());
        $this->assertStringContainsString('TestServiceInterface', $generated->getCode());
    }

    public function testGeneratedProxyImplementsInterface(): void
    {
        $response = new RpcResponse(
            new RpcRequest(new RpcMethod(
                TestServiceInterface::class,
                new ServiceLocatorImpl('TestService', 'default', '1.0'),
                'testMethod',
                []
            )),
            ['result']
        );

        $factory = $this->createMock(RpcExecutorFactoryInterface::class);
        $factory->method('createExecutor')
            ->willReturn(new class($response) implements RpcExecutorInterface {
                public function __construct(private RpcResponseInterface $response)
                {
                }

                public function execute(): mixed
                {
                    return $this->response->getResult()[0] ?? null;
                }

                public function executeAll(): array
                {
                    return $this->response->getResult();
                }
            });

        $generator = new ProxyGenerator();
        $generated = $generator->generate(TestServiceInterface::class);

        $code = $generated->getCode();
        $shortName = substr($generated->getClassName(), (int) strrpos($generated->getClassName(), '\\') + 1);
        $this->assertStringContainsString('class '.$shortName, $code);

        // 真实加载生成代码：签名与接口不兼容会触发 PHP Fatal（不可捕获），
        // 因此 eval 成功本身就是签名兼容的证明
        $generated->eval();
        $this->assertTrue(class_exists($generated->getClassName(), false));
    }

    public function testThrowsExceptionForNonInterface(): void
    {
        $factory = $this->createMock(RpcExecutorFactoryInterface::class);
        $generator = new ProxyGenerator();

        $this->expectException(\InvalidArgumentException::class);
        $generator->generate(\stdClass::class);
    }

    public function testUnionReturnTypeIsDeclaredOnProxy(): void
    {
        // 原断言「联合返回类型不声明」固化了缺陷：省略返回类型对接口实现是放宽，
        // PHP 会判签名不兼容（Fatal），因此代理必须声明与接口一致的联合类型
        $generator = new ProxyGenerator();

        $code = $generator->generate(UnionReturnServiceInterface::class)->getCode();

        $this->assertStringContainsString(': int|string', $code);
        $this->assertStringContainsString('return $result;', $code);
    }

    public function testGeneratedSignatureCompatibleWithInterface(): void
    {
        // 三种签名兼容性缺陷的回归用例：默认值丢失 / variadic 丢失 / 联合返回类型省略
        $generated = (new ProxyGenerator())->generate(ComplexSignatureInterface::class);
        $code = $generated->getCode();

        $this->assertStringContainsString('?string $x = null', $code);
        $this->assertStringContainsString('... $parts', $code);
        $this->assertStringContainsString(': int|string', $code);

        // 生成代码真实加载；签名与接口不兼容时 eval 会触发不可捕获的 Fatal
        $generated->eval();
        $this->assertTrue(class_exists($generated->getClassName(), false));
    }

    public function testSameShortNameInterfacesGetDistinctProxyClasses(): void
    {
        // 不同命名空间的同名接口必须生成不同的代理类，
        // 否则 GeneratedClass::eval() 见 class_exists 跳过，第二个接口拿到的是实现第一个接口的代理
        eval('namespace kuiper\rpc\tests\fixtures\a; interface DemoService { public function ping(): string; }');
        eval('namespace kuiper\rpc\tests\fixtures\b; interface DemoService { public function ping(): string; }');

        $generator = new ProxyGenerator();
        $first = $generator->generate(\kuiper\rpc\tests\fixtures\a\DemoService::class);
        $second = $generator->generate(\kuiper\rpc\tests\fixtures\b\DemoService::class);

        $this->assertNotSame($first->getClassName(), $second->getClassName());
        $first->eval();
        $second->eval();
        $this->assertTrue(class_exists($first->getClassName(), false));
        $this->assertTrue(class_exists($second->getClassName(), false));
    }
}

interface TestServiceInterface
{
    public function testMethod(string $arg): string;
}

interface UnionReturnServiceInterface
{
    public function value(): int|string;
}

interface ComplexSignatureInterface
{
    public function withDefault(?string $x = null): void;

    public function variadic(string $first, string ...$parts): string;

    public function union(): int|string;
}
