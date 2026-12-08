<?php

declare(strict_types=1);

namespace kuiper\web\test\session;

use kuiper\web\session\CacheStoreSession;
use kuiper\web\test\WebTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * CacheStoreSession 会话安全功能单元测试.
 *
 * 测试会话数据的加密、签名和验证功能。
 */
class CacheStoreSessionSecurityTest extends WebTestCase
{
    private const SIGNING_KEY = '0123456789abcdef0123456789abcdef'; // 32 bytes
    private const ENCRYPTION_KEY = '0123456789abcdefghijklmnopqrstuv'; // 32 bytes

    /** @var \SessionHandlerInterface&\SessionIdInterface|MockObject */
    private $sessionHandler;

    protected function setUp(): void
    {
        parent::setUp();
        // CacheStoreSession 构造器要求交叉类型（SessionHandlerInterface&SessionIdInterface），
        // 此前 createMock(SessionHandlerInterface::class) 固化了「handler 无需实现 SessionIdInterface
        // 也能构造、到响应阶段才 500」的缺陷
        $this->sessionHandler = $this->createMockForIntersectionOfInterfaces([
            \SessionHandlerInterface::class,
            \SessionIdInterface::class,
        ]);
    }

    /**
     * 测试不安全模式输出警告.
     */
    public function testInsecureModeEmitsWarning(): void
    {
        // Arrange & Act
        $warningEmitted = false;
        set_error_handler(function ($errno, $errstr) use (&$warningEmitted) {
            if ($errno === E_USER_WARNING && str_contains($errstr, '会话数据未加密或签名')) {
                $warningEmitted = true;
            }

            return true;
        });

        $request = $this->createServerRequest();
        new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            null
        );

        restore_error_handler();

