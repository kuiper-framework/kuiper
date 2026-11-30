<?php

declare(strict_types=1);

namespace kuiper\reflection\benchmark;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

/**
 * @group benchmark
 */
class TypeValidationBenchmark extends TestCase
{
    /**
     * @group benchmark
     */
    public function testBenchmarkPrimitiveTypeValidation(): void
    {
        $type = ReflectionType::parse('string');
        $iterations = 100000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $type->isValid('test');
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000; // 微秒
        echo sprintf("\n原始类型验证: %.2f μs/op\n", $perOp);

        $this->assertLessThan(10, $perOp, '原始类型验证应该少于 10 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkArrayTypeValidation(): void
    {
        $type = ReflectionType::parse('string[]');
        $value = ['a', 'b', 'c', 'd', 'e'];
        $iterations = 10000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $type->isValid($value);
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000;
        echo sprintf("数组类型验证 (5个元素): %.2f μs/op\n", $perOp);

        $this->assertLessThan(50, $perOp, '数组类型验证应该少于 50 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkLargeArrayValidation(): void
    {
        $type = ReflectionType::parse('int[]');
        $value = range(1, 100);
        $iterations = 1000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $type->isValid($value);
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000;
        echo sprintf("大数组验证 (100个元素): %.2f μs/op\n", $perOp);

        $this->assertLessThan(500, $perOp, '大数组验证应该少于 500 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkTypeParsing(): void
    {
        $iterations = 10000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            ReflectionType::parse('string');
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000;
        echo sprintf("简单类型解析: %.2f μs/op\n", $perOp);

        $this->assertLessThan(30, $perOp, '简单类型解析应该少于 30 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkComplexTypeParsing(): void
    {
        $iterations = 1000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            ReflectionType::parse('array<string, array<int, bool>>');
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000;
        echo sprintf("复杂类型解析: %.2f μs/op\n", $perOp);

        $this->assertLessThan(500, $perOp, '复杂类型解析应该少于 500 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkArrayTypeSanitize(): void
    {
        $type = ReflectionType::parse('int[]');
        $value = ['1', '2', '3', '4', '5'];
        $iterations = 10000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $type->sanitize($value);
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000;
        echo sprintf("数组类型清理 (5个元素): %.2f μs/op\n", $perOp);

        $this->assertLessThan(50, $perOp, '数组类型清理应该少于 50 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkMultiDimensionalArrayValidation(): void
    {
        $type = ReflectionType::parse('int[][]');
        $value = [[1, 2], [3, 4], [5, 6]];
        $iterations = 10000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $type->isValid($value);
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / $iterations) * 1_000_000;
        echo sprintf("多维数组验证 (2x3): %.2f μs/op\n", $perOp);

        $this->assertLessThan(100, $perOp, '多维数组验证应该少于 100 μs/op');
    }

    /**
     * @group benchmark
     */
    public function testBenchmarkNullableTypeValidation(): void
    {
        $type = ReflectionType::parse('?string');
        $iterations = 100000;

        $start = microtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $type->isValid('test');
            $type->isValid(null);
        }
        $elapsed = microtime(true) - $start;

        $perOp = ($elapsed / ($iterations * 2)) * 1_000_000;
        echo \sprintf("可空类型验证: %.2f μs/op\n", $perOp);

        $this->assertLessThan(10, $perOp, '可空类型验证应该少于 10 μs/op');
    }
}
