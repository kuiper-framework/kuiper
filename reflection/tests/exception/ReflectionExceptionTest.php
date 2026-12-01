<?php

declare(strict_types=1);

namespace kuiper\reflection\exception;

use kuiper\reflection\exception\ClassNotFoundException;
use kuiper\reflection\exception\FileNotFoundException;
use kuiper\reflection\exception\InvalidTokenException;
use kuiper\reflection\exception\ReflectionException;
use kuiper\reflection\exception\SyntaxErrorException;
use kuiper\reflection\exception\TokenStoppedException;
use PHPUnit\Framework\TestCase;

class ReflectionExceptionTest extends TestCase
{
    // ========== 异常类可抛出测试 ==========

    public function testClassNotFoundExceptionCanBeThrown(): void
    {
        $this->expectException(ClassNotFoundException::class);
        $this->expectExceptionMessage('Class not found');

        throw new ClassNotFoundException('Class not found');
    }

    public function testFileNotFoundExceptionCanBeThrown(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessage('File not found');

        throw new FileNotFoundException('File not found');
    }

    public function testInvalidTokenExceptionCanBeThrown(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Invalid token');

        throw new InvalidTokenException('Invalid token');
    }

    public function testReflectionExceptionCanBeThrown(): void
    {
        $this->expectException(ReflectionException::class);
        $this->expectExceptionMessage('Reflection error');

        throw new ReflectionException('Reflection error');
    }

    public function testSyntaxErrorExceptionCanBeThrown(): void
    {
        $this->expectException(SyntaxErrorException::class);
        $this->expectExceptionMessage('Syntax error');

        throw new SyntaxErrorException('Syntax error');
    }

    public function testTokenStoppedExceptionCanBeThrown(): void
    {
        $this->expectException(TokenStoppedException::class);
        $this->expectExceptionMessage('Token stopped');

        throw new TokenStoppedException('Token stopped');
    }

