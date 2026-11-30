<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\rpc\server\middleware;

use kuiper\rpc\exception\AuthenticationException;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * JWT 认证中间件.
 *
 * 校验 RPC 请求携带的 JWT token，校验通过后把 payload 写入 request attribute，
 * 供后续中间件与业务方法读取（attribute 名见 self::PAYLOAD_ATTRIBUTE）。
 *
 * 与旧版本（swoole 分支）的差异：v0.9 的 RpcRequest 不携带 HTTP 头，
 * 因此 token 只能通过 request attribute 传入，默认依次查找
 * auth.token、auth.authorization、authorization 三个 attribute，
 * 属性值允许带 "Bearer " 前缀，也可以是不带前缀的裸 token。
 * 需要从 HTTP 头取 token 时，请在上层（web 组件或自定义中间件）把 Authorization 头写入 attribute。
 */
class AuthenticationMiddleware implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * 认证成功后写入请求的 payload attribute 名.
     */
    public const PAYLOAD_ATTRIBUTE = 'auth.payload';

    /**
     * Bearer token 前缀.
     */
    private const BEARER_PREFIX = 'Bearer ';

    /**
     * 默认查找 token 的 attribute 名称，按顺序取第一个非空值.
     *
     * @var string[]
     */
    private const DEFAULT_TOKEN_ATTRIBUTES = ['auth.token', 'auth.authorization', 'authorization'];

    /**
     * @param string   $secret          JWT 签名密钥，为空时所有请求都会被拒绝
     * @param string   $algorithm       签名算法，支持 HS256/HS384/HS512
     * @param int      $leeway          时间偏移容忍度（秒），用于校验 exp/nbf/iat
     * @param string[] $tokenAttributes token 所在的 request attribute 名称列表
     */
    public function __construct(
        private readonly string $secret = '',
        private readonly string $algorithm = 'HS256',
        private readonly int $leeway = 0,
        private readonly array $tokenAttributes = self::DEFAULT_TOKEN_ATTRIBUTES,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        if ('' === $this->secret) {
            $this->logger?->error('Authentication middleware is not configured with a secret');

            throw new AuthenticationException('Authentication secret is not configured');
        }

        $token = $this->extractToken($request);
        if (null === $token) {
            $this->logger?->warning('Authentication failed: Missing token');

            throw new AuthenticationException('Missing authentication token');
        }

        try {
            $payload = $this->verifyToken($token);
        } catch (AuthenticationException $e) {
            $this->logger?->warning('Authentication failed', [
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $this->logger?->debug('Authentication successful', ['user_id' => $payload['sub'] ?? 'unknown']);

        // 将认证信息附加到请求
        return $handler->handle($request->withAttribute(self::PAYLOAD_ATTRIBUTE, $payload));
    }

    /**
     * 从请求 attribute 中提取 JWT token.
     */
    private function extractToken(RpcRequestInterface $request): ?string
    {
        foreach ($this->tokenAttributes as $attribute) {
            $value = $request->getAttribute($attribute);
            if (!is_string($value)) {
                continue;
            }

            $value = trim($value);
            if ('' === $value) {
                continue;
            }

            // 允许带 Bearer 前缀，也允许裸 token
            if (str_starts_with($value, self::BEARER_PREFIX)) {
                $value = trim(substr($value, strlen(self::BEARER_PREFIX)));
            }

            if ('' !== $value) {
                return $value;
            }
        }

        return null;
    }

    /**
     * 验证 JWT token.
     *
     * @return array<mixed> token payload
     *
     * @throws AuthenticationException
     */
    private function verifyToken(string $token): array
    {
        $parts = explode('.', $token);

        if (3 !== count($parts)) {
            throw new AuthenticationException('Invalid token format');
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        // 解码 header
        $header = $this->base64UrlDecode($headerB64);
        if (null === $header) {
            throw new AuthenticationException('Invalid token header');
        }

        $headerData = json_decode($header, true);
        if (!is_array($headerData) || !isset($headerData['alg']) || !is_string($headerData['alg'])) {
            throw new AuthenticationException('Invalid token header');
        }

        // 验证算法
        if ($headerData['alg'] !== $this->algorithm) {
            throw new AuthenticationException('Token algorithm mismatch');
        }

        // 验证签名
        $expectedSignature = $this->sign($headerB64.'.'.$payloadB64, $this->secret, $headerData['alg']);

        if (!hash_equals($expectedSignature, $signatureB64)) {
            throw new AuthenticationException('Invalid token signature');
        }

        // 解码 payload
        $payload = $this->base64UrlDecode($payloadB64);
        if (null === $payload) {
            throw new AuthenticationException('Invalid token payload');
        }

        $payloadData = json_decode($payload, true);
        if (!is_array($payloadData)) {
            throw new AuthenticationException('Invalid token payload');
        }

        $now = time() + $this->leeway;

        // 验证过期时间
        $exp = $this->timestamp($payloadData, 'exp');
        if (null !== $exp && $exp < $now) {
            throw new AuthenticationException('Token expired');
        }

        // 验证生效时间
        $nbf = $this->timestamp($payloadData, 'nbf');
        if (null !== $nbf && $nbf > $now) {
            throw new AuthenticationException('Token not yet valid');
        }

        // 验证签发时间
        $iat = $this->timestamp($payloadData, 'iat');
        if (null !== $iat && $iat > $now) {
            throw new AuthenticationException('Token issued in the future');
        }

        return $payloadData;
    }

    /**
     * 读取 payload 中的时间戳字段.
     *
     * @param array<mixed> $payload
     */
    private function timestamp(array $payload, string $key): ?float
    {
        $value = $payload[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * 生成签名.
     *
     * @throws AuthenticationException
     */
    private function sign(string $data, string $secret, string $algorithm): string
    {
        return match ($algorithm) {
            'HS256' => $this->base64UrlEncode(hash_hmac('sha256', $data, $secret, true)),
            'HS384' => $this->base64UrlEncode(hash_hmac('sha384', $data, $secret, true)),
            'HS512' => $this->base64UrlEncode(hash_hmac('sha512', $data, $secret, true)),
            default => throw new AuthenticationException('Unsupported algorithm: '.$algorithm),
        };
    }

    /**
     * Base64 URL 安全解码，非法数据返回 null.
     */
    private function base64UrlDecode(string $data): ?string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/').str_repeat('=', 3 - (3 + strlen($data)) % 4), true);

        return false === $decoded ? null : $decoded;
    }

    /**
     * Base64 URL 安全编码.
     */
    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
