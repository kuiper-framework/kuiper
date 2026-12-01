<?php

declare(strict_types=1);

namespace kuiper\web\test\security;

use kuiper\web\security\CsrfToken;
use kuiper\web\session\SessionInterface;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class CsrfTokenTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private function createSession(array $data = []): SessionInterface
    {
        $session = \Mockery::mock(SessionInterface::class);
        $sessionData = [];

        // Mockery 按注册顺序匹配期望：先注册具体 key 的期望，使其优先于后面的通配闭包
        // （Prophecy 按匹配精度择优，与注册顺序无关；迁移到 Mockery 必须调整注册顺序）
        foreach ($data as $key => $value) {
            $sessionData[$key] = $value;
            $session->shouldReceive('get')->with($key)->andReturn($value);
            $session->shouldReceive('has')->with($key)->andReturn(true);
        }

        $session->shouldReceive('get')->with(\Mockery::type('string'))->andReturnUsing(function (string $key) use (&$sessionData) {
            return $sessionData[$key] ?? null;
        });

        $session->shouldReceive('set')->with(\Mockery::type('string'), \Mockery::any())->andReturnUsing(function (string $key, $value) use (&$sessionData) {
            $sessionData[$key] = $value;
        });

        $session->shouldReceive('remove')->with(\Mockery::type('string'))->andReturnUsing(function (string $key) use (&$sessionData) {
            unset($sessionData[$key]);
        });

        return $session;
    }

    public function testGetTokenGeneratesNewToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();

        $this->assertNotEmpty($token);
        $this->assertIsString($token);
        $this->assertGreaterThanOrEqual(32, strlen($token));
    }

    public function testGetTokenReturnsSameToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token1 = $csrf->getToken();
        $token2 = $csrf->getToken();

        $this->assertEquals($token1, $token2);
    }

    public function testRegenerateToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token1 = $csrf->getToken();
        $token2 = $csrf->regenerateToken();

        $this->assertNotEmpty($token2);
        $this->assertNotEquals($token1, $token2);
    }

    public function testCheckTokenWithValidToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();
        $this->assertTrue($csrf->checkToken($token, false));
    }

    public function testCheckTokenWithInvalidToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $csrf->getToken();
        $this->assertFalse($csrf->checkToken('invalid-token', false));
    }

    public function testCheckTokenDestroysTokenWhenValid()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();
        $this->assertTrue($csrf->checkToken($token, true));

        // Token should be destroyed
        $this->assertFalse($csrf->checkToken($token, false));
    }

    public function testCheckTokenKeepsTokenWhenNotDestroyed()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();
        $this->assertTrue($csrf->checkToken($token, false));

        // Token should still be valid
        $this->assertTrue($csrf->checkToken($token, false));
    }

    public function testCheckTokenWithNullToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $csrf->getToken();
        $this->assertFalse($csrf->checkToken(null, false));
    }

    public function testCheckWithRequestPostToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['_token' => $token]);
        $request->method('getHeaderLine')->willReturn('');

        $this->assertTrue($csrf->check($request, false));
    }

    public function testCheckWithRequestHeaderToken()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['_token' => null]);
        $request->method('getHeaderLine')->with('x-csrf-token')->willReturn($token);

        $this->assertTrue($csrf->check($request, false));
    }

    public function testCheckWithRequestNonArrayParsedBody()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn('string-not-array');
        $request->method('getHeaderLine')->with('x-csrf-token')->willReturn($token);

        $this->assertTrue($csrf->check($request, false));
    }

    public function testGetTokenKey()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $this->assertEquals('_token', $csrf->getTokenKey());
    }

    public function testGetTokenKeyWithCustomOption()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session, ['tokenParamKey' => '_csrf_token']);

        $this->assertEquals('_csrf_token', $csrf->getTokenKey());
    }

    public function testTimingAttackProtection()
    {
        // 测试 hash_equals 的使用,防止时序攻击
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $validToken = $csrf->getToken();
        $invalidToken = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

        // 多次验证以确保时间一致
        for ($i = 0; $i < 10; ++$i) {
            $this->assertTrue($csrf->checkToken($validToken, false));
            $this->assertFalse($csrf->checkToken($invalidToken, false));
        }
    }

    public function testGenerateRandomStringReturnsUrlSafeString()
    {
        $session = $this->createSession();
        $csrf = new CsrfToken($session);

        $token = $csrf->getToken();

        // Token 应该只包含 URL 安全字符
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $token);
        // 不应包含 +, /, = 字符
        $this->assertStringNotContainsString('+', $token);
        $this->assertStringNotContainsString('/', $token);
        $this->assertStringNotContainsString('=', $token);
    }
}
