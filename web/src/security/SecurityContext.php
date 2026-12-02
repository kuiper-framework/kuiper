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

use kuiper\web\http\ServerRequestHolder;
use kuiper\web\session\EphemeralSession;
use kuiper\web\session\FlashInterface;
use kuiper\web\session\SessionFlash;
use kuiper\web\session\SessionInterface;
use Psr\Http\Message\ServerRequestInterface;

class SecurityContext
{
    public const SESSION = '__session__';

    /**
     * @var string[]
     */
    protected static array $COMPONENTS = [
        SecurityContext::class => SecurityContext::class,
        FlashInterface::class => SessionFlash::class,
        CsrfTokenInterface::class => CsrfToken::class,
        AuthInterface::class => Auth::class,
    ];

    public function __construct(private readonly SessionInterface $session)
    {
    }

    /**
     * 按会话缓存安全组件实例：同一会话内多次获取返回同一实例，使组件
     * 可以持有状态；会话对象被回收后缓存条目自动清理.
     *
     * value 里存的是 \WeakReference 而不是组件实例本身：组件（Auth /
     * CsrfToken / SessionFlash）的构造参数持有 $session，value 若强引用
     * 组件就等于强引用 WeakMap 的 key（会话），WeakMap 的弱引用语义
     * 随之失效——会话永远不会被回收，Swoole 常驻 worker 下每请求泄漏
     * 一个会话 + 组件实例 + request 引用链，高 QPS 必然 OOM.
     *
     * @var \WeakMap<SessionInterface, array<string, \WeakReference<object>>>|null
     */
    private static ?\WeakMap $COMPONENT_CACHE = null;

    public function getFlash(): FlashInterface
    {
        return self::resolveComponent(FlashInterface::class, $this->session);
    }

    public function getCsrfToken(): CsrfTokenInterface
    {
        return self::resolveComponent(CsrfTokenInterface::class, $this->session);
    }

    public function getAuth(): AuthInterface
    {
        return self::resolveComponent(AuthInterface::class, $this->session);
    }

    public function getSession(): SessionInterface
    {
        return $this->session;
    }

    public static function setIdentity(UserIdentity $userIdentity, ?ServerRequestInterface $request = null): ServerRequestInterface
    {
        if (null === $request) {
            $request = ServerRequestHolder::getRequest();
            if (null === $request) {
                if (!class_exists(\GuzzleHttp\Psr7\ServerRequest::class)) {
                    throw new \InvalidArgumentException('guzzlehttp/psr7 is required');
                }
                $request = new \GuzzleHttp\Psr7\ServerRequest('GET', '/');
                ServerRequestHolder::setRequest($request);
            }
        }

        $session = $request->getAttribute(static::SESSION);
        if (!$session instanceof SessionInterface) {
            $session = new EphemeralSession();
            $request = $request->withAttribute(static::SESSION, $session);
            ServerRequestHolder::setRequest($request);
        }
        /** @var AuthInterface $auth */
        $auth = self::createComponent(AuthInterface::class, $session);
        $auth->login($userIdentity);

        return $request;
    }

    public static function getIdentity(?ServerRequestInterface $request = null): ?UserIdentity
    {
        if (null === $request) {
            $request = ServerRequestHolder::getRequest();
            if (null === $request) {
                return null;
            }
        }
        $session = $request->getAttribute(static::SESSION);
        if (!$session instanceof SessionInterface) {
            return null;
        }
        $auth = self::createComponent(AuthInterface::class, $session);

        return $auth->isAuthorized() ? $auth->getIdentity() : null;
    }

    public static function fromRequest(ServerRequestInterface $request): self
    {
        $session = $request->getAttribute(static::SESSION);
        if (!$session instanceof SessionInterface) {
            throw new \BadMethodCallException('SessionMiddleware not enabled');
        }

        return self::createComponent(self::class, $session);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $component
     *
     * @return T
     */
    private static function createComponent(string $component, SessionInterface $session): object
    {
        /** @var class-string<T> $class */
        $class = self::$COMPONENTS[$component] ?? $component;

        return new $class($session);
    }

    /**
     * 解析安全组件：同一会话内复用已创建的实例，避免每次获取都新建，
     * 使组件可以持有状态（组件只依赖会话，因此以会话为缓存键）.
     *
     * 缓存里只保存组件的弱引用：组件持有会话（缓存的 key），强引用组件
     * 会让 WeakMap 条目永远无法回收（见 $COMPONENT_CACHE 的说明）.
     * 组件实例由调用方持有，调用方释放后实例随之回收；内置组件
     * （Auth / CsrfToken / SessionFlash）的状态都落在会话里，重新创建
     * 后行为不变.
     *
     * @template T of object
     *
     * @param class-string<T> $component
     *
     * @return T
     */
    private static function resolveComponent(string $component, SessionInterface $session): object
    {
        $cache = self::$COMPONENT_CACHE ??= new \WeakMap();
        $components = $cache[$session] ?? [];
        $key = self::$COMPONENTS[$component] ?? $component;
        $reference = $components[$key] ?? null;
        $instance = $reference instanceof \WeakReference ? $reference->get() : null;
        if (!$instance instanceof $component) {
            $instance = self::createComponent($component, $session);
            $components = [$key => \WeakReference::create($instance)] + $components;
            $cache[$session] = $components;
        }

        return $instance;
    }

    public static function setComponent(string $component, string $implClass): void
    {
        static::$COMPONENTS[$component] = $implClass;
    }

    /**
     * 从配置读取安全组件实现类（application.web.security.components），
     * 使组件替换可以在装配期声明，而不必调用静态方法 setComponent().
     *
     * @param array<mixed> $components 组件接口 => 实现类名
     */
    public static function setComponents(array $components): void
    {
        foreach ($components as $component => $implClass) {
            if (is_string($component) && is_string($implClass)) {
                self::setComponent($component, $implClass);
            }
        }
    }
}