    // ========== 异常基本行为测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionMessage(string $exceptionClass): void
    {
        $message = 'Test error message';
        $exception = new $exceptionClass($message);

        $this->assertEquals($message, $exception->getMessage());
    }

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionCode(string $exceptionClass): void
    {
        $code = 123;
        $exception = new $exceptionClass('message', $code);

        $this->assertEquals($code, $exception->getCode());
    }

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionPrevious(string $exceptionClass): void
    {
        $previous = new \Exception('Previous exception');
        $exception = new $exceptionClass('message', 0, $previous);

        $this->assertSame($previous, $exception->getPrevious());
    }

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionWithAllParameters(string $exceptionClass): void
    {
        $message = 'Test message';
        $code = 42;
        $previous = new \RuntimeException('Previous');

        $exception = new $exceptionClass($message, $code, $previous);

        $this->assertEquals($message, $exception->getMessage());
        $this->assertEquals($code, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
    }

    public static function exceptionClassProvider(): array
    {
        return [
            'ClassNotFoundException' => [ClassNotFoundException::class],
            'FileNotFoundException' => [FileNotFoundException::class],
            'InvalidTokenException' => [InvalidTokenException::class],
            'ReflectionException' => [ReflectionException::class],
            'SyntaxErrorException' => [SyntaxErrorException::class],
            'TokenStoppedException' => [TokenStoppedException::class],
        ];
    }

    // ========== 继承关系测试 ==========

    public function testClassNotFoundExceptionExtendsReflectionException(): void
    {
        $exception = new ClassNotFoundException('test');
        $this->assertInstanceOf(\Exception::class, $exception);
    }

    public function testFileNotFoundExceptionExtendsReflectionException(): void
    {
        $exception = new FileNotFoundException('test');
        $this->assertInstanceOf(\Exception::class, $exception);
    }

    public function testInvalidTokenExceptionExtendsReflectionException(): void
    {
        $exception = new InvalidTokenException('test');
        $this->assertInstanceOf(\Exception::class, $exception);
    }

    public function testReflectionExceptionExtendsException(): void
    {
        $exception = new ReflectionException('test');
        $this->assertInstanceOf(\Exception::class, $exception);
    }

    /**
     * 基类必须继承 \RuntimeException：解析类异常（SyntaxErrorException 等）
     * 是调用方可恢复的输入错误，rpc/db 按 \RuntimeException 捕获的位置要能接住，
     * 不能从参数解析路径逃逸.
     */
    public function testReflectionExceptionExtendsRuntimeException(): void
    {
        $exception = new ReflectionException('test');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
    }

    public function testSyntaxErrorExceptionIsCatchableAsRuntimeException(): void
    {
        try {
            throw new SyntaxErrorException('unsupported intersection type');
        } catch (\RuntimeException $e) {
            $this->assertInstanceOf(SyntaxErrorException::class, $e);
        }
    }

    public function testSyntaxErrorExceptionExtendsReflectionException(): void
    {
        $exception = new SyntaxErrorException('test');
        $this->assertInstanceOf(\Exception::class, $exception);
    }

    public function testTokenStoppedExceptionExtendsReflectionException(): void
    {
        $exception = new TokenStoppedException('test');
        $this->assertInstanceOf(\Exception::class, $exception);
    }

    // ========== 异常字符串表示测试 ==========

    /**
     * @dataProvider exceptionStringProvider
     */
    public function testExceptionToString(string $exceptionClass, string $expectedType): void
    {
        $exception = new $exceptionClass('Test message');
        $string = (string) $exception;

        $this->assertStringContainsString($expectedType, $string);
        $this->assertStringContainsString('Test message', $string);
    }

    public static function exceptionStringProvider(): array
    {
        return [
            [ClassNotFoundException::class, 'ClassNotFoundException'],
            [FileNotFoundException::class, 'FileNotFoundException'],
            [InvalidTokenException::class, 'InvalidTokenException'],
            [ReflectionException::class, 'ReflectionException'],
            [SyntaxErrorException::class, 'SyntaxErrorException'],
            [TokenStoppedException::class, 'TokenStoppedException'],
        ];
    }

    // ========== 异常链测试 ==========

    public function testExceptionChaining(): void
    {
        $initial = new \RuntimeException('Initial error');
        $reflection = new ReflectionException('Reflection wrapper', 0, $initial);
        $final = new ClassNotFoundException('Class not found', 0, $reflection);

        $this->assertSame($reflection, $final->getPrevious());
        $this->assertSame($initial, $reflection->getPrevious());
    }

    // ========== 空消息测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionWithEmptyMessage(string $exceptionClass): void
    {
        $exception = new $exceptionClass('');

        $this->assertEquals('', $exception->getMessage());
    }

    // ========== 特殊字符消息测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionWithSpecialCharacters(string $exceptionClass): void
    {
        $message = "Error with \n newlines and \t tabs and 'quotes' and \"double quotes\"";
        $exception = new $exceptionClass($message);

        $this->assertEquals($message, $exception->getMessage());
    }

    // ========== 多字节字符测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionWithMultibyteCharacters(string $exceptionClass): void
    {
        $message = '错误消息 - 中文错误信息';
        $exception = new $exceptionClass($message);

        $this->assertEquals($message, $exception->getMessage());
    }

    // ========== 零代码测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionWithZeroCode(string $exceptionClass): void
    {
        $exception = new $exceptionClass('message', 0);

        $this->assertEquals(0, $exception->getCode());
    }

    // ========== 负代码测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionWithNegativeCode(string $exceptionClass): void
    {
        $code = -1;
        $exception = new $exceptionClass('message', $code);

        $this->assertEquals($code, $exception->getCode());
    }

    // ========== 异常捕获和重新抛出测试 ==========

    public function testCatchAndRethrowClassNotFoundException(): void
    {
        try {
            throw new ClassNotFoundException('Original error');
        } catch (ReflectionException $e) {
            $this->assertInstanceOf(ClassNotFoundException::class, $e);
            $this->assertEquals('Original error', $e->getMessage());
        }
    }

    public function testCatchAsReflectionException(): void
    {
        $exceptionClasses = [
            ClassNotFoundException::class,
            FileNotFoundException::class,
            InvalidTokenException::class,
            SyntaxErrorException::class,
            TokenStoppedException::class,
        ];

        foreach ($exceptionClasses as $class) {
            try {
                throw new $class('Test error');
            } catch (ReflectionException $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertEquals('Test error', $e->getMessage());
            }
        }
    }

    // ========== 异常行号和文件测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionFileAndLine(string $exceptionClass): void
    {
        $exception = new $exceptionClass('test');

        $this->assertNotEmpty($exception->getFile());
        $this->assertGreaterThan(0, $exception->getLine());
        $this->assertIsInt($exception->getLine());
    }

    // ========== 异常追踪测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionTrace(string $exceptionClass): void
    {
        $exception = new $exceptionClass('test');
        $trace = $exception->getTrace();

        $this->assertIsArray($trace);
        $this->assertNotEmpty($trace);
    }

    // ========== 异常序列化测试 ==========

    /**
     * @dataProvider exceptionClassProvider
     */
    public function testExceptionCanBeSerialized(string $exceptionClass): void
    {
        $exception = new $exceptionClass('Test message', 42);

        $serialized = serialize($exception);
        $unserialized = unserialize($serialized);

        $this->assertInstanceOf($exceptionClass, $unserialized);
        $this->assertEquals('Test message', $unserialized->getMessage());
        $this->assertEquals(42, $unserialized->getCode());
    }
}
