<?php

declare(strict_types=1);

namespace kuiper\web\test\security;

use kuiper\web\exception\UnauthorizedException;
use kuiper\web\security\Auth;
use kuiper\web\security\GenericUserIdentity;
use kuiper\web\security\UserIdentity;
use kuiper\web\session\SessionInterface;
use kuiper\web\test\WebTestCase;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Auth 类单元测试.
 *
 * 测试认证管理的核心功能，包括登录、登出、身份验证和会话管理。
 */
class AuthTest extends WebTestCase
{
    /**
     * 测试获取默认会话键.
     */
    public function testGetSessionKeyReturnsDefaultKey(): void
    {
        // Arrange
        $session = $this->createMockSession();
        $auth = new Auth($session);

        // Act
        $sessionKey = $auth->getSessionKey();

        // Assert
        $this->assertEquals('auth', $sessionKey);
    }

    /**
     * 测试获取自定义会话键.
     */
    public function testGetSessionKeyReturnsCustomKey(): void
    {
        // Arrange
        $session = $this->createMockSession();
        $customKey = 'custom_auth';
        $auth = new Auth($session, null, $customKey);

        // Act
        $sessionKey = $auth->getSessionKey();

        // Assert
        $this->assertEquals($customKey, $sessionKey);
    }

    /**
     * 测试成功获取已授权用户身份.
     */
    public function testGetIdentityWhenAuthorizedReturnsIdentity(): void
    {
        // Arrange
        $userIdentity = $this->createMockUserIdentity(1, 'test-user');

        $session = $this->createMock(SessionInterface::class);
        $session->method('has')
            ->with($this->equalTo('auth'))
            ->willReturn(true);
        $session->method('get')
            ->with($this->equalTo('auth'))
            ->willReturn($userIdentity);

        $auth = new Auth($session);

        // Act
        $identity = $auth->getIdentity();

        // Assert
        $this->assertSame($userIdentity, $identity);
    }

    /**
     * 测试未授权时获取身份抛出异常.
     */
    public function testGetIdentityWhenNotAuthorizedThrowsException(): void
    {
        // Arrange
        $session = $this->createMockSession();
        $auth = new Auth($session);

        // Assert & Act
        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessage('Current user was not authorized');

        $auth->getIdentity();
    }

    /**
     * 测试用户登录成功.
     *
     * 验证登录时：
     * 1. 会话 ID 被重新生成（防止会话固定攻击）
     * 2. 用户身份被保存到会话中
     */
    public function testLoginWithValidIdentity(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $userIdentity = $this->createMockUserIdentity(1, 'test-user', ['admin']);

        // 设置期望
        $session->expects($this->once())
            ->method('regenerateId')
            ->with($this->equalTo(true));
        $session->expects($this->once())
            ->method('set')
            ->with(
                $this->equalTo('auth'),
                $this->callback(function ($value) use ($userIdentity) {
                    return $value === $userIdentity || is_array($value);
                })
            );

        $auth = new Auth($session);

        // Act
        $auth->login($userIdentity);
    }

    /**
     * 测试登出并销毁会话.
     */
    public function testLogoutWithDestroySession(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())
            ->method('destroy');

        $auth = new Auth($session);

