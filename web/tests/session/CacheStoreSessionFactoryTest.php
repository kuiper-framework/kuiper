<?php

declare(strict_types=1);

namespace kuiper\web\test\session;

use kuiper\web\session\CacheStoreSessionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

class CacheStoreSessionFactoryTest extends TestCase
{
    /** @var \SessionHandlerInterface&\SessionIdInterface|MockObject */
    private $handler;

    protected function setUp(): void
    {
        $this->handler = $this->createMockForIntersectionOfInterfaces([
            \SessionHandlerInterface::class,
            \SessionIdInterface::class,
        ]);
    }

    /**
     * 审核 F3：缺省 cookieHttpOnly 应与宣称的一致（true），
     * 只有显式传 false 才关闭.
     */
    public function testCookieHttpOnlyDefaultsToTrue(): void
    {
        $cases = [
            '未配置' => [[], true],
            '显式 true' => [['cookie_httponly' => true], true],
            '显式 false' => [['cookie_httponly' => false], false],
        ];

        foreach ($cases as $name => [$options, $expected]) {
            $session = (new CacheStoreSessionFactory($this->handler, $options))
                ->create($this->createMock(ServerRequestInterface::class));
            $session->start();

            $response = $session->setCookie(new \Laminas\Diactoros\Response());
            $cookies = $response->getHeader('Set-Cookie');

            $this->assertNotEmpty($cookies, "用例 $name 应输出 Set-Cookie");
            $this->assertSame(
                $expected,
                str_contains($cookies[0], 'HttpOnly'),
                "用例 $name"
            );
        }
    }

    /**
     * allowed_classes 白名单（TODO #54）：类名数组与逗号分隔字符串都应生效，
     * 未配置时保持默认加固（对象被丢弃）.
     */
    public function testAllowedClassesOptionAcceptsArrayAndCommaString(): void
    {
        $payload = serialize(['auth' => new \DateTimeImmutable('2026-01-01 00:00:00')]);
        $this->handler->method('read')->willReturn($payload);

        $cases = [
            '类名数组' => [\DateTimeImmutable::class],
            '逗号分隔字符串' => ' '.\DateTimeImmutable::class.' , ',
            '未配置（默认加固）' => null,
        ];

        foreach ($cases as $name => $allowedClasses) {
            $options = null === $allowedClasses ? [] : ['allowed_classes' => $allowedClasses];
            $session = (new CacheStoreSessionFactory($this->handler, $options))
                ->create((new ServerRequestFactory())->createServerRequest('GET', '/')
                    ->withCookieParams(['PHPSESSIONID' => 'aaaaaaaaaaaaaaaaaaaaaaaa']));
            $session->start();

            if (null === $allowedClasses) {
                $this->assertFalse($session->has('auth'), "用例 $name 应保持默认加固");
            } else {
                $this->assertInstanceOf(\DateTimeImmutable::class, $session->get('auth'), "用例 $name 应还原白名单类");
            }
        }
    }
}
