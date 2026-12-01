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
    /**
     * @var int
     */
    private $cookieLifetime = 1800;

    /**
     * @var string
     */
    private $cookieName = 'PHPSESSIONID';

    /**
     * @var \SessionHandlerInterface&\SessionIdInterface
     */
    private $sessionHandler;

    /**
     * @var bool
     */
    private $autoStart;
    /**
     * @var string|null
     */
    private $signingKey;
    /**
     * @var string|null
     */
    private $encryptionKey;

    /**
     * null 表示按请求是否 https 自动决定.
     *
     * @var bool|null
     */
    private $cookieSecure;

    /**
     * @var bool
     */
    private $cookieHttpOnly = true;

    /**
     * 空字符串表示不输出 SameSite 属性.
     *
     * @var string
     */
    private $cookieSameSite = 'Lax';

    /**
     * @var string
     */
    private $cookiePath = '/';

    /**
     * @var string|null
     */
    private $cookieDomain;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @param array<mixed> $options
     */
    public function __construct(\SessionHandlerInterface&\SessionIdInterface $handler, array $options = [], ?LoggerInterface $logger = null)
    {
        if (isset($options['cookie_lifetime']) && is_numeric($options['cookie_lifetime'])) {
            $this->cookieLifetime = (int) $options['cookie_lifetime'];
        }
        if (isset($options['cookie_name']) && is_string($options['cookie_name'])) {
            $this->cookieName = $options['cookie_name'];
        }
        $this->autoStart = !empty($options['auto_start']);

        // 从配置中读取密钥
        if (isset($options['signing_key']) && is_string($options['signing_key'])) {
            $this->signingKey = $options['signing_key'];
        }
        if (isset($options['encryption_key']) && is_string($options['encryption_key'])) {
            $this->encryptionKey = $options['encryption_key'];
        }

        // 会话 Cookie 安全属性（不使用 PHP 原生 session ini）
        if (array_key_exists('cookie_secure', $options) && null !== $options['cookie_secure']) {
            $this->cookieSecure = (bool) $options['cookie_secure'];
        }
        if (isset($options['cookie_httponly'])) {
            $this->cookieHttpOnly = (bool) $options['cookie_httponly'];
        }
        if (isset($options['cookie_samesite']) && is_string($options['cookie_samesite'])) {
            $this->cookieSameSite = $options['cookie_samesite'];
        }
        if (isset($options['cookie_path']) && is_string($options['cookie_path'])) {
            $this->cookiePath = $options['cookie_path'];
        }
        if (isset($options['cookie_domain']) && is_string($options['cookie_domain'])) {
            $this->cookieDomain = $options['cookie_domain'];
        }

        $this->sessionHandler = $handler;
        $this->logger = $logger;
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
        );
    }
}
