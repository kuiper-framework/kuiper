<?php

declare(strict_types=1);

namespace kuiper\runtime;

use PHPUnit\Framework\TestCase;

/**
 * Runtime 必须把运行时选项全量透传给 SymfonyRuntime。
 *
 * 曾经的回归：构造函数只透传 debug/env，project_dir 丢失后 getBasePath() 抛
 * “Undefined array key project_dir”，导致任何应用都无法启动。
 */
class RuntimeOptionsTest extends TestCase
{
    private $previousProjectDir;

    protected function setUp(): void
    {
        $this->previousProjectDir = $_SERVER['APP_PROJECT_DIR'] ?? null;
    }

    protected function tearDown(): void
    {
        if (null === $this->previousProjectDir) {
            unset($_SERVER['APP_PROJECT_DIR']);
        } else {
            $_SERVER['APP_PROJECT_DIR'] = $this->previousProjectDir;
        }
    }

    public function testProjectDirIsForwardedToSymfonyRuntime(): void
    {
        // 传入 env 可以避免 SymfonyRuntime 解析 phpunit 的命令行参数
        $runtime = new Runtime(['project_dir' => '/tmp/kuiper-project', 'env' => 'test', 'debug' => true, 'disable_dotenv' => true, 'error_handler' => false]);

        $this->assertSame('/tmp/kuiper-project', $_SERVER['APP_PROJECT_DIR'] ?? null);
        $this->assertSame('test', $_SERVER['APP_ENV'] ?? null);

        $options = new \ReflectionProperty(\Symfony\Component\Runtime\GenericRuntime::class, 'options');
        $this->assertSame('/tmp/kuiper-project', $options->getValue($runtime)['project_dir'] ?? null);
    }

    public function testEmptyOptionsAreAccepted(): void
    {
        $this->assertInstanceOf(Runtime::class, new Runtime(['env' => 'test', 'disable_dotenv' => true, 'error_handler' => false]));
    }
}
