<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\reflection\analysis\AttributeMetadata;
use kuiper\reflection\analysis\StaticClassAnalyzer;
use kuiper\reflection\fixtures\HandlerAttribute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * 静态分析重建 attribute 参数时 ::class 必须还原为真实 FQCN（TODO #50）.
 *
 * 修复前：数组参数内的 X::class 被拼成 "FQCN::class" 字面量，self::class /
 * static::class 被解析成 "Ns\self"，无法静态求值的参数（表达式、全局常量、
 * 数组内类常量）静默返回类型名或常量名——按类名解析的机制静默失效。
 */
class AttributeClassConstantResolutionTest extends TestCase
{
    private const HEADER = '<?php
namespace App\Services;

use App\Handlers\AlphaHandler;
use App\Handlers\BetaHandler as Beta;
use kuiper\reflection\fixtures\HandlerAttribute;

';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/kuiper-attr-class-const-'.uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir.'/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tempDir);
    }

    private function analyze(string $code, ?RecordingLogger $logger = null, ?CacheItemPool $cache = null): AttributeMetadata
    {
        $file = $this->tempDir.'/Subject_'.uniqid().'.php';
        file_put_contents($file, self::HEADER.$code);

        $classes = (new StaticClassAnalyzer(logger: $logger, astCache: $cache))->analyzeFile($file);

        $this->assertCount(1, $classes);
        $attributes = $classes[0]->getAttributes();
        $this->assertCount(1, $attributes);
        $this->assertSame(HandlerAttribute::class, $attributes[0]->getName());

        return $attributes[0];
    }

    /**
     * 回归锁：顶层 X::class（use 别名、相对命名空间、完全限定）原本就解析
     * 正确，修复后必须仍然正确；self::class / static::class 还原为当前类.
     */
    public function testTopLevelClassConstantResolvesToFqcn(): void
    {
        $logger = new RecordingLogger();
        $attribute = $this->analyze('#[HandlerAttribute(
            single: AlphaHandler::class,
            alias: Beta::class,
            relative: GammaHandler::class,
            qualified: \App\Handlers\DeltaHandler::class,
            selfClass: self::class,
            staticClass: static::class,
        )]
        class UserService {}', $logger);

        $expected = [
            'single' => 'App\Handlers\AlphaHandler',
            'alias' => 'App\Handlers\BetaHandler',
            'relative' => 'App\Services\GammaHandler',
            'qualified' => 'App\Handlers\DeltaHandler',
            'selfClass' => 'App\Services\UserService',
            'staticClass' => 'App\Services\UserService',
        ];

        $arguments = $attribute->getArguments();
        $this->assertCount(6, $arguments);
        foreach ($arguments as $argument) {
            $this->assertSame('class_constant', $argument['type']);
            $this->assertSame('class', $argument['constant']);
            $this->assertSame($expected[$argument['name']], $argument['class']);
            $this->assertArrayNotHasKey('unresolved', $argument);
        }

        $instance = $attribute->newInstance();
        $this->assertInstanceOf(HandlerAttribute::class, $instance);
        foreach ($expected as $name => $value) {
            $this->assertSame($value, $instance->{$name});
        }
        $this->assertSame([], $logger->warnings);
    }

    public function testArrayClassConstantResolvesToFqcn(): void
    {
        $logger = new RecordingLogger();
        $attribute = $this->analyze("#[HandlerAttribute(handlers: [
            AlphaHandler::class,
            Beta::class,
            GammaHandler::class,
            \\App\\Handlers\\DeltaHandler::class,
            self::class,
            static::class,
            'nested' => ['h' => AlphaHandler::class, 'p' => parent::class],
        ])]
        class UserService extends \\App\\Handlers\\BaseHandler {}", $logger);

        $expected = [
            'App\Handlers\AlphaHandler',
            'App\Handlers\BetaHandler',
            'App\Services\GammaHandler',
            'App\Handlers\DeltaHandler',
            'App\Services\UserService',
            'App\Services\UserService',
            'nested' => [
                'h' => 'App\Handlers\AlphaHandler',
                'p' => 'App\Handlers\BaseHandler',
            ],
        ];

        $arguments = $attribute->getArguments();
        $this->assertSame('array', $arguments[0]['type']);
        $this->assertSame($expected, $arguments[0]['value']);
        $this->assertArrayNotHasKey('unresolved', $arguments[0]);

        $instance = $attribute->newInstance();
        $this->assertInstanceOf(HandlerAttribute::class, $instance);
        $this->assertSame($expected, $instance->handlers);
        $this->assertSame([], $logger->warnings);
    }

    public function testCachedMetadataKeepsResolution(): void
    {
        $code = '#[HandlerAttribute(handlers: [AlphaHandler::class, Beta::class, self::class])]
        class UserService {}';
        $file = $this->tempDir.'/Cached_'.uniqid().'.php';
        file_put_contents($file, self::HEADER.$code);
        $cache = new CacheItemPool(new Ephemeral());

        $expected = ['App\Handlers\AlphaHandler', 'App\Handlers\BetaHandler', 'App\Services\UserService'];
        foreach ([false, true] as $fromCache) {
            $classes = (new StaticClassAnalyzer(astCache: $cache))->analyzeFile($file);
            $this->assertSame($expected, $classes[0]->getAttributes()[0]->newInstance()->handlers, $fromCache ? 'cache hit' : 'cold');
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unresolvableProvider(): iterable
    {
        yield 'global constant' => ['#[HandlerAttribute(other: PHP_INT_MAX)]
        class UserService {}', 'other'];
        yield 'expression' => ["#[HandlerAttribute(other: AlphaHandler::class . 'X')]
        class UserService {}", 'other'];
        yield 'function call' => ["#[HandlerAttribute(other: strtoupper('x'))]
        class UserService {}", 'other'];
        yield 'class constant in array' => ['#[HandlerAttribute(handlers: [AlphaHandler::SOME_CONST])]
        class UserService {}', 'handlers'];
        yield 'global constant in array' => ['#[HandlerAttribute(handlers: [PHP_INT_MAX])]
        class UserService {}', 'handlers'];
        yield 'expression in nested array' => ["#[HandlerAttribute(handlers: ['n' => [1 + 2]])]
        class UserService {}", 'handlers'];
        yield 'parent without parent class' => ['#[HandlerAttribute(other: parent::class)]
        class UserService {}', 'other'];
    }

    /**
     * 无法静态求值的参数：解析阶段显式告警，newInstance 显式报错，
     * 不用假值（常量名、类型名、Ns\self）糊过去.
     */
    #[DataProvider('unresolvableProvider')]
    public function testUnresolvableArgumentIsReportedAndRejected(string $code, string $argumentName): void
    {
        $logger = new RecordingLogger();
        $attribute = $this->analyze($code, $logger);

        $this->assertCount(1, $logger->warnings, 'parse must emit exactly one warning');
        $this->assertSame('Cannot resolve attribute argument statically', $logger->warnings[0]['message']);
        $this->assertSame(HandlerAttribute::class, $logger->warnings[0]['context']['attribute']);
        $this->assertSame($argumentName, $logger->warnings[0]['context']['argument']);
        $this->assertSame('App\Services\UserService', $logger->warnings[0]['context']['class']);

        $this->expectException(\ReflectionException::class);
        $this->expectExceptionMessage(sprintf("Cannot resolve argument '%s' of attribute '%s'", $argumentName, HandlerAttribute::class));
        $attribute->newInstance();
    }

    public function testUnresolvableArgumentIsRejectedFromCache(): void
    {
        $code = '#[HandlerAttribute(handlers: [AlphaHandler::SOME_CONST])]
        class UserService {}';
        $file = $this->tempDir.'/Cached_'.uniqid().'.php';
        file_put_contents($file, self::HEADER.$code);
        $cache = new CacheItemPool(new Ephemeral());

        (new StaticClassAnalyzer(astCache: $cache))->analyzeFile($file);
        $classes = (new StaticClassAnalyzer(astCache: $cache))->analyzeFile($file);

        $this->expectException(\ReflectionException::class);
        $classes[0]->getAttributes()[0]->newInstance();
    }

    /**
     * 手工构造的 metadata（不经解析器）同样不接受假值.
     */
    public function testHandBuiltMetadataRejectsFakeConstantValue(): void
    {
        $metadata = new AttributeMetadata(HandlerAttribute::class, [
            ['type' => 'constant', 'value' => 'PHP_INT_MAX', 'name' => 'other'],
        ]);

        $this->expectException(\ReflectionException::class);
        $this->expectExceptionMessage("Cannot resolve argument 'other'");
        $metadata->newInstance();
    }

    public function testHandBuiltMetadataRejectsExpressionValue(): void
    {
        $metadata = new AttributeMetadata(HandlerAttribute::class, [
            ['type' => 'expression', 'expr_type' => 'Expr_BinaryOp_Concat', 'name' => 'other'],
        ]);

        $this->expectException(\ReflectionException::class);
        $this->expectExceptionMessage("Cannot resolve argument 'other'");
        $metadata->newInstance();
    }
}

class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> */
    public array $warnings = [];

    /**
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        if ('warning' === $level) {
            $this->warnings[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }
    }
}
