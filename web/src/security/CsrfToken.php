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

namespace kuiper\web\security;

use kuiper\web\session\SessionInterface;
use Psr\Http\Message\ServerRequestInterface;

class CsrfToken implements CsrfTokenInterface
{
    /**
     * @var array{tokenParamKey: string, tokenValueSessionId: string, tokenValueLength: int}
     */
    private array $options;

    /**
     * @var array{tokenParamKey: string, tokenValueSessionId: string, tokenValueLength: int}
     */
    private static array $DEFAULT_OPTIONS = [
        'tokenParamKey' => '_token',
        'tokenValueSessionId' => 'csrf:val',
        'tokenValueLength' => 32,
    ];

    /**
     * @param array<mixed> $options
     */
    public function __construct(
        private readonly SessionInterface $session,
        array $options = [],
    ) {
        $tokenParamKey = $options['tokenParamKey'] ?? null;
        $tokenValueSessionId = $options['tokenValueSessionId'] ?? null;
        $tokenValueLength = $options['tokenValueLength'] ?? null;
        $this->options = [
            'tokenParamKey' => is_string($tokenParamKey) ? $tokenParamKey : self::$DEFAULT_OPTIONS['tokenParamKey'],
            'tokenValueSessionId' => is_string($tokenValueSessionId) ? $tokenValueSessionId : self::$DEFAULT_OPTIONS['tokenValueSessionId'],
            'tokenValueLength' => is_numeric($tokenValueLength) ? (int) $tokenValueLength : self::$DEFAULT_OPTIONS['tokenValueLength'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getTokenKey(): string
    {
        $key = $this->options['tokenParamKey'] ?? null;

        return is_string($key) ? $key : 'csrf_token';
    }

    /**
     * {@inheritdoc}
     */
    public function getToken(): string
    {
        $token = $this->getSessionTokenValue();
        if (null === $token) {
            $token = $this->regenerateToken();
        }

        return $token;
    }

    public function getSessionTokenValue(): ?string
    {
        $value = $this->session->get($this->options['tokenValueSessionId']);

        return is_string($value) ? $value : null;
    }

    /**
     * {@inheritdoc}
     */
    public function checkToken(?string $tokenValue, bool $destroyIfValid = true): bool
    {
        $sessionToken = $this->getSessionTokenValue();
        // 使用 hash_equals 防止时序攻击 (timing attack)
        // hash_equals 使用恒定时间比较,即使字符串不匹配也执行相同的时间
        $valid = null !== $tokenValue && null !== $sessionToken && hash_equals($sessionToken, $tokenValue);

        if ($valid && $destroyIfValid) {
            $this->session->remove($this->options['tokenValueSessionId']);
            // 立即生成新 token 以支持多标签页场景并保持安全性
            $this->regenerateToken();
        }

        return $valid;
    }

    /**
     * {@inheritdoc}
     */
    public function check(ServerRequestInterface $request, $destroyIfValid = true): bool
    {
        $post = $request->getParsedBody();

        // 防御性编程: 确保 $post 是数组
        if (!is_array($post)) {
            $tokenValueFromPost = null;
        } else {
            $tokenValueFromPost = $post[$this->getTokenKey()] ?? null;
        }

        $tokenValue = $tokenValueFromPost ?: $request->getHeaderLine('x-csrf-token');
        $tokenValue = '' === $tokenValue ? null : $tokenValue;

        return $this->checkToken($tokenValue, $destroyIfValid);
    }

    protected function generateRandomString(int $bytes): string
    {
        if (!function_exists('openssl_random_pseudo_bytes')) {
            throw new \RuntimeException('openssl extension must be loaded');
        }
        $randBytes = openssl_random_pseudo_bytes($bytes, $strong);
        if (!$strong) {
            throw new \RuntimeException('Failed to generate secure random bytes');
        }
        // @phpstan-ignore identical.alwaysFalse
        if (false === $randBytes) {
            throw new \RuntimeException('Failed to generate secure random bytes');
        }

        // 使用 strtr 替换 base64 中的特殊字符,比正则表达式更快
        // base64 编码包含 +, /, = 字符,需要转换为 URL 安全字符
        return strtr(rtrim(base64_encode($randBytes), '='), ['+' => '-', '/' => '_']);
    }

    /**
     * Regenerate the CSRF token value.
     */
    public function regenerateToken(): string
    {
        $token = $this->generateRandomString($this->options['tokenValueLength']);
        $this->session->set($this->options['tokenValueSessionId'], $token);

        return $token;
    }
}
