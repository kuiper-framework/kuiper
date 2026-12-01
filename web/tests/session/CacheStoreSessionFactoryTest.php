<?php

declare(strict_types=1);

namespace kuiper\web\test\session;

use kuiper\web\session\CacheStoreSessionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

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
}
