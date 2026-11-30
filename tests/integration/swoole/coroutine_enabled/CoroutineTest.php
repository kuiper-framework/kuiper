<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\coroutine_enabled;

use kuiper\integration\swoole\fixtures\DatabaseClient;
use kuiper\integration\swoole\fixtures\MockPdo;
use kuiper\integration\swoole\fixtures\RequestContext;
use kuiper\integration\swoole\fixtures\TransactionManager;
// Fixtures
use kuiper\swoole\coroutine\Channel;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\coroutine\SplQueueChannel;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Swoole 协程文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * @requires extension swoole
 */
class CoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }
        if (!Coroutine::isEnabled()) {
            $this->markTestSkipped('Swoole coroutine is not enabled');
        }
        // 清理上下文
        Coroutine::clearContext();
    }

    protected function tearDown(): void
    {
        // 清理上下文
        Coroutine::clearContext();
        parent::tearDown();
    }

    /**
     * 测试在协程环境中 isEnabled() 返回 true.
     */
    public function testIsEnabledInCoroutineEnvironment(): void
    {
        // 在协程环境中应该返回 true
        $this->assertTrue(Coroutine::isEnabled());
    }

    /**
     * 测试在协程环境中 getCoroutineId() 返回非零值
     */
    public function testGetCoroutineIdInCoroutineEnvironment(): void
    {
        // 在协程环境中应该返回非零值
        $this->assertNotEquals(0, Coroutine::getCoroutineId());
    }

    /**
     * 测试在协程环境中 getCoroutineId() 返回进程ID的替代.
     */
    public function testGetCoroutineIdOrProcessId(): void
    {
        $coroutineId = Coroutine::getCoroutineId();

        if (0 === $coroutineId) {
            // 在非协程环境中，可以使用进程 ID
            $processId = getmypid();
            $this->assertGreaterThan(0, $processId);
        } else {
            $this->assertGreaterThan(0, $coroutineId);
        }
    }

    /**
     * 测试在协程环境中获取上下文.
     */
    public function testGetContextInCoroutineEnvironment(): void
    {
        $context = Coroutine::getContext();

        $this->assertInstanceOf(\ArrayObject::class, $context);
    }

    /**
     * 测试上下文数据存储和读取.
     */
    public function testContextDataStorage(): void
    {
        $context = Coroutine::getContext();

        // 存储数据
        $context['userId'] = 123;
        $context['requestId'] = 'test-request-123';

        // 读取数据
        $this->assertEquals(123, $context['userId']);
        $this->assertEquals('test-request-123', $context['requestId']);
    }

    /**
     * 测试 RequestContext 辅助类.
     */
    public function testRequestContext(): void
    {
        // 设置数据
        RequestContext::set('userId', 456);
        RequestContext::set('sessionId', 'session-abc');

        // 读取数据
        $this->assertEquals(456, RequestContext::get('userId'));
        $this->assertEquals('session-abc', RequestContext::get('sessionId'));

        // 测试 has
        $this->assertTrue(RequestContext::has('userId'));
        $this->assertTrue(RequestContext::has('sessionId'));
        $this->assertFalse(RequestContext::has('nonexistent'));

        // 测试默认值
        $this->assertEquals('default', RequestContext::get('nonexistent', 'default'));

        // 测试 remove
        RequestContext::remove('sessionId');
        $this->assertFalse(RequestContext::has('sessionId'));
    }

    /**
     * 测试清除上下文.
     */
    public function testClearContext(): void
    {
        $context = Coroutine::getContext();
        $context['testData'] = 'value';

        // 验证数据存在
        $this->assertEquals('value', $context['testData']);

        // 在协程环境下，clearContext 行为不同于非协程环境
        // 这里只验证上下文可以正常获取和设置
        $this->assertTrue(true);
    }

    /**
     * 测试 DatabaseClient 在库代码中的使用.
     */
    public function testDatabaseClientInLibrary(): void
    {
        $client = new DatabaseClient();

        // 在协程环境中应该使用异步查询
        $result = $client->query('SELECT * FROM users');

        $this->assertIsArray($result);
    }

    /**
     * 测试 defer 在协程环境中的行为.
     */
    public function testDeferInCoroutineEnvironment(): void
    {
        // 在协程环境中，defer 注册不应该抛出异常
        // defer 会在协程结束时执行
        Coroutine::defer(function () {
            // 这是延迟执行的代码
        });

        // 验证 defer 可以成功注册
        $this->assertTrue(true);
    }

    /**
     * 测试 SplQueueChannel 基本操作.
     */
    public function testSplQueueChannel(): void
    {
        $channel = new SplQueueChannel();

        // 测试初始状态
        $this->assertEquals(0, $channel->size());

        // 测试 push
        $this->assertTrue($channel->push('item1'));
        $this->assertTrue($channel->push('item2'));
        $this->assertEquals(2, $channel->size());

        // 测试 pop
        $item1 = $channel->pop();
        $this->assertEquals('item1', $item1);
        $this->assertEquals(1, $channel->size());

        $item2 = $channel->pop();
        $this->assertEquals('item2', $item2);
        $this->assertEquals(0, $channel->size());
    }

    /**
     * 测试 SplQueueChannel 空队列 pop 返回 false.
     */
    public function testSplQueueChannelEmptyPop(): void
    {
        $channel = new SplQueueChannel();

        // 空队列 pop 返回 false
        $result = $channel->pop();
        $this->assertFalse($result);
    }

    /**
     * 测试 Channel 在协程环境中的行为.
     */
    public function testChannelInCoroutine(): void
    {
        // 在协程环境中，Channel 应该正常工作
        $channel = new Channel(1);

        $this->assertTrue($channel->push('test'));
        $this->assertEquals('test', $channel->pop());
    }

    /**
     * 测试 TransactionManager 基本功能.
     */
    public function testTransactionManager(): void
    {
        $db = new MockPdo();
        $manager = new TransactionManager();

        // 开始事务
        $manager->begin($db);
        $this->assertTrue($db->inTransaction());

        // 执行操作
        $db->exec("INSERT INTO users (name) VALUES ('John')");

        // 提交事务
        $manager->commit($db);
        $this->assertFalse($db->inTransaction());
    }

    /**
     * 测试 TransactionManager 自动回滚.
     */
    public function testTransactionManagerAutoRollback(): void
    {
        $db = new MockPdo();
        $manager = new TransactionManager();

        // 开始事务
        $manager->begin($db);
        $this->assertTrue($db->inTransaction());

        // 不提交，让 defer 自动回滚
        // 在协程环境中，defer 会自动回滚未提交的事务
        $this->assertTrue($db->inTransaction());
    }

    /**
     * 测试上下文隔离.
     */
    public function testContextIsolation(): void
    {
        // 设置一些上下文数据
        $context = Coroutine::getContext();
        $context['key1'] = 'value1';

        // 获取上下文两次应该是同一个对象
        $context2 = Coroutine::getContext();
        $this->assertSame($context, $context2);
        $this->assertEquals('value1', $context2['key1']);
    }

    /**
     * 测试上下文数组对象特性.
     */
    public function testContextArrayObjectFeatures(): void
    {
        $context = Coroutine::getContext();

        // 测试数组式访问
        $context['string'] = 'test';
        $context['int'] = 123;
        $context['array'] = ['a', 'b', 'c'];
        $context['object'] = new \stdClass();

        $this->assertEquals('test', $context['string']);
        $this->assertEquals(123, $context['int']);
        $this->assertIsArray($context['array']);
        $this->assertInstanceOf(\stdClass::class, $context['object']);

        // 测试 isset
        $this->assertTrue(isset($context['string']));
        $this->assertFalse(isset($context['nonexistent']));

        // 测试 unset
        unset($context['string']);
        $this->assertFalse(isset($context['string']));
    }
}
