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

use kuiper\helper\ConfigInterface;
use kuiper\runtime\fixtures\AutoConfiguration;
use kuiper\runtime\fixtures\TempProject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;

/**
 * Runtime 的容器构建：配置加载、合并与自动装配顺序.
 */
class RuntimeContainerTest extends TestCase
{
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
        AutoConfiguration::$invocations = 0;
    }

    protected function tearDown(): void
    {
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

    public function testBuildContainerReturnsPsr11Container(): void
    {
        $project = $this->project();

        try {
            $container = $project->runtime()->buildContainer();

            $this->assertInstanceOf(ContainerInterface::class, $container);
        } finally {
            $project->cleanup();
        }
    }

    public function testGetContainerIsCached(): void
    {
        $project = $this->project();

        try {
            $runtime = $project->runtime();

            $this->assertSame($runtime->getContainer(), $runtime->getContainer());
        } finally {
            $project->cleanup();
        }
    }

    public function testBuildContainerReturnsANewContainerEveryTime(): void
    {
        $project = $this->project();

        try {
            $runtime = $project->runtime();

            $this->assertNotSame($runtime->buildContainer(), $runtime->buildContainer());
            $this->assertNotSame($runtime->getContainer(), $runtime->buildContainer());
        } finally {
            $project->cleanup();
        }
    }

    public function testMissingConfigFileFallsBackToDefaults(): void
    {
        $project = $this->project();

        try {
            $config = $this->configOf($project);

            // src/config.php 不存在时使用内置默认值
            $this->assertSame('app', $config->get('application.name'));
            $this->assertSame('test', $config->get('application.env'));
            $this->assertSame($project->dir(), $config->get('application.base_path'));
        } finally {
            $project->cleanup();
        }
    }

    public function testApplicationConfigIsMergedWithDefaults(): void
    {
        $project = $this->project([
            'config' => [
                'application' => [
                    'name' => 'from-config',
                    'custom' => 'custom-value',
                ],
            ],
        ]);

        try {
            $config = $this->configOf($project);

            // config.php 覆盖同名键，其余 application.* 保留默认值
            $this->assertSame('from-config', $config->get('application.name'));
            $this->assertSame('test', $config->get('application.env'));
            $this->assertSame('custom-value', $config->get('application.custom'));
        } finally {
            $project->cleanup();
        }
    }

    public function testAutoConfigurationFromComposerJsonIsApplied(): void
    {
        $project = $this->project([
            'extra' => [
                'kuiper' => [
                    'configuration' => ['kuiper\web\HttpMessageFactoryConfiguration'],
                ],
            ],
        ]);

        try {
            $container = $project->runtime()->getContainer();

            $this->assertInstanceOf(ServerRequestFactoryInterface::class, $container->get(ServerRequestFactoryInterface::class));
        } finally {
            $project->cleanup();
        }
    }

    public function testExplicitContainerConfigIsApplied(): void
    {
        $project = $this->project([
            'container' => [
                'configuration' => ['kuiper\runtime\fixtures\ExplicitConfiguration'],
            ],
        ]);

        try {
            $container = $project->runtime()->getContainer();

            $this->assertSame('explicit', $container->get('shared'));
        } finally {
            $project->cleanup();
        }
    }

    public function testExplicitConfigurationOverridesAutoConfiguration(): void
    {
        // 自动装配清单在前，应用显式清单在后 —— 应用可以覆盖框架默认
        $project = $this->project([
            'extra' => [
                'kuiper' => [
                    'configuration' => [
                        'kuiper\web\HttpMessageFactoryConfiguration',
                        'kuiper\runtime\fixtures\AutoConfiguration',
                    ],
                ],
            ],
            'container' => [
                'configuration' => ['kuiper\runtime\fixtures\ExplicitConfiguration'],
            ],
        ]);

        try {
            $container = $project->runtime()->getContainer();

            $this->assertSame('explicit', $container->get('shared'));
        } finally {
            $project->cleanup();
        }
    }

    public function testConfigurationListedTwiceIsRegisteredOnce(): void
    {
        $project = $this->project([
            'extra' => [
                'kuiper' => [
                    'configuration' => ['kuiper\runtime\fixtures\AutoConfiguration'],
                ],
            ],
            'container' => [
                'configuration' => ['kuiper\runtime\fixtures\AutoConfiguration'],
            ],
        ]);

        try {
            $project->runtime()->getContainer();

            $this->assertSame(1, AutoConfiguration::$invocations);
        } finally {
            $project->cleanup();
        }
    }

    /**
     * @param array{
     *     extra?: array<string, mixed>,
     *     config?: array<string, mixed>,
     *     container?: array<string, mixed>,
     * } $options
     */
    private function project(array $options = []): TempProject
    {
        return TempProject::create($options);
    }

    private function configOf(TempProject $project): ConfigInterface
    {
        return $project->runtime()->getContainer()->get(ConfigInterface::class);
    }
}
