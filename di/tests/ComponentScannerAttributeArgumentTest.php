<?php

declare(strict_types=1);

namespace kuiper\di;

use Composer\Autoload\ClassLoader;
use kuiper\di\attribute\Component as ComponentAttribute;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * 组件扫描（静态分析）重建 attribute 参数时 ::class 必须还原为真实 FQCN
 * （TODO #50）：数组参数内的 X::class 曾退化成 "X::class" 字面量，按类名
 * 解析的 handlers 表静默失效；无法静态求值的参数必须走扫描器 logger 告警.
 */
class ComponentScannerAttributeArgumentTest extends TestCase
{
    private string $sourceDir;

    private string $namespace;

    private ClassLoader $classLoader;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->namespace = 'KuiperAttrProbe'.$suffix;
        $this->sourceDir = sys_get_temp_dir().'/kuiper-attr-probe-'.$suffix;
        mkdir($this->sourceDir, 0775, true);

        $this->classLoader = new ClassLoader();
        $this->classLoader->addPsr4($this->namespace.'\\', $this->sourceDir);
        $this->classLoader->register();
    }

    protected function tearDown(): void
    {
        $this->classLoader->unregister();
        foreach (glob($this->sourceDir.'/*.php') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->sourceDir);
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->sourceDir.'/'.$name, "<?php\n\nnamespace {$this->namespace};\n\n".$code);
    }

    private function writeHandlerAttribute(): void
    {
        $this->write('HandlerAttr.php', <<<'PHP'
            #[\Attribute(\Attribute::TARGET_CLASS)]
            class HandlerAttr
            {
                public function __construct(
                    public array $handlers = [],
                    public mixed $other = null,
                ) {
                }
            }
            PHP);
    }

    private function scan(AttributeArgumentRecordingLogger $logger): ComponentCollection
    {
        $collection = new ComponentCollection();
        $scanner = new ComponentScanner(
            classLoader: $this->classLoader,
            componentCollection: $collection,
            logger: $logger,
            namespacesToScan: [$this->namespace],
        );
        $scanner->scan();

        return $collection;
    }

    private function findComponent(ComponentCollection $collection, string $className): Component
    {
        foreach ($collection->get(ComponentAttribute::class) as $component) {
            if ($className === $component->getComponentClass()->getName()) {
                return $component;
            }
        }

        $this->fail('Component not scanned: '.$className);
    }

    public function testHandlersArrayResolvesClassConstantsToFqcn(): void
    {
        $this->writeHandlerAttribute();
        $this->write('Alpha.php', 'class Alpha {}');
        $this->write('Beta.php', 'class Beta {}');
        $this->write('Subject.php', <<<'PHP'
            use kuiper\di\attribute\Component;

            #[Component]
            #[HandlerAttr(handlers: [
                Alpha::class,
                Beta::class,
                self::class,
                'nested' => ['h' => Alpha::class],
            ])]
            class Subject {}
            PHP);

        $logger = new AttributeArgumentRecordingLogger();
        $collection = $this->scan($logger);

        $component = $this->findComponent($collection, $this->namespace.'\Subject');
        $attributes = $component->getComponentClass()->getAttributes($this->namespace.'\HandlerAttr');
        $this->assertCount(1, $attributes);

        $instance = $attributes[0]->newInstance();
        $this->assertSame([
            $this->namespace.'\Alpha',
            $this->namespace.'\Beta',
            $this->namespace.'\Subject',
            'nested' => ['h' => $this->namespace.'\Alpha'],
        ], $instance->handlers);
        $this->assertSame([], $logger->warnings);
    }

    public function testUnresolvableArgumentIsReportedThroughScannerLogger(): void
    {
        $this->writeHandlerAttribute();
        $this->write('Alpha.php', 'class Alpha {}');
        $this->write('Broken.php', <<<'PHP'
            use kuiper\di\attribute\Component;

            #[Component]
            #[HandlerAttr(handlers: [Alpha::SOME_CONST])]
            class Broken {}
            PHP);

        $logger = new AttributeArgumentRecordingLogger();
        $collection = $this->scan($logger);

        $this->assertCount(1, $logger->warnings);
        $this->assertSame('Cannot resolve attribute argument statically', $logger->warnings[0]['message']);
        $this->assertSame($this->namespace.'\HandlerAttr', $logger->warnings[0]['context']['attribute']);
        $this->assertSame('handlers', $logger->warnings[0]['context']['argument']);
        $this->assertSame($this->namespace.'\Broken', $logger->warnings[0]['context']['class']);

        // 告警之外，newInstance 显式报错而不是交出 "Ns\Alpha::SOME_CONST" 假值
        $component = $this->findComponent($collection, $this->namespace.'\Broken');
        $this->expectException(\ReflectionException::class);
        $this->expectExceptionMessage("Cannot resolve argument 'handlers'");
        $component->getComponentClass()->getAttributes($this->namespace.'\HandlerAttr')[0]->newInstance();
    }

    public function testUnresolvableComponentAttributeArgumentFailsScanLoudly(): void
    {
        $this->write('Bad.php', <<<'PHP'
            use kuiper\di\attribute\Component;

            #[Component(PHP_INT_MAX)]
            class Bad {}
            PHP);

        $logger = new AttributeArgumentRecordingLogger();

        try {
            $this->scan($logger);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to register component '.$this->namespace.'\Bad', $e->getMessage());
            $this->assertInstanceOf(\ReflectionException::class, $e->getPrevious());
        }

        $this->assertCount(1, $logger->warnings);
        $this->assertSame(ComponentAttribute::class, $logger->warnings[0]['context']['attribute']);
        $this->assertSame('#0', $logger->warnings[0]['context']['argument']);
    }
}

class AttributeArgumentRecordingLogger extends AbstractLogger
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
