<?php

declare(strict_types=1);

namespace kuiper\web\test\security;

use kuiper\web\security\AuthInterface;
use kuiper\web\security\GenericUserIdentity;
use kuiper\web\security\SecurityContext;
use kuiper\web\session\EphemeralSession;
use PHPUnit\Framework\TestCase;

/**
 * SecurityContext 组件缓存的回归测试.
 *
 * 审核 B1：组件缓存是静态 WeakMap，value（安全组件实例）的构造参数持有
 * $session，即 value 强引用了 WeakMap 的 key —— 弱引用语义失效，
 * 条目永远不会被回收。Swoole 常驻 worker 下每请求泄漏一个会话 +
 * 组件实例 + request 引用链，高 QPS 必然 OOM.
 */
class SecurityContextTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetComponentCache();
    }

    protected function tearDown(): void
    {
        $this->resetComponentCache();
    }

    /**
     * 会话释放后，WeakMap 条目必须归零.
     */
    public function testComponentCacheEntriesAreReleasedWithSession(): void
    {
        $sessions = $this->createSessionsWithComponents(5);
        $this->assertCount(5, $this->componentCache(), '会话存活期间每个会话一个缓存条目');

        // 释放会话（组件实例持有会话，会话释放后组件也应随之回收）
        $sessions = null;
        gc_collect_cycles();

        $this->assertCount(0, $this->componentCache(), '会话释放后缓存条目必须被回收');
    }

    /**
     * 同一会话内多次获取必须拿到同一个组件实例（对外行为不变）.
     */
    public function testSameSessionReusesComponentInstance(): void
    {
        $context = new SecurityContext(new EphemeralSession());

        $auth = $context->getAuth();
        $csrfToken = $context->getCsrfToken();
        $flash = $context->getFlash();

        $this->assertSame($auth, $context->getAuth());
        $this->assertSame($csrfToken, $context->getCsrfToken());
        $this->assertSame($flash, $context->getFlash());
    }

    /**
     * 不同会话之间不得共享组件实例.
     */
    public function testDifferentSessionsDoNotShareComponentInstance(): void
    {
        $one = new SecurityContext(new EphemeralSession());
        $other = new SecurityContext(new EphemeralSession());

        $this->assertNotSame($one->getAuth(), $other->getAuth());
    }

    /**
     * 组件实例被回收后重新创建，状态仍从会话中恢复（内置组件的状态
     * 都落在会话里，实例可重建不改变行为）.
     */
    public function testAuthenticationStateSurvivesComponentRecreation(): void
    {
        $session = new EphemeralSession();
        $context = new SecurityContext($session);
        $context->getAuth()->login(new GenericUserIdentity(['id' => '42', 'username' => 'tester']));

        // 丢掉组件实例（缓存里只有弱引用），重新获取仍是已登录状态
        $fresh = new SecurityContext($session);

        $this->assertInstanceOf(AuthInterface::class, $fresh->getAuth());
        $this->assertTrue($fresh->getAuth()->isAuthorized());
        $this->assertFalse($fresh->getAuth()->isGuest());
    }

    /**
     * 创建若干会话并各自取一遍安全组件，返回会话数组（保持会话存活）.
     *
     * @return array<int, \kuiper\web\session\SessionInterface>
     */
    private function createSessionsWithComponents(int $count): array
    {
        $sessions = [];
        for ($i = 0; $i < $count; ++$i) {
            $session = new EphemeralSession();
            $context = new SecurityContext($session);
            $context->getAuth();
            $context->getCsrfToken();
            $context->getFlash();
            $sessions[] = $session;
        }

        return $sessions;
    }

    /**
     * 读取组件缓存（私有静态属性）.
     */
    private function componentCache(): \WeakMap
    {
        $property = new \ReflectionProperty(SecurityContext::class, 'COMPONENT_CACHE');
        $property->setAccessible(true);
        $cache = $property->getValue();

        return $cache instanceof \WeakMap ? $cache : new \WeakMap();
    }

    /**
     * 重置组件缓存，避免用例之间互相影响.
     */
    private function resetComponentCache(): void
    {
        $property = new \ReflectionProperty(SecurityContext::class, 'COMPONENT_CACHE');
        $property->setAccessible(true);
        $property->setValue(null, new \WeakMap());
    }
}