        // Assert
        $this->assertTrue($warningEmitted, '应该输出 E_USER_WARNING 警告');
    }

    /**
     * 测试签名模式：数据签名和验证.
     */
    public function testSigningModeGeneratesAndVerifiesSignature(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            self::SIGNING_KEY,
            null
        );

        $testData = ['user_id' => 123, 'name' => 'test_user'];

        // Act - 使用反射调用 encode 方法
        $reflection = new \ReflectionClass($session);
        $encodeMethod = $reflection->getMethod('encode');
        $encodeMethod->setAccessible(true);
        $encoded = $encodeMethod->invoke($session, $testData);

        // Assert - 验证格式为 {signature}:{data}
        $this->assertStringContainsString(':', $encoded);
        [$signature, $data] = explode(':', $encoded, 2);
        $this->assertNotEmpty($signature);
        $this->assertNotEmpty($data);

        // Act - 解码并验证
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, $encoded);

        // Assert
        $this->assertEquals($testData, $decoded);
    }

    /**
     * 测试签名模式：检测篡改数据.
     */
    public function testSigningModeDetectsTampering(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            self::SIGNING_KEY,
            null
        );

        $testData = ['user_id' => 123];

        // Act
        $reflection = new \ReflectionClass($session);
        $encodeMethod = $reflection->getMethod('encode');
        $encodeMethod->setAccessible(true);
        $encoded = $encodeMethod->invoke($session, $testData);

        // 篡改数据
        $parts = explode(':', $encoded, 2);
        $tamperedData = $parts[0] . ':' . $parts[1] . 'tampered';

        // 尝试解码篡改的数据
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, $tamperedData);

        // Assert - 篡改的数据应该返回空数组
        $this->assertEmpty($decoded);
    }

    /**
     * 测试加密模式：数据加密和解密.
     */
    public function testEncryptionModeEncryptsAndDecryptsData(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            self::ENCRYPTION_KEY
        );

        $testData = ['user_id' => 456, 'secret' => 'sensitive_data'];

        // Act
        $reflection = new \ReflectionClass($session);
        $encodeMethod = $reflection->getMethod('encode');
        $encodeMethod->setAccessible(true);
        $encoded = $encodeMethod->invoke($session, $testData);

        // Assert - 加密后的数据格式应为 {base64(iv)}:{base64(tag)}:{base64(ciphertext)}
        $this->assertNotEmpty($encoded);
        $parts = explode(':', $encoded);
        $this->assertCount(3, $parts, '加密数据应包含 IV、tag 和 ciphertext 三个部分');

        // 每个部分都应该是有效的 Base64
        foreach ($parts as $i => $part) {
            $decoded = base64_decode($part, true);
            $this->assertIsString($decoded, sprintf('第 %d 部分应该是有效的 Base64', $i));
        }

        // 解密验证
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, $encoded);

        $this->assertEquals($testData, $decoded);
    }

    /**
     * 测试加密+签名模式：完整流程.
     */
    public function testEncryptionAndSigningMode(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            self::SIGNING_KEY,
            self::ENCRYPTION_KEY
        );

        $testData = ['user_id' => 789, 'admin' => true];

        // Act
        $reflection = new \ReflectionClass($session);
        $encodeMethod = $reflection->getMethod('encode');
        $encodeMethod->setAccessible(true);
        $encoded = $encodeMethod->invoke($session, $testData);

        // Assert - 格式为 {signature}:{encrypted_data}
        $this->assertStringContainsString(':', $encoded);
        [$signature, $encryptedData] = explode(':', $encoded, 2);
        $this->assertNotEmpty($signature);
        $this->assertNotEmpty($encryptedData);

        // 解密并验证
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, $encoded);

        $this->assertEquals($testData, $decoded);
    }

    /**
     * 测试无效密钥长度抛出异常.
     *
     * @dataProvider invalidKeyProvider
     */
    public function testInvalidKeyLengthThrowsException(?string $signingKey, ?string $encryptionKey, string $expectedMessage): void
    {
        // Arrange & Act & Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $request = $this->createServerRequest();
        new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            $signingKey,
            $encryptionKey
        );
    }

    /**
     * 无效密钥数据提供者.
     */
    public static function invalidKeyProvider(): array
    {
        return [
            'signing_key_too_short' => [
                'short',
                null,
                'signingKey 必须至少 32 字节',
            ],
            'encryption_key_too_short' => [
                null,
                'short',
                'encryptionKey 必须正好 32 字节',
            ],
            'encryption_key_too_long' => [
                null,
                '0123456789abcdefghijklmnopqrstuvwxy',
                'encryptionKey 必须正好 32 字节',
            ],
        ];
    }

    /**
     * 测试向后兼容：无密钥时使用不安全模式.
     */
    public function testBackwardCompatibilityWithoutKeys(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            null
        );

        $testData = ['legacy' => 'data'];

        // Act & Assert - 应该仍然可以编码和解码
        $reflection = new \ReflectionClass($session);
        $encodeMethod = $reflection->getMethod('encode');
        $encodeMethod->setAccessible(true);
        $encoded = $encodeMethod->invoke($session, $testData);

        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, $encoded);

        $this->assertEquals($testData, $decoded);
    }

    /**
     * 测试边界情况：空会话数据.
     */
    public function testEmptySessionData(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            self::SIGNING_KEY,
            self::ENCRYPTION_KEY
        );

        // Act
        $reflection = new \ReflectionClass($session);
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, '');

        // Assert
        $this->assertEmpty($decoded);
    }

    /**
     * 测试边界情况：无效的签名分隔符.
     */
    public function testInvalidSignatureSeparator(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            self::SIGNING_KEY,
            null
        );

        // Act - 缺少分隔符的数据
        $reflection = new \ReflectionClass($session);
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, 'invalid_data_without_separator');

        // Assert - 应该返回空数组
        $this->assertEmpty($decoded);
    }

    /**
     * 测试边界情况：无效的 Base64 数据.
     */
    public function testInvalidBase64Data(): void
    {
        // Arrange
        $request = $this->createServerRequest();
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            self::ENCRYPTION_KEY
        );

        // Act - 无效的 Base64 数据
        $reflection = new \ReflectionClass($session);
        $decodeMethod = $reflection->getMethod('decode');
        $decodeMethod->setAccessible(true);
        $decoded = $decodeMethod->invoke($session, 'invalid:not_base64!!!');

        // Assert - 应该返回空数组
        $this->assertEmpty($decoded);
    }

    public function testLegacyObjectPayloadIsDroppedInsteadOfThrowing(): void
    {
        // 旧框架版本允许会话里直存 UserIdentity 对象（Auth.php 向后兼容分支）。
        // 加固后 allowed_classes=false 会把它反序列化成 __PHP_Incomplete_Class：
        // 若原样交给调用方，Auth::getIdentity() 既拿不到对象也不是数组，只能抛
        // UnauthorizedException。行为应为：丢弃该键（登出）、其余键保留。
        // 同时该路径意味着全员登出，必须可观测：error 级日志 + 进程内计数（TODO #54）。

        $this->sessionHandler->method('read')->willReturn(serialize([
            'auth' => new LegacySessionIdentity('legacy-user'),
            'nested' => ['deep' => ['obj' => new LegacySessionIdentity('legacy-user')]],
            'plain' => 'kept',
        ]));

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $erroredKeys = [];
        $logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$erroredKeys): void {
            $this->assertStringContainsString('会话数据包含被禁止实例化的对象', $message);
            $this->assertStringContainsString('allowed_classes', $message, '错误信息应提示白名单配置');
            $erroredKeys[] = $context['key'];
        });
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->fail('丢弃会话对象不应再降级为 warning：'.$message);
        });

        $request = $this->createServerRequest()->withCookieParams(['TESTSESSION' => 'aaaaaaaaaaaaaaaaaaaaaaaa']);
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            null,
            null,
            true,
            'Lax',
            '/',
            null,
            $logger
        );

        $countBefore = CacheStoreSession::getDiscardedIncompleteEntryCount();
        $session->start();

        $this->assertFalse($session->has('auth'), '对象 payload 的键应被丢弃');
        $this->assertFalse($session->has('nested'), '嵌套对象 payload 的键应被丢弃');
        $this->assertSame('kept', $session->get('plain'), '不含对象的键应保留');
        $this->assertSame(['auth', 'nested'], $erroredKeys);
        $this->assertSame(
            $countBefore + 2,
            CacheStoreSession::getDiscardedIncompleteEntryCount(),
            '进程内计数应累加，作为可观测信号'
        );
    }

    /**
     * 白名单内的类正常还原（TODO #54）：旧格式直存的身份对象升级后不再被丢弃.
     */
    public function testWhitelistedIdentityObjectIsRestored(): void
    {
        $this->sessionHandler->method('read')->willReturn(serialize([
            'auth' => new LegacySessionIdentity('legacy-user'),
            'plain' => 'kept',
        ]));

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $request = $this->createServerRequest()->withCookieParams(['TESTSESSION' => 'aaaaaaaaaaaaaaaaaaaaaaaa']);
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            null,
            null,
            true,
            'Lax',
            '/',
            null,
            $logger,
            [LegacySessionIdentity::class]
        );
        $countBefore = CacheStoreSession::getDiscardedIncompleteEntryCount();
        $session->start();

        $identity = $session->get('auth');
        $this->assertInstanceOf(LegacySessionIdentity::class, $identity, '白名单内的类应正常还原');
        $this->assertSame('legacy-user', $identity->getUsername());
        $this->assertSame('kept', $session->get('plain'));
        $this->assertSame($countBefore, CacheStoreSession::getDiscardedIncompleteEntryCount());
    }

    /**
     * 白名单配置不影响加固：不在白名单里的类仍被丢弃并记 error + 计数.
     */
    public function testNonWhitelistedObjectStillDroppedWhenWhitelistConfigured(): void
    {
        $this->sessionHandler->method('read')->willReturn(serialize([
            'auth' => new \DateTimeImmutable('2026-01-01 00:00:00'),
            'allowed' => new LegacySessionIdentity('legacy-user'),
        ]));

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $droppedKeys = [];
        $logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$droppedKeys): void {
            $this->assertStringContainsString('会话数据包含被禁止实例化的对象', $message);
            $droppedKeys[] = $context['key'];
        });

        $request = $this->createServerRequest()->withCookieParams(['TESTSESSION' => 'aaaaaaaaaaaaaaaaaaaaaaaa']);
        $session = new CacheStoreSession(
            $this->sessionHandler,
            $request,
            'TESTSESSION',
            1800,
            true,
            null,
            null,
            null,
            true,
            'Lax',
            '/',
            null,
            $logger,
            [LegacySessionIdentity::class]
        );
        $countBefore = CacheStoreSession::getDiscardedIncompleteEntryCount();
        $session->start();

        $this->assertFalse($session->has('auth'), '非白名单类应被丢弃');
        $this->assertInstanceOf(LegacySessionIdentity::class, $session->get('allowed'), '白名单内的类应还原');
        $this->assertSame(['auth'], $droppedKeys);
        $this->assertSame($countBefore + 1, CacheStoreSession::getDiscardedIncompleteEntryCount());
    }
}

/**
 * 模拟旧版本直存进会话的 UserIdentity 对象（可序列化的命名类）.
 */
class LegacySessionIdentity implements \kuiper\web\security\UserIdentity
{
    public function __construct(private readonly string $username)
    {
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getAuthorities(): array
    {
        return ['admin'];
    }
}
