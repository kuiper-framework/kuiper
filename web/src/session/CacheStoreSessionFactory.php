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
     * @var \SessionHandlerInterface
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
     * @param array<mixed> $options
     */
    public function __construct(\SessionHandlerInterface $handler, array $options = [])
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

        $this->sessionHandler = $handler;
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
            $this->encryptionKey
        );
    }
}
