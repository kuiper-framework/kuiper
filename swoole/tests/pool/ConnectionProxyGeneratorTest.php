<?php

declare(strict_types=1);

namespace kuiper\swoole\pool;

use kuiper\swoole\pool\fixtures\SelfTypeConnection;
use kuiper\swoole\pool\fixtures\SelfTypeInterfaceConnection;
use kuiper\swoole\pool\fixtures\SelfTypeInterfaceConnectionImpl;
use PHPUnit\Framework\TestCase;

/**
 * 代理类生成的代码必须能被 PHP 解析：
 * 引用参数写成 "Type &$name"，self/parent 参数类型必须解析成声明方的具体类名
 * （fixture 的 self/parent 方法声明在中间基类、由被代理的叶子类继承，
 * 因此按声明方与按被代理方解析可判别），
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
     *
     * withParent 声明在中间基类 SelfTypeConnectionBase，被代理的叶子类是
     * SelfTypeConnection：按声明方解析应得到 SelfTypeConnectionRoot
     * （基类的父类），按被代理类解析则会得到 SelfTypeConnectionBase
     * （叶子的父类）——两者不同，断言因此具备判别性。
     *
     * 断言基于【完整生成流程】的代理源码（而非直接调用 createProxyMethod）：
     * 回退成「按被代理类解析」时，此用例必然失败。
     */
    public function testParentParameterTypeIsResolvedToDeclaringClassParent(): void
    {
        $code = $this->generateProxySource(SelfTypeConnection::class);

        $this->assertStringContainsString('function withParent(\kuiper\swoole\pool\fixtures\SelfTypeConnectionRoot $other)', $code);
        $this->assertStringNotContainsString('parent $other', $code);
        $this->assertSame(0, $this->lintSource($code));
    }

    /**
     * 判别性：继承而来的 self 参数必须按【声明方】（中间基类）解析.
     *
     * withSelf 声明在 SelfTypeConnectionBase，由叶子类继承：
     * - 按声明方解析 → SelfTypeConnectionBase；
     * - 按被代理类（叶子 SelfTypeConnection）解析 → SelfTypeConnection。
     *
     * 后者相对基类声明把参数类型收窄，代理类编译期即 fatal
     * （"Declaration of Proxy::withSelf(Proxy $other): static must be
     * compatible with SelfTypeConnectionBase::withSelf(
     * SelfTypeConnectionBase $other): static"），因此断言必须钉住
     * 声明方的 FQCN。
     *
     * 断言基于【完整生成流程】的代理源码（而非直接调用 createProxyMethod）：
     * 回退成「按被代理类解析」时，此用例必然失败。
     */
    public function testInheritedSelfParameterIsResolvedToDeclaringClass(): void
    {
        $code = $this->generateProxySource(SelfTypeConnection::class);

        $this->assertStringContainsString('function withSelf(\kuiper\swoole\pool\fixtures\SelfTypeConnectionBase $other)', $code);
        $this->assertStringNotContainsString('\kuiper\swoole\pool\fixtures\SelfTypeConnection $other', $code);
        $this->assertSame(0, $this->lintSource($code));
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

        $this->assertStringContainsString(': \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase', $code);
        $this->assertStringNotContainsString(': self', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * parent 返回类型同理，解析成声明类父类的 FQCN.
     */
    public function testParentReturnTypeIsResolvedToDeclaringClassParent(): void
    {
        $code = $this->generateMethod('parentReturn', SelfTypeConnection::class);

        $this->assertStringContainsString(': \kuiper\swoole\pool\fixtures\SelfTypeConnectionRoot', $code);
        $this->assertStringNotContainsString(': parent', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * union 里的 self 同样递归解析（与参数侧一致）.
     */
    public function testUnionReturnTypeWithSelfIsRecursivelyResolved(): void
    {
        $code = $this->generateMethod('maybeSelf', SelfTypeConnection::class);

        // union 成员顺序由 PHP 编译期归一化，未来 PHP 调整排序不应让断言脆断
        $this->assertSameUnionReturnType(
            ['\kuiper\swoole\pool\fixtures\SelfTypeConnectionBase', 'string'],
            $code
        );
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
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase ? $this : $__kuiperResult',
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

        // union 成员顺序由 PHP 编译期归一化，未来 PHP 调整排序不应让断言脆断
        $this->assertSameUnionReturnType(['static', 'string'], $code);
        $this->assertStringContainsString(
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase ? $this : $__kuiperResult',
            $code
        );
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * 可空 static 返回类型必须保留可空性.
     *
     * 审核 B2：可空性判断把 static 排除在 "?" 前缀之外，代理签名落盘为
     * "function maybe(): static"，源方法返回 null 时运行期 TypeError
     * （Return value must be of type Proxy, null returned）。
     */
    public function testNullableStaticReturnTypeKeepsNullability(): void
    {
        $code = $this->generateMethod('maybeNullStatic', SelfTypeConnection::class);

        $this->assertStringContainsString(': ?static', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * 落盘的代理源码里同样保留 ?static（生成 → 落盘 → 加载全流程）.
     */
    public function testGeneratedProxySourceKeepsNullableStaticReturnType(): void
    {
        $source = $this->generateProxySource(SelfTypeConnection::class);

        $this->assertStringContainsString('function maybeNullStatic(): ?static', $source);
        $this->assertSame(0, $this->lintSource($source));
    }

    /**
     * 可空 static 返回类型实际调用返回 null 时不得抛 TypeError.
     */
    public function testProxyWithNullableStaticReturnTypeReturnsNullWithoutTypeError(): void
    {
        $probe = <<<'PHP'
            echo '|maybeNullStatic:'.var_export($proxy->maybeNullStatic(), true);
            PHP;

        [$output, $exitCode] = $this->loadProxyInSubprocess(SelfTypeConnection::class, $probe);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('|maybeNullStatic:NULL', $output);
    }

    /**
     * 跨 PHP 版本一致性：self/parent 的返回类型生成结果不含随版本变化的字面量.
     *
     * PHP 8.2/8.4 反射返回 "self"/"parent"，8.6 起编译器把它们解包成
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
     *
     * fixture 的 withSelf/withParent 声明在中间基类、由叶子类继承，
     * 因此该用例同时验证「按声明方解析」：若按被代理的叶子类解析，
     * 代理的参数类型相对基类被收窄，子进程加载代理即编译期 fatal。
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
            echo '|withSelf:'.get_class($proxy->withSelf(new $fixture()));
            echo '|withParent:'.get_class($proxy->withParent(new $fixture()));
            PHP;

        [$output, $exitCode] = $this->loadProxyInSubprocess(SelfTypeConnection::class, $probe);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('LOADED:pong', $output);
        // 返回的是被代理的连接实例（不是代理类），类型满足声明的 FQCN
        $this->assertStringContainsString('|selfReturn:'.SelfTypeConnection::class, $output);
        $this->assertStringContainsString('|parentReturn:'.SelfTypeConnection::class, $output);
        $this->assertStringContainsString('|maybeSelf:'.SelfTypeConnection::class, $output);
        $this->assertStringContainsString('|maybeSelfText:text', $output);
        // 继承自中间基类的 self/parent 参数方法同样可调用：二者返回类型
        // 为 static，代理方法体把连接实例转换成代理自身（返回代理实例）
        $this->assertStringContainsString('|withSelf:KuiperGeneratedProxies\SelfTypeConnection_', $output);
        $this->assertStringContainsString('|withParent:KuiperGeneratedProxies\SelfTypeConnection_', $output);
    }

    /**
     * 可空 self 参数：?self 同样按声明方解析.
     */
    public function testNullableSelfParameterIsResolvedToDeclaringClass(): void
    {
        $code = $this->generateMethod('maybeNullSelf', SelfTypeConnection::class);

        $this->assertStringContainsString('?\kuiper\swoole\pool\fixtures\SelfTypeConnectionBase $other', $code);
        $this->assertStringNotContainsString('?self', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * union 里含 self 的参数：与返回类型一样递归解析.
     */
    public function testUnionParameterWithSelfIsRecursivelyResolved(): void
    {
        $code = $this->generateMethod('unionSelfParam', SelfTypeConnection::class);

        $this->assertSame(
            ['\kuiper\swoole\pool\fixtures\SelfTypeConnectionBase', 'string'],
            $this->extractParameterTypes($code)
        );
        $this->assertStringNotContainsString('self|string', $code);
        $this->assertSame(0, $this->lint($code));
    }

    /**
     * 接口直代：接口方法声明的 self 解析成接口自身的 FQCN.
     *
     * 代理类是接口的实现类，接口的 self 指接口本身（协变），不能解析成
     * 代理类；static 返回类型则必须保留 static 声明。
     */
    public function testInterfaceProxyResolvesSelfAndStaticReturnTypes(): void
    {
        // 接口不能实例化，子进程借出连接需要指定连接实现类
        $code = $this->generateProxySource(SelfTypeInterfaceConnection::class, SelfTypeInterfaceConnectionImpl::class);

        $this->assertStringContainsString(
            'function interfaceSelfReturn(): \kuiper\swoole\pool\fixtures\SelfTypeInterfaceConnection',
            $code
        );
        $this->assertStringContainsString('function interfaceStaticReturn(): static', $code);
        // static 返回类型的方法体把连接实例转换成代理自身
        $this->assertStringContainsString(
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeInterfaceConnection ? $this : $__kuiperResult',
            $code
        );
        // union 里的 self 同样解析成接口 FQCN（成员顺序无关）
        preg_match('/function interfaceUnionSelf\(bool \$flag\): ([^\n]+)/', $code, $members);
        $actual = array_map('trim', explode('|', $members[1] ?? ''));
        sort($actual);
        $expected = ['\kuiper\swoole\pool\fixtures\SelfTypeInterfaceConnection', 'string'];
        sort($expected);
        $this->assertSame($expected, $actual);
        $this->assertSame(0, $this->lintSource($code));
    }

    /**
     * 接口直代：代理可加载、实例化并调用（连接实例实现该接口）.
     */
    public function testInterfaceProxyCanBeLoadedAndCalled(): void
    {
        $probe = <<<'PHP'
            echo '|selfReturn:'.get_class($proxy->interfaceSelfReturn());
            echo '|staticReturn:'.get_class($proxy->interfaceStaticReturn());
            echo '|unionSelf:'.get_class($proxy->interfaceUnionSelf(true));
            echo '|unionText:'.$proxy->interfaceUnionSelf(false);
            PHP;

        [$output, $exitCode] = $this->loadProxyInSubprocess(
            SelfTypeInterfaceConnection::class,
            $probe,
            SelfTypeInterfaceConnectionImpl::class
        );

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('LOADED:pong', $output);
        $this->assertStringContainsString('|selfReturn:'.SelfTypeInterfaceConnectionImpl::class, $output);
        // static 返回类型：连接实例实现接口，转换后返回代理自身
        $this->assertStringContainsString('|staticReturn:KuiperGeneratedProxies\SelfTypeInterfaceConnection_', $output);
        $this->assertStringContainsString('|unionSelf:'.SelfTypeInterfaceConnectionImpl::class, $output);
        $this->assertStringContainsString('|unionText:text', $output);
    }

    /**
     * readonly 类 + static 返回类型：代理保持 readonly，签名保留 static.
     *
     * @requires PHP >= 8.2
     */
    public function testReadonlyClassWithStaticReturnTypeKeepsStaticDeclaration(): void
    {
        // readonly class 语法在 PHP 8.1 下无法解析，动态定义避免加载测试文件即失败；
        // 类名带随机后缀，避免同一进程内重复 eval 同一类名
        $class = 'ProxyReadonlyStaticFixture'.bin2hex(random_bytes(4));
        eval('readonly class '.$class.' {
            public function ping(): int { return 1; }
            public function selfReturn(): static { return $this; }
        }');

        $cacheDir = sys_get_temp_dir().'/kuiper-proxy-readonly-test-'.bin2hex(random_bytes(6));
        $generator = new ConnectionProxyGenerator($cacheDir);
        $proxyClass = $generator->generateProxyClass($class);

        $reflection = new \ReflectionClass($proxyClass);
        $this->assertTrue($reflection->isReadOnly());
        $this->assertSame('static', (string) $reflection->getMethod('selfReturn')->getReturnType());

        // static 返回类型的方法体把连接实例转换成代理自身
        $getProxyFilePath = new \ReflectionMethod(ConnectionProxyGenerator::class, 'getProxyFilePath');
        $getProxyFilePath->setAccessible(true);
        $proxyFile = $getProxyFilePath->invoke($generator, $proxyClass);
        $code = (string) file_get_contents($proxyFile);
        $this->assertStringContainsString('instanceof \\'.$class.' ? $this : $__kuiperResult', $code);
        $this->assertSame(0, $this->lintSource($code));
    }

    /**
     * 可变参数 / 引用参数 + static 返回类型.
     */
    public function testVariadicAndByReferenceParametersWithStaticReturnType(): void
    {
        $variadic = $this->generateMethod('variadicStatic', SelfTypeConnection::class);
        $this->assertStringContainsString('string ...$parts', $variadic);
        $this->assertStringContainsString(': static', $variadic);
        $this->assertStringContainsString(
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase ? $this : $__kuiperResult',
            $variadic
        );
        $this->assertSame(0, $this->lint($variadic));

        $byReference = $this->generateMethod('byRefStatic', SelfTypeConnection::class);
        $this->assertStringContainsString('array &$data', $byReference);
        $this->assertStringContainsString(': static', $byReference);
        $this->assertStringContainsString(
            'instanceof \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase ? $this : $__kuiperResult',
            $byReference
        );
        $this->assertSame(0, $this->lint($byReference));
    }

    /**
     * 可变参数 / 引用参数 + static 返回类型：代理可加载并实际调用.
     */
    public function testProxyWithVariadicAndByReferenceParametersCanBeCalled(): void
    {
        $probe = <<<'PHP'
            echo '|variadic:'.get_class($proxy->variadicStatic('a', 'b'));
            $data = ['x'];
            echo '|byRef:'.get_class($proxy->byRefStatic($data));
            echo '|byRefValue:'.implode(',', $data);
            PHP;

        [$output, $exitCode] = $this->loadProxyInSubprocess(SelfTypeConnection::class, $probe);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('|variadic:KuiperGeneratedProxies\SelfTypeConnection_', $output);
        $this->assertStringContainsString('|byRef:KuiperGeneratedProxies\SelfTypeConnection_', $output);
        // 引用参数确实透传（闭包 use (&$data)）
        $this->assertStringContainsString('|byRefValue:x', $output);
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

    /**
     * 抽象目标类必须提前报错.
     *
     * 审核 B3：代理无条件继承目标类且声明 __construct/__destruct，抽象类
     * 含非 public 抽象方法时代理补不齐实现，require_once 即 E_COMPILE_ERROR
     * （"contains abstract method"），不可 try/catch，直接击穿 worker。
     */
    public function testAbstractClassIsRejectedWithClearException(): void
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('abstract class '.ProxyAbstractClassFixture::class);
        $generator->generateProxyClass(ProxyAbstractClassFixture::class);
    }

    /**
     * final 构造函数必须提前报错.
     *
     * 代理无条件声明 __construct(PoolInterface $pool)，目标类 final 构造
     * 无法被覆盖，require_once 即 E_COMPILE_ERROR（"Cannot override final
     * method ...::__construct()"）。
     */
    public function testFinalConstructorIsRejectedWithClearException(): void
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('__construct() is final');
        $this->expectExceptionMessage(ProxyFinalConstructorFixture::class);
        $generator->generateProxyClass(ProxyFinalConstructorFixture::class);
    }

    /**
     * final 析构函数必须提前报错.
     */
    public function testFinalDestructorIsRejectedWithClearException(): void
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('__destruct() is final');
        $this->expectExceptionMessage(ProxyFinalDestructorFixture::class);
        $generator->generateProxyClass(ProxyFinalDestructorFixture::class);
    }

    /**
     * GENERATOR_VERSION 必须参与代理类名的哈希计算.
     *
     * 代理类名 = KuiperGeneratedProxies\{短类名}_{sha256(版本号|类名)}：版本号
     * 一变，类名与缓存文件路径全变，旧代理不会被复用（缓存有效性只看
     * 源文件 mtime，与生成器自身代码无关）。
     *
     * 本断言按当前公式独立算出期望类名再与生成器实际使用的类名比对：
     * 若未来把版本号移出哈希（如只哈希类名），两者立即不一致而失败。
     */
    public function testProxyClassNameHashIncludesGeneratorVersion(): void
    {
        $version = (new \ReflectionClass(ConnectionProxyGenerator::class))->getConstant('GENERATOR_VERSION');
        $this->assertIsString($version);

        $cacheDir = sys_get_temp_dir().'/kuiper-proxy-hash-test-'.bin2hex(random_bytes(6));
        $generator = new ConnectionProxyGenerator($cacheDir);
        $proxyClass = $generator->generateProxyClass(SelfTypeConnection::class);

        $expected = 'KuiperGeneratedProxies\\'
            .(new \ReflectionClass(SelfTypeConnection::class))->getShortName()
            .'_'.hash('sha256', $version.'|'.SelfTypeConnection::class);

        $this->assertSame($expected, $proxyClass);

        self::removeDirectory($cacheDir);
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
     * 用 php -l 校验完整的代理类源码语法（编译期错误无法用 eval 捕获）。
     */
    private function lintSource(string $classCode): int
    {
        $file = sys_get_temp_dir().'/kuiper-proxy-source-test-'.bin2hex(random_bytes(4)).'.php';
        file_put_contents($file, $classCode);
        exec('php -l '.escapeshellarg($file).' 2>&1', $output, $exitCode);
        @unlink($file);

        return $exitCode;
    }

    /**
     * 经子进程的完整生成流程拿到代理类源码.
     *
     * 判别性断言必须基于完整流程：createProxyMethod 内部按反射的
     * declaringClass 解析类型，而完整流程才知道「被代理类」是谁——
     * 只有完整流程才能暴露「按被代理类解析」这一错误实现。
     *
     * 源码由子进程经 PROXYSOURCE 标记输出后回传：代理类一经 require_once
     * 便常驻当前进程，本进程内第二次 generateProxyClass 不会再写文件，
     * 因此不能在测试进程里直读代理文件。子进程每次都重新生成，缓存目录
     * 也每次独立，不会复用旧版本或另一 PHP 版本的代理。
     */
    private function generateProxySource(string $class, ?string $connectionClass = null): string
    {
        [$output, $exitCode] = $this->loadProxyInSubprocess($class, '', $connectionClass);
        $this->assertSame(0, $exitCode, $output);

        if (!preg_match('/PROXYSOURCE-BEGIN\n(.*)\nPROXYSOURCE-END/s', $output, $matches)) {
            self::fail("Subprocess did not output proxy source:\n".$output);
        }

        return $matches[1];
    }

    /**
     * 「反射已把 self 解析成类名」与「反射仍是 self 字面量」两条分支必须等价.
     *
     * PHP 8.6 起编译器把 self 解包成具体类名（8.2/8.4 反射仍返回
     * "self"）。explicitReturn 直接写死类名，等价于 8.6+ 反射看到的样子，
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
            ': \kuiper\swoole\pool\fixtures\SelfTypeConnectionBase',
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
     * 取代理方法签名里的参数类型集合.
     *
     * union 成员的顺序由 PHP 编译期归一化（未来 PHP 调整排序也不应让断言
     * 脆断），因此返回集合而非有序列表。
     */
    private function extractParameterTypes(string $methodCode): array
    {
        preg_match('/function\s+\w+\(([^)]*)\)/', $methodCode, $matches);
        $types = [];
        foreach (explode(',', $matches[1] ?? '') as $param) {
            $param = trim($param);
            if ('' === $param) {
                continue;
            }
            // 去掉引用/可变参数前缀与变量名，只留类型部分
            $type = preg_replace('/(&|\.\.\.)?\$\w+.*$/', '', $param);
            foreach (explode('|', (string) $type) as $member) {
                $types[] = trim($member);
            }
        }

        sort($types);

        return $types;
    }

    /**
     * 断言代理方法的返回类型由给定的 union 成员组成（顺序无关）.
     */
    private function assertSameUnionReturnType(array $expected, string $methodCode): void
    {
        $actual = explode('|', $this->extractReturnType($methodCode));
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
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
     * $connectionClass 是池里借出的连接实例类：被代理目标是接口时接口
     * 不能实例化，需要指定连接实现类（默认与被代理类相同）。
     *
     * @return array{0: string, 1: int} 子进程输出与退出码
     */
    private function loadProxyInSubprocess(string $fixtureClass, string $probe = '', ?string $connectionClass = null): array
    {
        $cacheDir = sys_get_temp_dir().'/kuiper-proxy-self-test-'.bin2hex(random_bytes(6));
        $script = sys_get_temp_dir().'/kuiper-proxy-self-test-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];

            use kuiper\swoole\pool\ConnectionProxyGenerator;
            use kuiper\swoole\pool\PoolInterface;

            $fixture = $argv[3];
            $connectionClass = '' !== ($argv[4] ?? '') ? $argv[4] : null;
            $generator = new ConnectionProxyGenerator($argv[2]);
            $proxyClass = $generator->generateProxyClass($fixture);
            $getPath = new ReflectionMethod(ConnectionProxyGenerator::class, 'getProxyFilePath');
            $getPath->setAccessible(true);
            echo "PROXYSOURCE-BEGIN\n"
                .file_get_contents($getPath->invoke($generator, $proxyClass))
                ."\nPROXYSOURCE-END\n";
            $pool = new class($connectionClass ?? $fixture) implements PoolInterface {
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
        // 用 PHP_BINARY 而非写死的 "php"：矩阵里 8.4 列用 php8.4 跑 PHPUnit，
        // 子进程必须同版本，否则验证的是另一个 PHP 的行为
        // autoload 路径取宿主进程已注册的 composer loader（monorepo 根或拆包
        // 仓根各自的 vendor），不手工拼接层级，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        exec(
            escapeshellarg(\PHP_BINARY).' '.escapeshellarg($script).' '
            .escapeshellarg(array_key_first($loaders).'/autoload.php').' '
            .escapeshellarg($cacheDir).' '
            .escapeshellarg($fixtureClass).' '
            .escapeshellarg($connectionClass ?? '')
            .' 2>&1',
            $output,
            $exitCode
        );
        @unlink($script);
        // 子进程写出的代理缓存目录不应遗留在临时目录
        self::removeDirectory($cacheDir);

        return [implode("\n", $output), $exitCode];
    }

    /**
     * 递归删除目录及其内容.
     */
    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($dir);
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

abstract class ProxyAbstractClassFixture
{
    /**
     * 抽象方法：代理继承后必须实现它.
     */
    abstract public function ping(): void;

    /**
     * 非 public 抽象方法：代理只重写 public 方法，补不齐实现，
     * require_once 即 "contains abstract method" 编译期致命错误.
     */
    abstract protected function hidden(): void;
}

class ProxyFinalConstructorFixture
{
    final public function __construct()
    {
    }

    public function ping(): void
    {
    }
}

class ProxyFinalDestructorFixture
{
    final public function __destruct()
    {
    }

    public function ping(): void
    {
    }
}
