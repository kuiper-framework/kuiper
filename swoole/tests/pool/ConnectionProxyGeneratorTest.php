<?php

declare(strict_types=1);

namespace kuiper\swoole\pool;

use kuiper\swoole\pool\fixtures\SelfTypeConnection;
use PHPUnit\Framework\TestCase;

/**
 * 代理类生成的代码必须能被 PHP 解析：
 * 引用参数写成 "Type &$name"，self/parent 参数类型必须解析成声明方的具体类名，
 * 返回类型里的 self/parent 同样解析成声明方的具体类名（否则运行期 TypeError），
 * static 返回类型只能保留 static 声明并由方法体转换返回值，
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
     * self 返回类型必须输出声明类的具体类名.
     *
     * 代理照抄 ": self" 会让 self 指向代理类，而方法体返回的是被代理的
     * 连接实例，运行期 TypeError："Return value must be of type Proxy,
     * Target returned"。解析成声明类 FQCN 后，返回的连接实例满足类型约束。
     */
    public function testSelfReturnTypeIsResolvedToDeclaringClassName(): void
    {
        $code = $this->generateMethod('selfReturn', SelfTypeConnection::class);

        $this->assertStringContainsString(': \kuiper\swoole\pool\fixtures\SelfTypeConnection', $code);
        $this->assertStringNotContainsString(': self', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * parent 返回类型同理，解析成声明类父类的 FQCN.
     */
    public function testParentReturnTypeIsResolvedToDeclaringClassParent(): void
    {
        $code = $this->generateMethod('parentReturn', SelfTypeConnection::class);

        $this->assertStringContainsString(': \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase', $code);
        $this->assertStringNotContainsString(': parent', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * union 里的 self 同样递归解析（与参数侧一致）.
     */
    public function testUnionReturnTypeWithSelfIsRecursivelyResolved(): void
    {
        $code = $this->generateMethod('maybeSelf', SelfTypeConnection::class);

        $this->assertStringContainsString(': \kuiper\swoole\pool\fixtures\SelfTypeConnection|string', $code);
        $this->assertStringNotContainsString('self|string', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * static 返回类型必须保留 static 声明.
     *
     * PHP 禁止子类把父类方法的 static 返回类型收窄成具体类名（父类 ": static"
     * 的子类覆盖只能声明 ": static"，声明具体类名直接编译期 fatal），所以不能
     * 像 self/parent 那样解析成 FQCN，签名保留 static，由方法体把连接实例
     * 转换成代理自身。
     */
    public function testStaticReturnTypeKeepsStaticDeclaration(): void
    {
        $code = $this->generateMethod('selfReturn', SelfTypeConnection::class);
        $staticCode = $this->generateMethod('withSelf', SelfTypeConnection::class);

        $this->assertStringContainsString(': static', $staticCode);
        $this->assertStringContainsString(
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeConnection ? $this : $__kuiperResult',
            $staticCode
        );
        // static 的取舍说明必须写进生成的代码里
        $this->assertStringContainsString('late static binding', $staticCode);
        $this->assertSame(0, $this->lint($staticCode));
        // 非 static 返回类型不生成转换逻辑
        $this->assertStringNotContainsString('instanceof', $code);
    }

    /**
     * union 里的 static 同样保留 static（PHP 8.0 起允许 static 出现在
     * union 中，且各版本反射都保留 "static" 字面量），签名保持 "static|string"，
     * 方法体里非连接实例（string）原样转发.
     */
    public function testUnionReturnTypeWithStaticKeepsStaticDeclaration(): void
    {
        $code = $this->generateMethod('maybeStatic', SelfTypeConnection::class);

        $this->assertStringContainsString(': static|string', $code);
        $this->assertStringContainsString(
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeConnection ? $this : $__kuiperResult',
            $code
        );
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * 跨 PHP 版本一致性：self/parent 的返回类型生成结果不含随版本变化的字面量.
     *
     * PHP 8.2/8.4 反射返回 "self"/"parent"，8.5.9 起编译器把它们解包成
     * 具体类名（static 除外，它始终保留 "static"）。生成器统一解析后，
     * 各版本输出一致——这里以「不含 self/parent 字面量」表达该性质
     * （本机 CI 矩阵只有 8.2 与 8.6，无法直接对比两版输出）。
     */
    public function testReturnTypeSignaturesDoNotDependOnPhpVersion(): void
    {
        foreach (['selfReturn', 'parentReturn', 'maybeSelf'] as $method) {
            $code = $this->generateMethod($method, SelfTypeConnection::class);
            // 只断言签名里的返回类型片段（方法名 selfReturn 本身含 self 子串）
            $returnType = $this->extractReturnType($code);

            $this->assertStringStartsWith('\\', $returnType, $method);
            // 大小写敏感：SelfTypeConnection 等类名不含小写的 self/parent 字面量
            $this->assertStringNotContainsString('self', $returnType, $method);
            $this->assertStringNotContainsString('parent', $returnType, $method);
        }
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

    /**
     * 回归：static 返回类型的方法必须能被加载、实例化并调用，且不抛 TypeError.
     *
     * 修复前代理方法声明 ": static"（指向代理类）却返回被代理的连接实例，
     * 调用即 TypeError："Return value must be of type Proxy, Target returned"。
     * 修复后签名保留 static，方法体把连接实例转换成代理自身。
     */
    public function testProxyWithStaticReturnTypeCanBeLoadedAndCalled(): void
    {
        $probe = <<<'PHP'
            echo '|withSelf:'.($proxy->withSelf(new $fixture()) === $proxy ? 'proxy' : 'not-proxy');
            echo '|maybeStatic:'.($proxy->maybeStatic(true) === $proxy ? 'proxy' : 'not-proxy');
            echo '|maybeStaticText:'.$proxy->maybeStatic(false);
            PHP;

        [$output, $exitCode] = $this->loadProxyInSubprocess(SelfTypeConnection::class, $probe);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('LOADED:pong', $output);
        $this->assertStringContainsString('|withSelf:proxy', $output);
        $this->assertStringContainsString('|maybeStatic:proxy', $output);
        // union 里非连接实例的值原样转发
        $this->assertStringContainsString('|maybeStaticText:text', $output);
    }

    /**
     * 回归：self / parent 返回类型的方法必须能被加载、实例化并调用.
     *
     * 修复前代理方法声明 ": self"（指向代理类）却返回连接实例，调用即
     * TypeError；修复后声明类型的 FQCN，连接实例满足约束。
     */
    public function testProxyWithSelfReturnTypeCanBeLoadedAndCalled(): void
    {
        $probe = <<<'PHP'
            echo '|selfReturn:'.get_class($proxy->selfReturn());
            echo '|parentReturn:'.get_class($proxy->parentReturn());
            echo '|maybeSelf:'.get_class($proxy->maybeSelf(true));
            echo '|maybeSelfText:'.$proxy->maybeSelf(false);
            PHP;

        [$output, $exitCode] = $this->loadProxyInSubprocess(SelfTypeConnection::class, $probe);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('LOADED:pong', $output);
        // 返回的是被代理的连接实例（不是代理类），类型满足声明的 FQCN
        $this->assertStringContainsString('|selfReturn:'.SelfTypeConnection::class, $output);
        $this->assertStringContainsString('|parentReturn:'.SelfTypeConnection::class, $output);
        $this->assertStringContainsString('|maybeSelf:'.SelfTypeConnection::class, $output);
        $this->assertStringContainsString('|maybeSelfText:text', $output);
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
     * 「反射已把 self 解析成类名」与「反射仍是 self 字面量」两条分支必须等价.
     *
     * PHP 8.5.9 起编译器把 self 解包成具体类名（8.2/8.4 反射仍返回
     * "self"）。explicitReturn 直接写死类名，等价于 8.5.9+ 反射看到的样子，
     * 两条分支生成的返回类型片段必须完全一致——这正是跨版本一致性的依据。
     */
    public function testResolvedAndUnresolvedSelfReturnTypeProduceSameSignature(): void
    {
        $selfCode = $this->generateMethod('selfReturn', SelfTypeConnection::class);
        $explicitCode = $this->generateMethod('explicitReturn', SelfTypeConnection::class);

        $this->assertSame(
            $this->extractReturnType($selfCode),
            $this->extractReturnType($explicitCode)
        );
        $this->assertSame(
            ': \kuiper\swoole\pool\fixtures\SelfTypeConnection',
            ': '.$this->extractReturnType($selfCode)
        );
    }

    /**
     * 取代理方法签名里的返回类型片段.
     */
    private function extractReturnType(string $methodCode): string
    {
        $signature = (string) strstr($methodCode, "\n", true);

        return trim((string) substr($signature, (int) strpos($signature, '):') + 2));
    }

    /**
     * 在子进程里生成代理、加载并实际调用一次.
     *
     * 编译期 fatal（如 self 参数类型不兼容）会直接终止当前进程，
     * PHPUnit 里无法捕获，所以放进独立 PHP 进程执行；
     * exit 0 表示代理类成功加载、实例化且方法调用返回正常。
     *
     * $probe 是追加到子进程里的探测语句（可直接使用 $proxy / $fixture 变量），
     * 用于断言返回类型转换后的实际返回值。
     *
     * @return array{0: string, 1: int} 子进程输出与退出码
     */
    private function loadProxyInSubprocess(string $fixtureClass, string $probe = ''): array
    {
        $cacheDir = sys_get_temp_dir().'/kuiper-proxy-self-test-'.bin2hex(random_bytes(6));
        $script = sys_get_temp_dir().'/kuiper-proxy-self-test-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];

            use kuiper\swoole\pool\ConnectionProxyGenerator;
            use kuiper\swoole\pool\PoolInterface;

            $fixture = $argv[3];
            $generator = new ConnectionProxyGenerator($argv[2]);
            $proxyClass = $generator->generateProxyClass($fixture);
            $pool = new class($fixture) implements PoolInterface {
                public function __construct(private string $fixture)
                {
                }

                public function take(): mixed
                {
                    return new $this->fixture();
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
        if ('' !== $probe) {
            file_put_contents($script, "\n".$probe, \FILE_APPEND);
        }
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
