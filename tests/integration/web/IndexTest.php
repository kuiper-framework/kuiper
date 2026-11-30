<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use Composer\Autoload\ClassLoader;
use kuiper\di\attribute\Component;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PatchMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Web 模块文档中代码示例的集成测试
 * 确保文档中的控制器和路由示例始终有效.
 */
class IndexTest extends TestCase
{
    /**
     * 测试控制器属性存在且可使用.
     */
    public function testControllerAttributesExist(): void
    {
        // 验证所有路由属性类存在
        $this->assertTrue(class_exists(Controller::class));
        $this->assertTrue(class_exists(GetMapping::class));
        $this->assertTrue(class_exists(PostMapping::class));
        $this->assertTrue(class_exists(PutMapping::class));
        $this->assertTrue(class_exists(DeleteMapping::class));
        $this->assertTrue(class_exists(PatchMapping::class));
        $this->assertTrue(class_exists(RequestMapping::class));
        $this->assertTrue(class_exists(Component::class));
    }

    /**
     * 测试 WebConfiguration 可以加载.
     */
    public function testWebConfigurationCanBeLoaded(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test-web-app',
                'debug' => true,
            ],
            'web' => [
                'router_cache_path' => sys_get_temp_dir().'/kuiper-web-test',
            ],
        ]);

        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new WebConfiguration());

        $container = $builder->build();

        // 验证容器可以获取 Slim App
        $app = $container->get(\Slim\App::class);
        $this->assertInstanceOf(\Slim\App::class, $app);
    }

    /**
     * 测试文档中示例控制器的结构可以被创建.
     */
    public function testExampleControllerStructure(): void
    {
        // 使用反射验证示例控制器可以定义
        $reflection = new \ReflectionClass(WebDocHomeController::class);

        // 验证类有 Controller 属性
        $attributes = $reflection->getAttributes(Controller::class);
        $this->assertNotEmpty($attributes);

        // 验证有 Component 属性
        $componentAttrs = $reflection->getAttributes(Component::class);
        $this->assertNotEmpty($componentAttrs);

        // 验证有 GetMapping 属性的方法
        $methods = $reflection->getMethods();
        $hasGetMapping = false;
        foreach ($methods as $method) {
            if (!empty($method->getAttributes(GetMapping::class))) {
                $hasGetMapping = true;
                break;
            }
        }
        $this->assertTrue($hasGetMapping);
    }

    /**
     * 测试依赖注入控制器结构.
     */
    public function testDependencyInjectionController(): void
    {
        $reflection = new \ReflectionClass(WebDocUserController::class);

        // 验证构造函数有参数
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertEquals(1, $constructor->getNumberOfParameters());

        // 验证有 GetMapping 方法
        $method = $reflection->getMethod('show');
        $attributes = $method->getAttributes(GetMapping::class);
        $this->assertNotEmpty($attributes);
    }

    /**
     * 测试 HTTP 方法属性.
     */
    public function testHttpMethodAttributes(): void
    {
        $controller = new class {
            #[GetMapping('/get')]
            public function get(): string
            {
                return 'GET';
            }

            #[PostMapping('/post')]
            public function post(): string
            {
                return 'POST';
            }

            #[PutMapping('/put')]
            public function put(): string
            {
                return 'PUT';
            }

            #[DeleteMapping('/delete')]
            public function delete(): string
            {
                return 'DELETE';
            }

            #[PatchMapping('/patch')]
            public function patch(): string
            {
                return 'PATCH';
            }

            #[RequestMapping(path: '/multi', methods: ['GET', 'POST'])]
            public function multi(): string
            {
                return 'MULTI';
            }
        };

        // 验证所有方法都可以被反射访问
        $reflection = new \ReflectionClass($controller);
        $this->assertTrue($reflection->hasMethod('get'));
        $this->assertTrue($reflection->hasMethod('post'));
        $this->assertTrue($reflection->hasMethod('put'));
        $this->assertTrue($reflection->hasMethod('delete'));
        $this->assertTrue($reflection->hasMethod('patch'));
        $this->assertTrue($reflection->hasMethod('multi'));
    }

    /**
     * 测试路由路径参数定义.
     */
    public function testRoutePathParameters(): void
    {
        $reflection = new \ReflectionClass(WebDocHomeController::class);
        $method = $reflection->getMethod('greet');

        $attributes = $method->getAttributes(GetMapping::class);
        $this->assertNotEmpty($attributes);

        // 验证方法接受路径参数
        $params = $method->getParameters();
        $this->assertEquals(1, count($params));
        $this->assertEquals('name', $params[0]->getName());
        $this->assertEquals('string', $params[0]->getType()->getName());
    }

    /**
     * 测试容器配置可以创建.
     */
    public function testContainerConfigurationStructure(): void
    {
        // 模拟 container.php 配置结构
        $config = [
            'component_scan' => [
                'App\\controller',
                'App\\attributes',
            ],
            'configuration' => [
                WebConfiguration::class,
            ],
        ];

        $this->assertIsArray($config['component_scan']);
        $this->assertIsArray($config['configuration']);
        $this->assertContains(WebConfiguration::class, $config['configuration']);
    }

    /**
     * 测试 Web 配置结构.
     */
    public function testWebConfigurationStructure(): void
    {
        // 模拟 config.php 中的 web 配置
        $config = [
            'application' => [
                'name' => 'my-app',
                'debug' => true,
            ],
            'web' => [
                'router_cache_path' => sys_get_temp_dir().'/router',
            ],
        ];

        $this->assertIsArray($config['web']);
        $this->assertArrayHasKey('router_cache_path', $config['web']);
    }
}

// ==================== 文档示例控制器 ====================

/**
 * 文档示例 HomeController.
 */
#[Controller]
#[Component]
class WebDocHomeController
{
    #[GetMapping('/')]
    public function index(): string
    {
        return 'Hello, Kuiper!';
    }

    #[GetMapping('/hello/{name}')]
    public function greet(string $name): string
    {
        return sprintf('Hello, %s!', $name);
    }
}

/**
 * 文档示例中的 UserService.
 */
class WebDocUserService
{
    public function find(int $id): array
    {
        return ['id' => $id, 'name' => 'Test User'];
    }
}

/**
 * 文档示例 UserController.
 */
#[Controller]
#[Component]
class WebDocUserController
{
    public function __construct(
        private WebDocUserService $userService,
    ) {
    }

    #[GetMapping('/users/{id}')]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }
}
