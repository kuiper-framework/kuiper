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

namespace kuiper\web\session;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class CacheStoreSessionFactory implements SessionFactoryInterface
{
    private readonly int $cookieLifetime;

    private readonly string $cookieName;

    private readonly \SessionHandlerInterface&\SessionIdInterface $sessionHandler;

    private readonly bool $autoStart;

    private readonly ?string $signingKey;

    private readonly ?string $encryptionKey;

    /**
     * null 表示按请求是否 https 自动决定.
     */
    private readonly ?bool $cookieSecure;

    private readonly bool $cookieHttpOnly;

    /**
     * 空字符串表示不输出 SameSite 属性.
     */
    private readonly string $cookieSameSite;

    private readonly string $cookiePath;

    private readonly ?string $cookieDomain;

    private readonly ?LoggerInterface $logger;

    /**
     * @var list<string>
     */
    private readonly array $allowedClasses;

    /**
     * @param array<mixed> $options
     */
    public function __construct(\SessionHandlerInterface&\SessionIdInterface $handler, array $options = [], ?LoggerInterface $logger = null)
    {
        $this->cookieLifetime = isset($options['cookie_lifetime']) && is_numeric($options['cookie_lifetime'])
            ? (int) $options['cookie_lifetime']
            : 1800;
        $this->cookieName = isset($options['cookie_name']) && is_string($options['cookie_name'])
            ? $options['cookie_name']
            : 'PHPSESSIONID';
        $this->autoStart = !empty($options['auto_start']);
        $this->signingKey = isset($options['signing_key']) && is_string($options['signing_key'])
            ? $options['signing_key']
            : null;
        $this->encryptionKey = isset($options['encryption_key']) && is_string($options['encryption_key'])
            ? $options['encryption_key']
            : null;

        // 会话 Cookie 安全属性（不使用 PHP 原生 session ini）
        $this->cookieSecure = array_key_exists('cookie_secure', $options) && null !== $options['cookie_secure']
            ? (bool) $options['cookie_secure']
            : null;
        // 缺省为 true（与 CacheStoreSession 的默认一致）：只有显式传 false 才关闭
        $this->cookieHttpOnly = !array_key_exists('cookie_httponly', $options) || (bool) $options['cookie_httponly'];
        $this->cookieSameSite = isset($options['cookie_samesite']) && is_string($options['cookie_samesite'])
            ? $options['cookie_samesite']
            : 'Lax';
        $this->cookiePath = isset($options['cookie_path']) && is_string($options['cookie_path'])
            ? $options['cookie_path']
            : '/';
        $this->cookieDomain = isset($options['cookie_domain']) && is_string($options['cookie_domain'])
            ? $options['cookie_domain']
            : null;
        $this->allowedClasses = self::normalizeAllowedClasses($options['allowed_classes'] ?? null);

        $this->sessionHandler = $handler;
        $this->logger = $logger;
    }

    /**
     * 归一化 allowed_classes 白名单：支持类名数组或逗号分隔字符串.
     *
     * @return list<string>
     */
    private static function normalizeAllowedClasses(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $classes = [];
        foreach ($value as $class) {
            if (is_string($class) && '' !== trim($class)) {
                $classes[] = trim($class);
            }
        }

        return array_values(array_unique($classes));
    }

    public function create(ServerRequestInterface $request): SessionInterface
    {
        return new CacheStoreSession(
            $this->sessionHandler,
            $request,
            $this->cookieName,
            $this->cookieLifetime,
            $this->autoStart,
            $this->signingKey,
            $this->encryptionKey,
            $this->cookieSecure,
            $this->cookieHttpOnly,
            $this->cookieSameSite,
            $this->cookiePath,
            $this->cookieDomain,
            $this->logger,
            $this->allowedClasses,
        );
    }
}