        // Act
        $auth->logout(true);
    }

    /**
     * 测试登出不销毁会话.
     */
    public function testLogoutWithoutDestroySession(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())
            ->method('set')
            ->with($this->equalTo('auth'), $this->equalTo(null));

        $auth = new Auth($session);

        // Act
        $auth->logout(false);
    }

    /**
     * 测试判断游客用户（未登录）.
     */
    public function testIsGuestWhenNotLoggedInReturnsTrue(): void
    {
        // Arrange
        $session = $this->createMockSession();
        $auth = new Auth($session);

        // Act
        $isGuest = $auth->isGuest();

        // Assert
        $this->assertTrue($isGuest);
    }

    /**
     * 测试判断已登录用户.
     */
    public function testIsGuestWhenLoggedInReturnsFalse(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $session->method('has')
            ->with($this->equalTo('auth'))
            ->willReturn(true);

        $auth = new Auth($session);

        // Act
        $isGuest = $auth->isGuest();

        // Assert
        $this->assertFalse($isGuest);
    }

    /**
     * 测试判断已授权用户.
     */
    public function testIsAuthorizedWhenLoggedInReturnsTrue(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $session->method('has')
            ->with($this->equalTo('auth'))
            ->willReturn(true);

        $auth = new Auth($session);

        // Act
        $isAuthorized = $auth->isAuthorized();

        // Assert
        $this->assertTrue($isAuthorized);
    }

    /**
     * 测试判断未授权用户.
     */
    public function testIsAuthorizedWhenNotLoggedInReturnsFalse(): void
    {
        // Arrange
        $session = $this->createMockSession();
        $auth = new Auth($session);

        // Act
        $isAuthorized = $auth->isAuthorized();

        // Assert
        $this->assertFalse($isAuthorized);
    }

    /**
     * 测试登录时将 UserIdentity 序列化为数组.
     */
    public function testLoginStoresIdentityAsArray(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $userIdentity = new GenericUserIdentity([
            'id' => 1,
            'username' => 'test-user',
            'authorities' => ['admin']
        ]);

        // 设置期望
        $session->expects($this->once())
            ->method('regenerateId')
            ->with($this->equalTo(true));
        $session->expects($this->once())
            ->method('set')
            ->with(
                $this->equalTo('auth'),
                $this->callback(function ($value) {
                    return is_array($value) && isset($value['_class']);
                })
            );

        $auth = new Auth($session);

        // Act
        $auth->login($userIdentity);
    }

    /**
     * 测试从数组反序列化 UserIdentity.
     */
    public function testGetIdentityDeserializesArray(): void
    {
        // Arrange
        $userIdentityData = [
            '_class' => GenericUserIdentity::class,
            'attributes' => [
                'id' => 1,
                'username' => 'test-user',
                'authorities' => ['admin']
            ]
        ];

        $session = $this->createMock(SessionInterface::class);
        $session->method('has')
            ->with($this->equalTo('auth'))
            ->willReturn(true);
        $session->method('get')
            ->with($this->equalTo('auth'))
            ->willReturn($userIdentityData);

        $auth = new Auth($session);

        // Act
        $identity = $auth->getIdentity();

        // Assert
        $this->assertInstanceOf(UserIdentity::class, $identity);
        $this->assertEquals('test-user', $identity->getUsername());
        $this->assertEquals(['admin'], $identity->getAuthorities());
    }

    /**
     * 测试向后兼容：会话中仍有对象时直接返回.
     */
    public function testGetIdentityWithLegacyObject(): void
    {
        // Arrange - legacy support when object is still in session
        $userIdentity = $this->createMockUserIdentity(1, 'test-user');

        $session = $this->createMock(SessionInterface::class);
        $session->method('has')
            ->with($this->equalTo('auth'))
            ->willReturn(true);
        $session->method('get')
            ->with($this->equalTo('auth'))
            ->willReturn($userIdentity);

        $auth = new Auth($session);

        // Act
        $identity = $auth->getIdentity();

        // Assert
        $this->assertSame($userIdentity, $identity);
    }

    /**
     * 测试无效会话数据抛出异常.
     */
    public function testInvalidSessionDataThrowsException(): void
    {
        // Arrange
        $session = $this->createMock(SessionInterface::class);
        $session->method('has')
            ->with($this->equalTo('auth'))
            ->willReturn(true);
        $session->method('get')
            ->with($this->equalTo('auth'))
            ->willReturn('invalid-string-data');

        $auth = new Auth($session);

        // Assert & Act
        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid session data');

        $auth->getIdentity();
    }

    /**
     * 测试 GenericUserIdentity 默认实现.
     */
    public function testGenericUserIdentity(): void
    {
        // Arrange
        $userIdentity = new GenericUserIdentity([
            'id' => 123,
            'username' => 'john.doe',
            'name' => 'John Doe',
            'authorities' => ['ROLE_USER', 'ROLE_ADMIN'],
            'email' => 'john@example.com'
        ]);

        // Act & Assert
        $this->assertEquals('john.doe', $userIdentity->getUsername());
        $this->assertEquals(['ROLE_USER', 'ROLE_ADMIN'], $userIdentity->getAuthorities());
        $this->assertEquals(123, $userIdentity->getId());
        $this->assertEquals('John Doe', $userIdentity->getName());
        $this->assertEquals('john@example.com', $userIdentity->get('email'));
        $this->assertTrue($userIdentity->has('email'));
        $this->assertFalse($userIdentity->has('nonexistent'));
        $this->assertNull($userIdentity->get('nonexistent'));
    }
}
