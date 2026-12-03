<?php

declare(strict_types=1);

namespace kuiper\runtime\tests;

use kuiper\runtime\fixtures\TempProject;
use kuiper\runtime\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * Runtime 构造时的 .env 加载行为。
 *
 * 背景：symfony/runtime 只在 class_exists(Dotenv::class) 时加载 .env，否则用内部
 * MissingDotenv 占位类静默跳过。symfony/dotenv 曾经只是根包的 require-dev，
 * `composer install --no-dev` 的生产镜像装不到它，.env 静默失效、应用回落到
 * 各配置项默认值（无异常可依）。0.9.4 起 symfony/dotenv 是 kuiper/runtime 的
 * 硬依赖，.env 默认加载；这里同时锁住运行时行为与 composer.json 契约。
 */
class RuntimeDotenvTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $envBackup = [];

    /**
     * @var array<string, mixed>
     */
    private array $serverBackup = [];

    private ?TempProject $project = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Dotenv::bootEnv 会写 $_ENV/$_SERVER（含 APP_ENV/APP_DEBUG），
        // 只备份本测试涉及的键，tearDown 精确恢复，不污染进程环境
        foreach (['APP_ENV', 'APP_DEBUG', 'KUIPER_DOTENV_PROBE'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? null;
            $this->serverBackup[$key] = $_SERVER[$key] ?? null;
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if (null === $value) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        foreach ($this->serverBackup as $key => $value) {
            if (null === $value) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
        if (null !== $this->project) {
            $this->project->cleanup();
            $this->project = null;
        }
        parent::tearDown();
    }

    private function createProjectWithEnv(string $file = '.env', string $content = "KUIPER_DOTENV_PROBE=from-env-file\n"): TempProject
    {
        $project = TempProject::create();
        file_put_contents($project->dir().'/'.$file, $content);

        return $project;
    }

    public function testRuntimeLoadsDotenvByDefault(): void
    {
        $this->project = $this->createProjectWithEnv();

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'error_handler' => false,
        ]);

        // Dotenv::populate 同时写 $_ENV 与 $_SERVER
        $this->assertSame('from-env-file', $_ENV['KUIPER_DOTENV_PROBE'] ?? null);
        $this->assertSame('from-env-file', $_SERVER['KUIPER_DOTENV_PROBE'] ?? null);
    }

    public function testDisableDotenvSkipsEnvFile(): void
    {
        $this->project = $this->createProjectWithEnv();

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'disable_dotenv' => true,
            'error_handler' => false,
        ]);

        $this->assertArrayNotHasKey('KUIPER_DOTENV_PROBE', $_ENV);
        $this->assertArrayNotHasKey('KUIPER_DOTENV_PROBE', $_SERVER);
    }

    public function testCustomDotenvPathIsHonored(): void
    {
        $this->project = $this->createProjectWithEnv('config.env', "KUIPER_DOTENV_PROBE=custom-path\n");

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'dotenv_path' => 'config.env',
            'error_handler' => false,
        ]);

        $this->assertSame('custom-path', $_ENV['KUIPER_DOTENV_PROBE'] ?? null);
    }

    public function testComposerJsonDeclaresDotenvAsHardDependency(): void
    {
        // 行为用例（前三个）只能证明「当前进程装了 dotenv」——若 dotenv 回退为
        // require-dev，开发环境测试依然绿、生产 --no-dev 依然静默失效。
        // 这里直接锁 composer.json：kuiper/runtime 必须把 symfony/dotenv 声明在
        // require（约束与 symfony/runtime 对齐），根包 require 同步覆盖。
        $composer = json_decode(file_get_contents(dirname(__DIR__).'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('symfony/dotenv', $composer['require'], 'kuiper/runtime 的 require 必须声明 symfony/dotenv');
        $this->assertSame('^6.4 || ^7.4', $composer['require']['symfony/dotenv']);

        $root = json_decode(file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('symfony/dotenv', $root['require'], '根 composer.json 的 require 必须覆盖子包并集');
    }
}
