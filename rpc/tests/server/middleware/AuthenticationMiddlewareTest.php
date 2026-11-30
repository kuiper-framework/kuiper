<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\exception\AuthenticationException;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\middleware\AuthenticationMiddleware;
use kuiper\rpc\server\middleware\fixtures\CollectingLogger;
use kuiper\rpc\server\middleware\fixtures\RecordingHandler;
use PHPUnit\Framework\TestCase;

class AuthenticationMiddlewareTest extends TestCase
{
    private const SECRET = 'kuiper-test-secret';

    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testValidTokenAttachesPayloadToRequest(): void
    {
        $token = $this->createToken(['sub' => 'user-1'], self::SECRET);
        $request = $this->createRequest(['auth.token' => $token]);
        $handler = new RecordingHandler();

        $response = (new AuthenticationMiddleware(self::SECRET))->process($request, $handler);

        $this->assertSame(['ok' => true], $response->getResult());
        $this->assertNotNull($handler->request);
        $this->assertSame(
            ['sub' => 'user-1'],
            $handler->request->getAttribute(AuthenticationMiddleware::PAYLOAD_ATTRIBUTE)
        );
    }

    public function testAcceptsBearerPrefixedTokenFromAuthorizationAttribute(): void
    {
        $token = $this->createToken(['sub' => 'user-2'], self::SECRET);
        $request = $this->createRequest(['authorization' => 'Bearer '.$token]);
        $handler = new RecordingHandler();

        (new AuthenticationMiddleware(self::SECRET))->process($request, $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame(
            ['sub' => 'user-2'],
            $handler->request->getAttribute(AuthenticationMiddleware::PAYLOAD_ATTRIBUTE)
        );
    }

    public function testMissingTokenIsRejected(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing authentication token');

        (new AuthenticationMiddleware(self::SECRET))->process($this->request, new RecordingHandler());
    }

    public function testEmptySecretIsRejected(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Authentication secret is not configured');

        (new AuthenticationMiddleware())->process($this->request, new RecordingHandler());
    }

    public function testInvalidSignatureIsRejected(): void
    {
        $token = $this->createToken(['sub' => 'user-1'], 'another-secret');
        $request = $this->createRequest(['auth.token' => $token]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid token signature');

        (new AuthenticationMiddleware(self::SECRET))->process($request, new RecordingHandler());
    }

    public function testMalformedTokenIsRejected(): void
    {
        $request = $this->createRequest(['auth.token' => 'not-a-jwt']);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid token format');

        (new AuthenticationMiddleware(self::SECRET))->process($request, new RecordingHandler());
    }

    public function testExpiredTokenIsRejected(): void
    {
        $token = $this->createToken(['sub' => 'user-1', 'exp' => time() - 10], self::SECRET);
        $request = $this->createRequest(['auth.token' => $token]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Token expired');

        (new AuthenticationMiddleware(self::SECRET))->process($request, new RecordingHandler());
    }

    public function testTokenNotYetValidIsRejected(): void
    {
        $token = $this->createToken(['sub' => 'user-1', 'nbf' => time() + 600], self::SECRET);
        $request = $this->createRequest(['auth.token' => $token]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Token not yet valid');

        (new AuthenticationMiddleware(self::SECRET))->process($request, new RecordingHandler());
    }

    public function testAlgorithmMismatchIsRejected(): void
    {
        $token = $this->createToken(['sub' => 'user-1'], self::SECRET, 'HS512');
        $request = $this->createRequest(['auth.token' => $token]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Token algorithm mismatch');

        (new AuthenticationMiddleware(self::SECRET))->process($request, new RecordingHandler());
    }

    public function testFailureIsLogged(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AuthenticationMiddleware(self::SECRET);
        $middleware->setLogger($logger);

        try {
            $middleware->process($this->request, new RecordingHandler());
        } catch (AuthenticationException) {
            // 预期异常
        }

        $this->assertGreaterThan(0, $logger->countByLevel('warning'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createRequest(array $attributes): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);

        return new RpcRequest($rpcMethod, $attributes);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createToken(array $payload, string $secret, string $algorithm = 'HS256'): string
    {
        $header = $this->base64UrlEncode((string) json_encode(['alg' => $algorithm, 'typ' => 'JWT']));
        $body = $this->base64UrlEncode((string) json_encode($payload));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $header.'.'.$body, $secret, true));

        return $header.'.'.$body.'.'.$signature;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
