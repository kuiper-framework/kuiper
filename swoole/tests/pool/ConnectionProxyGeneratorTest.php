<?php

declare(strict_types=1);

namespace kuiper\swoole\pool;

use kuiper\swoole\pool\fixtures\SelfTypeConnection;
use PHPUnit\Framework\TestCase;

/**
 * 代理类生成的代码必须能被 PHP 解析：
 * 引用参数写成 "Type &$name"，self/parent 参数类型必须解析成声明方的具体类名，
 * 闭包参数名不能与被代理方法的参数同名。
 */
class ConnectionProxyGeneratorTest extends TestCase
{
    public function testByReferenceParameterIsGeneratedCorrectly(): void
    {
        $code = $this->generateMethod('scan');

        $this->assertStringContainsString('?string &$iterator', $code);
        $this->assertStringNotContainsString('&?string', $code);
        $this->assertSame(0, $this->lint($code));
    }

    public function testParameterNamedLikeClosureParameterDoesNotBreakGeneration(): void
    {
        $code = $this->generateMethod('query');

        $this->assertStringNotContainsString('function ($conn)', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * self 类型参数必须输出声明方的具体类名。
     *
     * 代理类是源类的子类，代理方法照抄 "self $other" 会让 self 指向代理类，
     * 参数类型相对父类（self 即父类自身）被收窄，PHP 编译期直接 fatal：
     * "Declaration of Proxy::withSelf(Proxy $other): static must be compatible with
     *  ProxyTargetFixture::withSelf(ProxyTargetFixture $other): static"。
     * PHP 8.6 起反射把 self 解析成具体类名，8.2/8.4 仍返回 "self"，
     * 生成器统一输出声明类 FQCN，保证各 PHP 版本行为一致。
     */
    public function testSelfParameterTypeIsResolvedToDeclaringClassName(): void
    {
        $code = $this->generateMethod('withSelf');

        $this->assertStringContainsString('\kuiper\swoole\pool\ProxyTargetFixture $other', $code);
        $this->assertStringNotContainsString('self $other', $code);
        $this->assertStringNotContainsString('\self', $code);
        $this->assertStringNotContainsString('\static', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * parent 类型参数同理，解析成声明类父类的 FQCN.
     */
    public function testParentParameterTypeIsResolvedToDeclaringClassParent(): void
    {
        $code = $this->generateMethod('withParent', SelfTypeConnection::class);

        $this->assertStringContainsString('\kuiper\swoole\pool\fixtures\SelfTypeConnectionBase $other', $code);
        $this->assertStringNotContainsString('parent $other', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * 回归：含 self 类型参数方法的代理必须能被加载并实例化。
     *
     * self 参数类型不兼容是编译期 fatal（eval/require 无法捕获，会直接
     * 中断 PHPUnit 进程），因此在子进程里生成代理、加载并调用一次：
     * 修复前的生成器在这里会以 exit 255 失败，报 "must be compatible with"。
     */
    public function testProxyWithSelfTypedParameterCanBeLoadedAndInstantiated(): void
    {
        [$output, $exitCode] = $this->loadProxyInSubprocess(SelfTypeConnection::class);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('LOADED:pong', $output);
    }

    private function generateMethod(string $name, string $class = ProxyTargetFixture::class): string
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');
        $method = new \ReflectionMethod(ConnectionProxyGenerator::class, 'createProxyMethod');
        $method->setAccessible(true);

        return $method->invoke($generator, new \ReflectionMethod($class, $name));
    }

    public function testFinalClassIsRejectedWithClearException(): void
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('final class');
        $generator->generateProxyClass(ProxyFinalClassFixture::class);
    }

    public function testFinalPublicMethodIsRejectedWithClearException(): void
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is final');
        $generator->generateProxyClass(ProxyFinalMethodFixture::class);
    }

    public function testNeverReturnTypeDoesNotGenerateReturnStatement(): void
    {
        $code = $this->generateMethod('terminate');

        $this->assertStringContainsString(': never', $code);
        $this->assertStringNotContainsString('return', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * @requires PHP >= 8.2
     */
    public function testReadonlyClassGeneratesReadonlyProxy(): void
    {
        // readonly class 语法在 PHP 8.1 下无法解析，动态定义避免加载测试文件即失败
        eval('readonly class ProxyReadonlyFixture {
            public function __construct(public int $value) {}
            public function ping(): int { return $this->value; }
        }');

        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');
        $proxyClass = $generator->generateProxyClass('ProxyReadonlyFixture');

        $this->assertTrue((new \ReflectionClass($proxyClass))->isReadOnly());
    }

    /**
     * 用 php -l 校验生成的类片段语法（编译期错误无法用 eval 捕获）。
     */
    private function lint(string $methodCode): int
    {
        $file = sys_get_temp_dir().'/kuiper-proxy-generator-test-'.bin2hex(random_bytes(4)).'.php';
        file_put_contents($file, "<?php\nclass ProxyTargetProbe\n{\n".$methodCode."}\n");
        exec('php -l '.escapeshellarg($file).' 2>&1', $output, $exitCode);
        @unlink($file);

        return $exitCode;
    }

    /**
     * 在子进程里生成代理、加载并实际调用一次.
     *
     * 编译期 fatal（如 self 参数类型不兼容）会直接终止当前进程，
     * PHPUnit 里无法捕获，所以放进独立 PHP 进程执行；
     * exit 0 表示代理类成功加载、实例化且方法调用返回正常。
     *
     * @return array{0: string, 1: int} 子进程输出与退出码
     */
    private function loadProxyInSubprocess(string $fixtureClass): array
    {
        $cacheDir = sys_get_temp_dir().'/kuiper-proxy-self-test-'.bin2hex(random_bytes(6));
        $script = sys_get_temp_dir().'/kuiper-proxy-self-test-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];

            use kuiper\swoole\pool\ConnectionProxyGenerator;
            use kuiper\swoole\pool\PoolInterface;
            use kuiper\swoole\pool\fixtures\SelfTypeConnectionBase;

            $generator = new ConnectionProxyGenerator($argv[2]);
            $proxyClass = $generator->generateProxyClass($argv[3]);
            $pool = new class implements PoolInterface {
                public function take(): mixed
                {
                    return new SelfTypeConnectionBase();
                }

                public function release(mixed $connection): void
                {
                }

                public function discard(mixed $connection): void
                {
                }

                public function close(): void
                {
                }

                public function getName(): string
                {
                    return 'proxy-self-type-test';
                }
            };
            $proxy = new $proxyClass($pool);
            echo 'LOADED:'.$proxy->ping();
            PHP);
        exec(
            'php '.escapeshellarg($script).' '
            .escapeshellarg(dirname(__DIR__, 3).'/vendor/autoload.php').' '
            .escapeshellarg($cacheDir).' '
            .escapeshellarg($fixtureClass)
            .' 2>&1',
            $output,
            $exitCode
        );
        @unlink($script);

        return [implode("\n", $output), $exitCode];
    }
}

class ProxyTargetFixture
{
    public function scan(?string &$iterator, string $pattern = ''): array
    {
        return [];
    }

    public function query(string $sql, mixed $conn = null): mixed
    {
        return null;
    }

    public function withSelf(self $other): static
    {
        return $this;
    }

    public function terminate(): never
    {
        throw new \RuntimeException('terminate');
    }
}

final class ProxyFinalClassFixture
{
    public function ping(): void
    {
    }
}

class ProxyFinalMethodFixture
{
    final public function ping(): void
    {
    }
}
