<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\di\attribute\Component;
use kuiper\integration\web\fixtures\UserService;
use kuiper\integration\web\fixtures\ValidationService;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
// Fixtures
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 验证 Web 控制器文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class ControllerTest extends TestCase
{
    /**
     * 测试 ControllerInterface 接口存在.
     */
    public function testControllerInterfaceExists(): void
    {
        $this->assertTrue(interface_exists(ControllerInterface::class));

        $reflection = new \ReflectionClass(ControllerInterface::class);
        $this->assertTrue($reflection->hasMethod('initialize'));
        $this->assertTrue($reflection->hasMethod('withRequest'));
        $this->assertTrue($reflection->hasMethod('withResponse'));
        $this->assertTrue($reflection->hasMethod('getResponse'));
    }

    /**
     * 测试 AbstractController 基类.
     */
    public function testAbstractController(): void
    {
        $this->assertTrue(class_exists(AbstractController::class));

        // 创建控制器实例
        $controller = new class extends AbstractController {
            #[GetMapping('/')]
            public function index(): string
            {
                return 'Hello';
            }
        };

        $this->assertInstanceOf(AbstractController::class, $controller);
        $this->assertInstanceOf(ControllerInterface::class, $controller);

        // 测试请求对象设置
        $requestFactory = new ServerRequestFactory();
        $request = $requestFactory->createServerRequest('GET', '/');

        $controllerWithRequest = $controller->withRequest($request);
        $this->assertInstanceOf(AbstractController::class, $controllerWithRequest);

        // 测试响应对象设置
        $responseFactory = new ResponseFactory();
        $response = $responseFactory->createResponse(200);

        $controllerWithResponse = $controller->withResponse($response);
        $this->assertInstanceOf(AbstractController::class, $controllerWithResponse);
    }

    /**
     * 测试基本控制器结构.
     */
    public function testBasicControllerStructure(): void
    {
        $controller = new WebDocControllerHomeController();

        $this->assertInstanceOf(WebDocControllerHomeController::class, $controller);

        // 测试 index 方法
        $result = $controller->index();
        $this->assertEquals('Welcome to Kuiper!', $result);

        // 测试 about 方法
        $result = $controller->about();
        $this->assertIsArray($result);
        $this->assertEquals('Kuiper Framework', $result['name']);
        $this->assertEquals('1.0.0', $result['version']);
    }

    /**
     * 测试控制器使用 AbstractController 基类.
     */
    public function testControllerWithAbstractController(): void
    {
        $controller = new WebDocBaseController();

        $this->assertInstanceOf(AbstractController::class, $controller);

        // 设置请求对象
        $requestFactory = new ServerRequestFactory();
        $request = $requestFactory->createServerRequest('GET', '/test-path');
        $controller = $controller->withRequest($request);

        // 测试 index 方法
        $result = $controller->index();
        $this->assertStringContainsString('/test-path', $result);

        // 设置响应对象
        $responseFactory = new ResponseFactory();
        $response = $responseFactory->createResponse(200);
        $controller = $controller->withResponse($response);

        // 测试 info 方法
        $result = $controller->info();
        $this->assertIsArray($result);
        $this->assertArrayHasKey('headers', $result);
    }

    /**
     * 测试控制器初始化方法.
     */
    public function testControllerInitializeMethod(): void
    {
        $controller = new WebDocBaseController();

        // initialize 方法返回 null（继续执行）
        $result = $controller->initialize();
        $this->assertNull($result);
    }

    /**
     * 测试依赖注入控制器.
     */
    public function testDependencyInjectionController(): void
    {
        $userService = new UserService();
        $emailService = new WebDocEmailService();
        $controller = new WebDocControllerUserController($userService, $emailService);

        $this->assertInstanceOf(WebDocControllerUserController::class, $controller);

        // 测试 show 方法
        $result = $controller->show(1);
        $this->assertIsArray($result);
        $this->assertEquals(1, $result['id']);

        // 测试 sendEmail 方法
        $result = $controller->sendEmail(1);
        $this->assertIsArray($result);
        $this->assertTrue($result['sent']);
    }

    /**
     * 测试路径参数控制器.
     */
    public function testPathParameterController(): void
    {
        $controller = new WebDocControllerUserShowController();

        $result = $controller->show(123);
        $this->assertIsArray($result);
        $this->assertEquals(123, $result['user_id']);
    }

    /**
     * 测试查询参数控制器.
     */
    public function testQueryParameterController(): void
    {
        $controller = new WebDocSearchController();

        // 创建带查询参数的请求
        $requestFactory = new ServerRequestFactory();
        $request = $requestFactory->createServerRequest('GET', '/search?q=kuiper&page=2&limit=20');
        $request = $request->withQueryParams([
            'q' => 'kuiper',
            'page' => '2',
            'limit' => '20',
        ]);

        $result = $controller->search($request);

        $this->assertIsArray($result);
        $this->assertEquals('kuiper', $result['query']);
        $this->assertEquals(2, $result['page']);
        $this->assertEquals(20, $result['limit']);
    }

    /**
     * 测试 POST 数据处理控制器.
     */
    public function testPostDataController(): void
    {
        $controller = new WebDocFormController();

        // 创建 POST 请求
        $requestFactory = new ServerRequestFactory();
        $request = $requestFactory->createServerRequest('POST', '/submit');
        $request = $request->withParsedBody([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $result = $controller->submit($request);

        $this->assertIsArray($result);
        $this->assertEquals('John Doe', $result['name']);
        $this->assertEquals('john@example.com', $result['email']);
    }

    /**
     * 测试 Header 控制器.
     */
    public function testHeaderController(): void
    {
        $controller = new WebDocHeaderController();

        // 创建带 Header 的请求
        $requestFactory = new ServerRequestFactory();
        $request = $requestFactory->createServerRequest('GET', '/info');
        $request = $request->withHeader('User-Agent', 'PHPUnit Test');
        $request = $request->withHeader('Accept-Language', 'en-US');

        $result = $controller->info($request);

        $this->assertIsArray($result);
        $this->assertEquals('PHPUnit Test', $result['user_agent']);
        $this->assertEquals('en-US', $result['accept_language']);
        $this->assertIsArray($result['all_headers']);
    }

    /**
     * 测试响应类型控制器.
     */
    public function testResponseTypeController(): void
    {
        $controller = new WebDocResponseTypeController();

        // 测试字符串响应
        $result = $controller->stringResponse();
        $this->assertIsString($result);
        $this->assertEquals('Plain text response', $result);

        // 测试 JSON 响应
        $result = $controller->jsonResponse();
        $this->assertIsArray($result);
        $this->assertEquals('success', $result['status']);
    }

    /**
     * 测试完整的用户控制器.
     */
    public function testCompleteUserController(): void
    {
        $userService = new UserService();
        $validationService = new ValidationService();
        $controller = new WebDocCompleteUserController($userService, $validationService);

        // 测试列表方法
        $requestFactory = new ServerRequestFactory();
        $request = $requestFactory->createServerRequest('GET', '/users?page=1&limit=10');
        $request = $request->withQueryParams(['page' => 1, 'limit' => 10]);

        $result = $controller->index($request);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('meta', $result);

        // 测试显示单个用户
        $result = $controller->show(1);
        $this->assertIsArray($result);
        $this->assertEquals(1, $result['id']);

        // 测试创建用户
        $request = $requestFactory->createServerRequest('POST', '/users');
        $request = $request->withParsedBody([
            'name' => 'John',
            'email' => 'john@example.com',
            'password' => 'password123',
        ]);
        $result = $controller->create($request);
        $this->assertIsArray($result);
        $this->assertEquals('John', $result['name']);

        // 测试更新用户
        $request = $requestFactory->createServerRequest('PUT', '/users/1');
        $request = $request->withParsedBody(['name' => 'Jane']);
        $result = $controller->update(1, $request);
        $this->assertIsArray($result);
        $this->assertEquals('Jane', $result['name']);

        // 测试删除用户
        $result = $controller->delete(1);
        $this->assertIsArray($result);
        $this->assertTrue($result['deleted']);
    }

    /**
     * 测试控制器属性.
     */
    public function testControllerAttributes(): void
    {
        $reflection = new \ReflectionClass(WebDocControllerHomeController::class);

        // 验证 Controller 属性
        $controllerAttrs = $reflection->getAttributes(Controller::class);
        $this->assertNotEmpty($controllerAttrs);

        // 验证 Component 属性
        $componentAttrs = $reflection->getAttributes(Component::class);
        $this->assertNotEmpty($componentAttrs);
    }

    /**
     * 测试返回一致的响应格式.
     */
    public function testConsistentResponseFormat(): void
    {
        $controller = new WebDocApiController();

        // 测试成功响应 - 通过 public 方法间接测试
        $result = $controller->show(1);
        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertEquals(['id' => 1, 'name' => 'Test'], $result['data']);
    }
}

// ==================== 文档示例控制器类 ====================

#[Controller]
#[Component]
class WebDocControllerHomeController
{
    #[GetMapping('/')]
    public function index(): string
    {
        return 'Welcome to Kuiper!';
    }

    #[GetMapping('/about')]
    public function about(): array
    {
        return [
            'name' => 'Kuiper Framework',
            'version' => '1.0.0',
        ];
    }
}

#[Controller]
#[Component]
class WebDocBaseController extends AbstractController
{
    #[GetMapping('/')]
    public function index(): string
    {
        $request = $this->getRequest();
        $uri = $request->getUri();

        return sprintf('Hello from %s', $uri->getPath());
    }

    #[GetMapping('/info')]
    public function info(): array
    {
        $response = $this->getResponse();
        $headers = $response->getHeaders();

        return ['headers' => $headers];
    }

    public function initialize(): ?ResponseInterface
    {
        return null;
    }
}

class WebDocEmailService
{
    public function sendWelcomeEmail(array $user): void
    {
        // 发送邮件逻辑
    }
}

#[Controller]
#[Component]
class WebDocControllerUserController
{
    public function __construct(
        private UserService $userService,
        private WebDocEmailService $emailService,
    ) {
    }

    #[GetMapping('/users/{id}')]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }

    #[GetMapping('/users/{id}/email')]
    public function sendEmail(int $id): array
    {
        $user = $this->userService->find($id);
        $this->emailService->sendWelcomeEmail($user);

        return ['sent' => true];
    }
}

#[Controller]
#[Component]
class WebDocControllerUserShowController
{
    #[GetMapping('/users/{id}')]
    public function show(int $id): array
    {
        return ['user_id' => $id];
    }
}

#[Controller]
#[Component]
class WebDocSearchController
{
    #[GetMapping('/search')]
    public function search(ServerRequestInterface $request): array
    {
        $query = $request->getQueryParams()['q'] ?? '';
        $params = $request->getQueryParams();

        return [
            'query' => $query,
            'page' => $params['page'] ?? 1,
            'limit' => $params['limit'] ?? 10,
        ];
    }
}

#[Controller]
#[Component]
class WebDocFormController
{
    #[PostMapping('/submit')]
    public function submit(ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        return [
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
        ];
    }
}

#[Controller]
#[Component]
class WebDocHeaderController
{
    #[GetMapping('/info')]
    public function info(ServerRequestInterface $request): array
    {
        $userAgent = $request->getHeaderLine('User-Agent');
        $headers = $request->getHeaders();

        return [
            'user_agent' => $userAgent,
            'accept_language' => $request->getHeaderLine('Accept-Language'),
            'all_headers' => array_keys($headers),
        ];
    }
}

#[Controller]
#[Component]
class WebDocResponseTypeController
{
    #[GetMapping('/string')]
    public function stringResponse(): string
    {
        return 'Plain text response';
    }

    #[GetMapping('/json')]
    public function jsonResponse(): array
    {
        return [
            'status' => 'success',
            'data' => ['message' => 'Hello'],
        ];
    }
}

#[Controller]
#[Component]
class WebDocCompleteUserController extends AbstractController
{
    public function __construct(
        private UserService $userService,
        private ValidationService $validationService,
    ) {
    }

    public function initialize(): ?ResponseInterface
    {
        return null;
    }

    #[GetMapping('/users')]
    public function index(ServerRequestInterface $request): array
    {
        $page = (int) ($request->getQueryParams()['page'] ?? 1);
        $limit = (int) ($request->getQueryParams()['limit'] ?? 10);

        $users = $this->userService->paginate($page, $limit);

        return [
            'data' => $users,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => count($users),
            ],
        ];
    }

    #[GetMapping('/users/{id}')]
    public function show(int $id): array
    {
        return $this->userService->find($id);
    }

    #[PostMapping('/users')]
    public function create(ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        $errors = $this->validationService->validate($data, [
            'name' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|min:8',
        ]);

        if (!empty($errors)) {
            return ['errors' => $errors];
        }

        return $this->userService->create($data);
    }

    #[PutMapping('/users/{id}')]
    public function update(int $id, ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        return $this->userService->update($id, $data);
    }

    #[DeleteMapping('/users/{id}')]
    public function delete(int $id): array
    {
        $deleted = $this->userService->delete($id);

        return ['deleted' => $deleted];
    }
}

#[Controller]
#[Component]
class WebDocApiController extends AbstractController
{
    protected function success(array $data): array
    {
        return [
            'success' => true,
            'data' => $data,
        ];
    }

    protected function error(string $message): array
    {
        return [
            'success' => false,
            'error' => $message,
        ];
    }

    #[GetMapping('/users/{id}')]
    public function show(int $id): array
    {
        $user = ['id' => $id, 'name' => 'Test'];

        if (!$user) {
            return $this->error('User not found');
        }

        return $this->success($user);
    }
}
