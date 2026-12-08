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

namespace kuiper\web\test\controller;

use DI\ContainerBuilder;
use kuiper\di\BeanAwareInjection;
use kuiper\di\ContainerBuilderInterface;
use kuiper\helper\Config;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use kuiper\web\exception\ViewException;
use kuiper\web\view\LazyView;
use kuiper\web\view\PhpView;
use kuiper\web\view\ViewAwareInterface;
use kuiper\web\view\ViewInterface;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * 视图注入回归（TODO #56）.
 *
 * v0.9 的 `WebConfiguration` 只给实现了 `ViewAwareInterface` 的组件注入视图，
 * 而框架 AbstractController 此前没有实现该接口：下游自定义基类若也没实现，
 * 视图静默不注入，`render()` / `$this->view` 运行期抛错（HTTP 500）。
 *
 * 同时验证注入的是 LazyView 占位：真实视图延迟到首次 render 才解析，
 * API 形态应用（未配置模板目录）不会在控制器创建期因构造 Twig 环境而启动失败。
 */
class ViewInjectionTest extends TestCase
{
    private string $viewDir;

    protected function setUp(): void
    {
        $this->viewDir = sys_get_temp_dir().'/kuiper-view-injection-'.bin2hex(random_bytes(4));
        mkdir($this->viewDir, 0775, true);
        file_put_contents($this->viewDir.'/hello.php', 'Hello, <?= htmlspecialchars($name) ?>!');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->viewDir.'/*.php') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->viewDir);
    }

    public function testAbstractControllerImplementsViewAwareInterface(): void
    {
        $this->assertTrue(
            is_a(AbstractController::class, ViewAwareInterface::class, true),
            '框架基类 AbstractController 必须实现 ViewAwareInterface，否则视图不会注入'
        );
    }

    /**
     * 经 WebConfiguration 注册的 BeanAware 注入：继承 AbstractController 的控制器
     * 自动拿到视图（LazyView 延迟解析占位），首次渲染时才构造真实视图.
     */
    public function testWebConfigurationInjectsLazyViewIntoControllerSubclass(): void
    {
        $injections = [];
        $builder = $this->createMock(ContainerBuilderInterface::class);
        $builder->method('addBeanAwareInjection')->willReturnCallback(
            static function (BeanAwareInjection $injection) use ($builder, &$injections) {
                $injections[] = $injection;

                return $builder;
            }
        );

        $configuration = new WebConfiguration();
        $configuration->setConfig(Config::create());
        $configuration->setContainerBuilder($builder);
        $configuration->getDefinitions();

        $this->assertNotEmpty($injections, 'WebConfiguration 应注册 BeanAware 注入');
        $injection = $injections[0];
        $this->assertTrue($injection->match(RenderingController::class));

        $definition = new \DI\Definition\ObjectDefinition(RenderingController::class);
        $injection->inject($definition);
        $methodInjections = array_values($definition->getMethodInjections());
        $this->assertCount(1, $methodInjections);
        $this->assertSame('setView', $methodInjections[0]->getMethodName());

        $containerBuilder = new ContainerBuilder();
        // 载入 WebConfiguration 的完整定义（含 LazyView::class），再覆盖测试视图
        $containerBuilder->addDefinitions($configuration->getDefinitions());
        $containerBuilder->addDefinitions([
            ViewInterface::class => new PhpView($this->viewDir),
            RenderingController::class => $definition,
        ]);
        $container = $containerBuilder->build();

        $controller = $container->get(RenderingController::class);
        $this->assertInstanceOf(LazyView::class, $controller->injectedView(), '注入的应是延迟解析占位');

        // withRequest/withResponse 由 ControllerInvocationStrategy 在调用前注入，
        // 这里直接补上响应以便断言 render 输出
        $response = $controller->withResponse(new \Laminas\Diactoros\Response())->renderHello('Alice');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Hello, Alice!', (string) $response->getBody());
    }

    /**
     * 容器里没有 ViewInterface bean 时，注入的 LazyView 首次渲染抛可读异常
     * （而不是 "Call to a member function render() on null"）.
     */
    public function testRenderWithoutViewThrowsReadableViewException(): void
    {
        $controller = (new RenderingController())->withResponse(new \Laminas\Diactoros\Response());

        $this->expectException(ViewException::class);
        $this->expectExceptionMessageMatches('/ViewAwareInterface/');
        $this->expectExceptionMessageMatches('/AbstractController/');

        $controller->renderHello('Alice');
    }
}

/**
 * 继承框架基类但「没有」显式 implements ViewAwareInterface：
 * 修复后靠基类默认实现获得视图注入能力（这正是 weixin-platform 的形态）.
 */
class RenderingController extends AbstractController
{
    use ControllerTrait;

    public function renderHello(string $name): ResponseInterface
    {
        return $this->render('hello', ['name' => $name]);
    }

    public function injectedView(): ViewInterface
    {
        return $this->getView();
    }
}
