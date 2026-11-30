<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\di\BeanAwareInjection;
use kuiper\di\ContainerBuilder;
use kuiper\di\ContainerBuilderInterface;
use kuiper\helper\Config;
use kuiper\integration\web\fixtures\view\ViewAwareController;
use kuiper\logger\LoggerConfiguration;
use kuiper\web\view\ViewAwareInterface;
use kuiper\web\view\ViewInterface;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 实现了 ViewAwareInterface 的控制器由容器注入视图.
 *
 * 文档里的写法是「控制器 extends AbstractController + use ControllerTrait」，然后直接调用
 * `$this->render()`，视图必须由容器注入，控制器里不需要自己 new.
 */
class ViewAwareControllerTest extends TestCase
{
    private string $tmpDir;

    private string $viewDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/kuiper-view-aware-'.bin2hex(random_bytes(4));
        $this->viewDir = $this->tmpDir.'/views';
        mkdir($this->viewDir, 0777, true);
        file_put_contents($this->viewDir.'/hello.php', 'Hello, <?= $__helpers::e($name) ?>');
    }

    protected function tearDown(): void
    {
        foreach ([$this->tmpDir.'/logs', $this->viewDir] as $dir) {
            foreach ((array) glob($dir.'/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            @rmdir($dir);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function testContainerInjectsViewIntoController(): void
    {
        $container = $this->createContainer();
        /** @var ViewAwareController $controller */
        $controller = $container->get(ViewAwareController::class);

        $view = (new \ReflectionProperty($controller, 'view'))->getValue($controller);
        $this->assertInstanceOf(ViewInterface::class, $view);
        $this->assertSame($container->get(ViewInterface::class), $view);
    }

    public function testControllerRendersTemplateThroughWebHandler(): void
    {
        $container = $this->createContainer();
        $response = $container->get(RequestHandlerInterface::class)->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/view-aware')
        );

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Hello, World', (string) $response->getBody());
    }

    public function testGetDefinitionsRegistersViewAwareInjection(): void
    {
        $builder = $this->createMock(ContainerBuilderInterface::class);
        $builder->expects($this->once())
            ->method('addBeanAwareInjection')
            ->with($this->callback(static fn ($injection): bool => $injection instanceof BeanAwareInjection
                && ViewAwareInterface::class === $injection->getInterfaceName()
                && $injection->match(ViewAwareController::class)));

        $configuration = new WebConfiguration();
        $configuration->setConfig(Config::create(['application' => ['base_path' => sys_get_temp_dir()]]));
        $configuration->setContainerBuilder($builder);

        $this->assertArrayHasKey(ViewInterface::class, $configuration->getDefinitions());
    }

    /**
     * 用 WebConfiguration 构建容器：PHP 视图，模板目录是上面的临时目录.
     *
     * 日志写到临时目录，不让 Web 的错误处理、访问日志中间件去写项目的 logs/.
     */
    private function createContainer(): ContainerInterface
    {
        $config = Config::create([
            'application' => [
                'name' => 'view-aware-test',
                'base_path' => $this->tmpDir,
                'logging' => [
                    'path' => $this->tmpDir.'/logs',
                ],
                'web' => [
                    'view' => [
                        'engine' => 'php',
                        'path' => $this->viewDir,
                    ],
                ],
            ],
        ]);
        $classLoader = require __DIR__.'/../../../vendor/autoload.php';
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->componentScan(['kuiper\\integration\\web\\fixtures\\view']);
        $builder->addConfiguration(new LoggerConfiguration());
        $builder->addConfiguration(new WebConfiguration());
        $container = $builder->build();
        // 与 Runtime 一致：解析配置里的 {application.xxx} 占位符，
        // 否则访问日志会在当前目录创建名为 "{application.web.log_file}" 的文件
        $config->replacePlaceholder();

        return $container;
    }
}
