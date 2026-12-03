<?php

declare(strict_types=1);

namespace kuiper\runtime\tests;

use kuiper\runtime\fixtures\TempProject;
use kuiper\runtime\Runtime;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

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
        foreach (['APP_ENV', 'APP_DEBUG', 'KUIPER_DOTENV_PROBE', 'KUIPER_DOTENV_EXTRA'] as $key) {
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

    public function testMissingEnvFileIsSilentlySkipped(): void
    {
        // dotenv 成为硬依赖前的行为：项目无 .env 时静默跳过加载。
        // 0.9.4-RC5 回归：SymfonyRuntime 对缺失的主文件无条件 bootEnv() 抛
        // PathException，快速开始的操作顺序（先启动、后建 .env）直接开箱 Fatal
        $this->project = TempProject::create();

        $runtime = new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'error_handler' => false,
        ]);

        $this->assertArrayNotHasKey('KUIPER_DOTENV_PROBE', $_ENV);
        $this->assertArrayNotHasKey('KUIPER_DOTENV_PROBE', $_SERVER);
        // 启动引导完整走通：容器正常构建
        $this->assertInstanceOf(ContainerInterface::class, $runtime->getContainer());
    }

    public function testMissingExtraPathsAreSkipped(): void
    {
        // dotenv_extra_paths 中不存在的文件静默跳过；存在的文件照常加载
        $this->project = TempProject::create();
        file_put_contents($this->project->dir().'/.env', "KUIPER_DOTENV_PROBE=main\n");
        file_put_contents($this->project->dir().'/shared.env', "KUIPER_DOTENV_EXTRA=shared\n");

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'dotenv_extra_paths' => ['shared.env', 'does-not-exist.env'],
            'error_handler' => false,
        ]);

        $this->assertSame('main', $_ENV['KUIPER_DOTENV_PROBE'] ?? null);
        $this->assertSame('shared', $_ENV['KUIPER_DOTENV_EXTRA'] ?? null);
    }

    public function testAllExtraPathsMissingWithNoEnvFileIsSilentlySkipped(): void
    {
        // 主 .env 与全部 extra_paths 都不存在：不抛错、不加载
        $this->project = TempProject::create();

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'dotenv_extra_paths' => ['does-not-exist.env'],
            'error_handler' => false,
        ]);

        $this->assertArrayNotHasKey('KUIPER_DOTENV_EXTRA', $_ENV);
    }

    public function testMissingCustomDotenvPathIsTolerated(): void
    {
        // 显式 dotenv_path 指向不存在的文件：与默认 .env 同语义，静默跳过
        $this->project = TempProject::create();

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'dotenv_path' => 'config.env',
            'error_handler' => false,
        ]);

        $this->assertArrayNotHasKey('KUIPER_DOTENV_PROBE', $_ENV);
    }

    public function testDistFileIsLoadedWhenEnvFileMissing(): void
    {
        // symfony 原生兜底：.env 缺失但 .env.dist 存在时加载 dist（不该被误伤为跳过）
        $this->project = TempProject::create();
        file_put_contents($this->project->dir().'/.env.dist', "KUIPER_DOTENV_PROBE=from-dist\n");

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'error_handler' => false,
        ]);

        $this->assertSame('from-dist', $_ENV['KUIPER_DOTENV_PROBE'] ?? null);
    }

    public function testCompiledEnvFileIsLoadedWhenEnvFileMissing(): void
    {
        // symfony 原生兜底：生产只部署 .env.local.php（编译优化文件）时不抛错、值生效
        $this->project = TempProject::create();
        file_put_contents($this->project->dir().'/.env.local.php', "<?php\n\nreturn ['KUIPER_DOTENV_PROBE' => 'compiled'];\n");

        new Runtime([
            'project_dir' => $this->project->dir(),
            'env' => 'dev',
            'debug' => false,
            'error_handler' => false,
        ]);

        $this->assertSame('compiled', $_ENV['KUIPER_DOTENV_PROBE'] ?? null);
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

        // 根 composer.json 只在 monorepo 布局存在（拆包仓没有「根包」概念）：
        // 有则守卫根包 require 覆盖子包并集，无则跳过
        $rootComposerJson = dirname(__DIR__, 2).'/composer.json';
        if (is_file($rootComposerJson)) {
            $root = json_decode(file_get_contents($rootComposerJson), true, 512, JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('symfony/dotenv', $root['require'], '根 composer.json 的 require 必须覆盖子包并集');
        }
    }
}
