<?php

declare(strict_types=1);

namespace kuiper\web\test\middleware;

use kuiper\web\middleware\PreAuthorize;
use kuiper\web\security\AclInterface;
use kuiper\web\security\SecurityContext;
use kuiper\web\security\UserIdentity;
use kuiper\web\session\EphemeralSession;
use kuiper\web\test\WebTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpUnauthorizedException;

/**
 * PreAuthorize 中间件单元测试.
 *
 * 测试基于角色的访问控制中间件的功能。
 */
class PreAuthorizeTest extends WebTestCase
{
    use ProphecyTrait;

    /**
     * 创建带有用户会话的请求.
     *
     * @param UserIdentity|null $user 用户身份，null 表示未登录
     */
    private function createRequestWithUser(?UserIdentity $user): \Psr\Http\Message\ServerRequestInterface
    {
        $session = new EphemeralSession();
        if (null !== $user) {
            $session->set('auth', $user);
        }

        return $this->createServerRequest(
            serverParams: ['REMOTE_ADDR' => '127.0.0.1'],
            attributes: [SecurityContext::SESSION => $session]
        );
    }

    /**
     * 测试已授权用户通过必需权限验证.
     */
    public function testProcessWithAuthorizedUserPassesRequiredAuthorities(): void
    {
        // Arrange
        $user = $this->createMockUserIdentity(1, 'admin', ['admin']);
        $request = $this->createRequestWithUser($user);
        $response = $this->createResponse();
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $acl = $this->prophesize(AclInterface::class);
        // PermissionEvaluator calls isAllowed with role and authority strings
        $acl->isAllowed('admin', 'admin')->willReturn(true);

        $middleware = new PreAuthorize($acl->reveal(), ['admin'], []);

        // Act
        $result = $middleware->process($request, $handler);

        // Assert
        $this->assertSame($response, $result);
    }

    /**
     * 测试无权限用户抛出禁止访问异常.
     */
    public function testProcessWithUnauthorizedUserThrowsForbiddenException(): void
    {
        // Arrange
        $user = $this->createMockUserIdentity(1, 'user', ['user']);
        $request = $this->createRequestWithUser($user);
        $handler = $this->createMock(RequestHandlerInterface::class);

        $acl = $this->prophesize(AclInterface::class);
        // PermissionEvaluator calls isAllowed with role and authority strings
        $acl->isAllowed('user', 'admin')->willReturn(false);

        $middleware = new PreAuthorize($acl->reveal(), ['admin'], []);

        // Assert & Act
        $this->expectException(HttpForbiddenException::class);
        $middleware->process($request, $handler);
    }

    /**
     * 测试游客用户抛出未授权异常.
     */
    public function testProcessWithGuestUserThrowsUnauthorizedException(): void
    {
        // Arrange
        $request = $this->createRequestWithUser(null);
        $handler = $this->createMock(RequestHandlerInterface::class);

        $acl = $this->prophesize(AclInterface::class);

        $middleware = new PreAuthorize($acl->reveal(), ['admin'], []);

        // Assert & Act
        $this->expectException(HttpUnauthorizedException::class);
        $middleware->process($request, $handler);
    }

    /**
     * 测试任意权限验证通过（有一个匹配）.
     */
    public function testProcessWithAnyAuthoritiesOneMatchPasses(): void
    {
        // Arrange
        $user = $this->createMockUserIdentity(1, 'editor', ['editor']);
        $request = $this->createRequestWithUser($user);
        $response = $this->createResponse();
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $acl = $this->prophesize(AclInterface::class);
        // PermissionEvaluator calls isAllowed with role and authority strings
        // For any authorities, it checks each authority until one matches
        $acl->isAllowed('editor', 'admin')->willReturn(false);
        $acl->isAllowed('editor', 'editor')->willReturn(true);
        $acl->isAllowed('editor', 'user')->willReturn(false);

        $middleware = new PreAuthorize($acl->reveal(), [], ['admin', 'editor', 'user']);

        // Act
        $result = $middleware->process($request, $handler);

        // Assert
        $this->assertSame($response, $result);
    }

    /**
     * 测试空权限数组不进行验证.
     */
    public function testProcessWithEmptyAuthoritiesSkipsValidation(): void
    {
        // Arrange
        $user = $this->createMockUserIdentity();
        $request = $this->createRequestWithUser($user);
        $response = $this->createResponse();
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $acl = $this->prophesize(AclInterface::class);

        $middleware = new PreAuthorize($acl->reveal(), [], []);

        // Act
        $result = $middleware->process($request, $handler);

        // Assert
        $this->assertSame($response, $result);
        // 确保 ACL 未被调用
        $acl->isAllowed(Argument::cetera())->shouldNotHaveBeenCalled();
    }
}
