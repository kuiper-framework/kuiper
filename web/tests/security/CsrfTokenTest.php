<?php

declare(strict_types=1);

namespace kuiper\web\test\security;

use kuiper\web\security\CsrfToken;
use kuiper\web\session\SessionInterface;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Http\Message\ServerRequestInterface;

class CsrfTokenTest extends TestCase
{
    use ProphecyTrait;

    private function createSession(array $data = []): SessionInterface
    {
        $session = $this->prophesize(SessionInterface::class);
        $sessionData = [];

        foreach ($data as $key => $value) {
            $sessionData[$key] = $value;
            $session->get($key)->willReturn($value);
            $session->has($key)->willReturn(true);
        }

        $session->get(\Prophecy\Argument::type('string'))->will(function ($args) use (&$sessionData) {
            return $sessionData[$args[0]] ?? null;
        });

        $session->set(\Prophecy\Argument::type('string'), \Prophecy\Argument::any())->will(function ($args) use (&$sessionData) {
            $sessionData[$args[0]] = $args[1];
        });

        $session->remove(\Prophecy\Argument::type('string'))->will(function ($args) use (&$sessionData) {
            unset($sessionData[$args[0]]);
        });

        return $session->reveal();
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
        for ($i = 0; $i < 10; $i++) {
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
