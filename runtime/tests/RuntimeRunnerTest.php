<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\runtime\tests;

use GuzzleHttp\Psr7\Response;
use kuiper\runtime\fixtures\TempProject;
use kuiper\runtime\FrankenPhpWorkerRunner;
use kuiper\runtime\Psr15Runner;
use kuiper\runtime\Runtime;
use kuiper\runtime\SwooleHttpRunner;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Console\Application as SymfonyConsoleApplication;
use Symfony\Component\Runtime\Runner\ClosureRunner;
use Symfony\Component\Runtime\Runner\Symfony\ConsoleApplicationRunner;

/**
 * Runtime::getRunner() 的运行模式分派.
 *
 * SERVER_MODE 取值：php（默认）/ swoole / frankenphp，其它值直接报错.
 */
class RuntimeRunnerTest extends TestCase
{
    private TempProject $project;

    private Runtime $runtime;

    /**
     * @var array<string, mixed>
     */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_ENV', 'APP_DEBUG', 'APP_PROJECT_DIR'] as $key) {
            $this->serverBackup[$key] = $_SERVER[$key] ?? null;
        }
        $this->project = TempProject::create([
            'extra' => [
                'kuiper' => [
                    'configuration' => ['kuiper\web\HttpMessageFactoryConfiguration'],
                ],
            ],
        ]);
        $this->runtime = $this->project->runtime();
    }

    protected function tearDown(): void
    {
        $this->setServerMode(null);
        $this->project->cleanup();
        foreach ($this->serverBackup as $key => $value) {
            if (null === $value) {
                unset($_SERVER[$key], $_ENV[$key]);
            } else {
                $_SERVER[$key] = $value;
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testEmptyServerModeReturnsPsr15Runner(): void
    {
        $this->setServerMode('');

        $this->assertInstanceOf(Psr15Runner::class, $this->runtime->getRunner($this->handler()));
    }

    public function testPhpServerModeReturnsPsr15Runner(): void
    {
        $this->setServerMode('php');

        $this->assertInstanceOf(Psr15Runner::class, $this->runtime->getRunner($this->handler()));
    }

    public function testSwooleServerModeReturnsSwooleRunner(): void
    {
        $this->setServerMode('swoole');

        $this->assertInstanceOf(SwooleHttpRunner::class, $this->runtime->getRunner($this->handler()));
    }

    public function testServerModeIsTrimmedAndCaseInsensitive(): void
    {
        $this->setServerMode('  SWOOLE  ');

        $this->assertInstanceOf(SwooleHttpRunner::class, $this->runtime->getRunner($this->handler()));
    }

    public function testUnknownServerModeThrowsInvalidArgumentException(): void
    {
        $this->setServerMode('unknown-mode');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown SERVER_MODE "unknown-mode", expected one of: php, swoole, frankenphp');

        $this->runtime->getRunner($this->handler());
    }

    public function testFrankenphpModeWithoutFrankenPhpThrowsRuntimeException(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            $this->markTestSkipped('当前运行在 FrankenPHP worker 模式，frankenphp_handle_request() 存在');
        }

        $this->setServerMode('frankenphp');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SERVER_MODE=frankenphp 需要在 FrankenPHP worker 模式下运行（frankenphp_handle_request() 不可用）');

        $this->runtime->getRunner($this->handler());
    }

    public function testFrankenphpModeIsCheckedBeforePsr17FactoriesAreRequired(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            $this->markTestSkipped('当前运行在 FrankenPHP worker 模式，frankenphp_handle_request() 存在');
        }

        // 容器里没有 PSR-17 工厂时，也要先说明"不在 FrankenPHP worker 模式"，
        // 而不是先失败在 "PSR-17 factories are not available" 上
        $project = TempProject::create();
        $runtime = $project->runtime();

        $this->setServerMode('frankenphp');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('SERVER_MODE=frankenphp 需要在 FrankenPHP worker 模式下运行');

            $runtime->getRunner($this->handler());
        } finally {
            $project->cleanup();
        }
    }

    /**
     * SERVER_MODE 未设置时，FRANKENPHP_WORKER 自动识别路径也必须前置失败，
     * 而不是等到 run() 才报 frankenphp_handle_request() is not available.
     */
    public function testFrankenPhpWorkerAutoDetectionThrowsBeforePsr17FactoriesAreRequired(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            $this->markTestSkipped('当前运行在 FrankenPHP worker 模式，frankenphp_handle_request() 存在');
        }

        // 容器里没有 PSR-17 工厂：失败必须发生在创建请求构造器之前
        $project = TempProject::create();
        $runtime = $project->runtime();

        $this->setServerMode('');
        $this->setFrankenPhpWorker(true);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('FRANKENPHP_WORKER=1 需要在 FrankenPHP worker 模式下运行（frankenphp_handle_request() 不可用）');

            $runtime->getRunner($this->handler());
        } finally {
            $this->setFrankenPhpWorker(false);
            $project->cleanup();
        }
    }

    public function testFrankenPhpWorkerAutoDetectionErrorMessageMatchesTheExplicitModePath(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            $this->markTestSkipped('当前运行在 FrankenPHP worker 模式，frankenphp_handle_request() 存在');
        }

        // 两条进入 FrankenPHP 模式的路径错误信息同款（仅触发方式前缀不同）
        $this->setServerMode('');
        $this->setFrankenPhpWorker(true);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('FRANKENPHP_WORKER=1 需要在 FrankenPHP worker 模式下运行');

            $this->runtime->getRunner($this->handler());
        } finally {
            $this->setFrankenPhpWorker(false);
        }
    }

    public function testFrankenPhpWorkerAutoDetectionStillWorksWhenTheFunctionExists(): void
    {
        if (!function_exists('frankenphp_handle_request')) {
            $this->markTestSkipped('需要 FrankenPHP worker 模式，frankenphp_handle_request() 不存在');
        }

        $this->setServerMode('');
        $this->setFrankenPhpWorker(true);

        try {
            $this->assertInstanceOf(FrankenPhpWorkerRunner::class, $this->runtime->getRunner($this->handler()));
        } finally {
            $this->setFrankenPhpWorker(false);
        }
    }

    public function testFrankenPhpWorkerRunnerRequiresTheFrankenPhpFunction(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            $this->markTestSkipped('当前运行在 FrankenPHP worker 模式，frankenphp_handle_request() 存在');
        }

        $runner = new FrankenPhpWorkerRunner($this->handler(), $this->requestCreator());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('frankenphp_handle_request() is not available');

        $runner->run();
    }

    public function testConsoleApplicationIsDelegatedToSymfonyRuntime(): void
    {
        $this->setServerMode('php');

        $runner = $this->runtime->getRunner(new SymfonyConsoleApplication('demo'));

        $this->assertInstanceOf(ConsoleApplicationRunner::class, $runner);
    }

    public function testNullApplicationIsDelegatedToSymfonyRuntime(): void
    {
        $this->setServerMode('php');

        $runner = $this->runtime->getRunner(null);

        $this->assertInstanceOf(ClosureRunner::class, $runner);
    }

    public function testServerModeIsIgnoredForNonRequestHandlerApplication(): void
    {
        // 非 PSR-15 应用走 Symfony Runtime，SERVER_MODE 不参与判断
        $this->setServerMode('unknown-mode');

        $runner = $this->runtime->getRunner(new SymfonyConsoleApplication('demo'));

        $this->assertInstanceOf(ConsoleApplicationRunner::class, $runner);
    }

    private function setServerMode(?string $mode): void
    {
        unset($_ENV['SERVER_MODE'], $_SERVER['SERVER_MODE']);
        if (null === $mode) {
            putenv('SERVER_MODE');

            return;
        }
        putenv('SERVER_MODE='.$mode);
    }

    /**
     * FrankenPHP worker 自动识别开关（Runtime 从 $_SERVER/$_ENV 读取）.
     */
    private function setFrankenPhpWorker(bool $enabled): void
    {
        if ($enabled) {
            $_SERVER['FRANKENPHP_WORKER'] = '1';
            $_ENV['FRANKENPHP_WORKER'] = '1';

            return;
        }
        unset($_SERVER['FRANKENPHP_WORKER'], $_ENV['FRANKENPHP_WORKER']);
    }

    private function handler(): RequestHandlerInterface
    {
        return new class() implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }

    private function requestCreator(): ServerRequestCreator
    {
        $psr17 = new Psr17Factory();

        return new ServerRequestCreator($psr17, $psr17, $psr17, $psr17);
    }
}
