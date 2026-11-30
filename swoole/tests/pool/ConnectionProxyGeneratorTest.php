<?php

declare(strict_types=1);

namespace kuiper\swoole\pool;

use kuiper\swoole\pool\ConnectionProxyGenerator;
use PHPUnit\Framework\TestCase;

/**
 * 代理类生成的代码必须能被 PHP 解析：
 * 引用参数写成 "Type &$name"，self/static 不加命名空间前缀，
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

    public function testSelfAndStaticReturnTypesAreNotPrefixed(): void
    {
        $code = $this->generateMethod('withSelf');

        $this->assertStringContainsString('self $other', $code);
        $this->assertStringNotContainsString('\\self', $code);
        $this->assertStringNotContainsString('\\static', $code);
        $this->assertSame(0, $this->lint($code));
    }

    private function generateMethod(string $name): string
    {
        $generator = new ConnectionProxyGenerator(sys_get_temp_dir().'/kuiper-proxy-generator-test');
        $method = new \ReflectionMethod(ConnectionProxyGenerator::class, 'createProxyMethod');
        $method->setAccessible(true);

        return $method->invoke($generator, new \ReflectionMethod(ProxyTargetFixture::class, $name));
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
}
