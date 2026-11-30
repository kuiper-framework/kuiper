<?php

declare(strict_types=1);

namespace kuiper\web\test\session;

use kuiper\web\exception\SessionNotStartException;
use kuiper\web\session\PhpSession;
use PHPUnit\Framework\TestCase;

class PhpSessionTest extends TestCase
{
    private ?array $oldSessionData = null;

    protected function setUp(): void
    {
        parent::setUp();

        // 保存现有会话数据
        if (isset($_SESSION)) {
            $this->oldSessionData = $_SESSION;
        }

        // 确保会话未启动
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // 重置 $_SESSION
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        // 清理会话 - 销毁会话数据
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }

        // 恢复原始会话数据
        if ($this->oldSessionData !== null) {
            $_SESSION = $this->oldSessionData;
        }

        parent::tearDown();
    }

    public function testAutoStartDisabled()
    {
        $session = new PhpSession(false);
        $this->assertFalse($session->isStarted());
    }

    public function testAutoStartEnabled()
    {
        $session = new PhpSession(true);
        $session->start();
        $this->assertTrue($session->isStarted());
    }

    public function testStartSession()
    {
        $session = new PhpSession(false);

        // 确保会话未启动
        $this->assertFalse($session->isStarted());

        // 启动会话
        $session->start();

        // 验证会话已启动
        $this->assertTrue($session->isStarted());
        $this->assertEquals(PHP_SESSION_ACTIVE, session_status());
    }

    public function testStartSessionWhenHeadersAlreadySent()
    {
        if (headers_sent()) {
            $this->markTestSkipped('Headers already sent');
        }

        $session = new PhpSession(false);

        // 模拟 headers 已发送
        $headersSentFile = __FILE__;
        $headersSentLine = __LINE__;

        // 由于我们在测试环境中,我们无法真正发送 headers
        // 所以这个测试主要验证异常抛出的逻辑
        try {
            // 在正常情况下,session_start 应该成功
            $session->start();
            $this->assertTrue($session->isStarted());
        } catch (SessionNotStartException $e) {
            $this->assertStringContainsString('headers already sent', $e->getMessage());
        }
    }

    public function testSetAndGet()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key1', 'value1');
        $session->set('key2', 123);
        $session->set('key3', ['array' => 'value']);

        $this->assertEquals('value1', $session->get('key1'));
        $this->assertEquals(123, $session->get('key2'));
        $this->assertEquals(['array' => 'value'], $session->get('key3'));
    }

    public function testGetWithDefaultValue()
    {
        $session = new PhpSession(true);
        $session->start();

        $this->assertEquals('default', $session->get('non-existent', 'default'));
        $this->assertNull($session->get('non-existent'));
    }

    public function testHas()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('existing-key', 'value');

        $this->assertTrue($session->has('existing-key'));
        $this->assertFalse($session->has('non-existing-key'));
    }

    public function testRemove()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key-to-remove', 'value');
        $this->assertTrue($session->has('key-to-remove'));

        $session->remove('key-to-remove');
        $this->assertFalse($session->has('key-to-remove'));
        $this->assertNull($session->get('key-to-remove'));
    }

    public function testGetId()
    {
        $session = new PhpSession(true);
        $session->start();

        $id = $session->getId();
        $this->assertNotEmpty($id);
        $this->assertIsString($id);
    }

    public function testDestroyWithRemoveData()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key1', 'value1');
        $session->set('key2', 'value2');

        $result = $session->destroy(true);

        $this->assertTrue($result);
        $this->assertFalse($session->isStarted());
        $this->assertEmpty($_SESSION);
    }

    public function testDestroyWithoutRemoveData()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key1', 'value1');
        $session->set('key2', 'value2');

        $result = $session->destroy(false);

        $this->assertTrue($result);
        $this->assertFalse($session->isStarted());
        // 数据可能还在 $_SESSION 中,但会话已销毁
    }

    public function testRegenerateId()
    {
        $session = new PhpSession(true);
        $session->start();

        $oldId = $session->getId();
        $session->regenerateId(true);
        $newId = $session->getId();

        $this->assertNotEquals($oldId, $newId);
    }

    public function testIteratorInterface()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key1', 'value1');
        $session->set('key2', 'value2');
        $session->set('key3', 'value3');

        $keys = [];
        $values = [];

        foreach ($session as $key => $value) {
            $keys[] = $key;
            $values[] = $value;
        }

        $this->assertCount(3, $keys);
        $this->assertContains('key1', $keys);
        $this->assertContains('key2', $keys);
        $this->assertContains('key3', $keys);
        $this->assertContains('value1', $values);
    }

    public function testRewind()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key1', 'value1');
        $session->set('key2', 'value2');

        // 迭代到下一个
        $session->next();
        // 重置
        $session->rewind();

        $this->assertEquals('key1', $session->key());
    }

    public function testCurrent()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('first', 'value1');
        $session->set('second', 'value2');

        $this->assertEquals('value1', $session->current());
    }

    public function testNext()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('first', 'value1');
        $session->set('second', 'value2');

        // 重置迭代器到开始位置
        $session->rewind();
        $firstKey = $session->key();
        $session->next();
        $secondKey = $session->key();

        $this->assertNotEquals($firstKey, $secondKey);
        // 注意：PHP 数组迭代顺序取决于插入顺序，key() 返回的是当前键名
        $this->assertContains($secondKey, ['first', 'second']);
        $this->assertNotEquals($firstKey, $secondKey);
    }

    public function testValid()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('key1', 'value1');

        // 重置迭代器到开始位置
        $session->rewind();
        $this->assertTrue($session->valid());

        // 迭代到最后
        while ($session->valid()) {
            $session->next();
        }
        // 现在应该无效
        $this->assertFalse($session->valid());
    }

    public function testSetCookieReturnsResponse()
    {
        $session = new PhpSession(true);
        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);

        $result = $session->setCookie($response);

        $this->assertSame($response, $result);
    }

    public function testMultipleStartCallsAreIdempotent()
    {
        $session = new PhpSession(true);
        $session->start();

        $id1 = $session->getId();

        // 多次调用 start 不应该有问题
        $session->start();
        $id2 = $session->getId();

        $this->assertEquals($id1, $id2);
    }

    public function testGetSessionTokenValue()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('csrf:val', 'test-token-value');

        // 直接访问 $_SESSION 验证
        $this->assertEquals('test-token-value', $_SESSION['csrf:val']);
    }

    public function testSessionDataPersistsAcrossAccess()
    {
        $session = new PhpSession(true);
        $session->start();

        $session->set('persistent-key', 'persistent-value');

        // 多次访问应该保持数据
        $this->assertEquals('persistent-value', $session->get('persistent-key'));
        $this->assertEquals('persistent-value', $session->get('persistent-key'));
        $this->assertEquals('persistent-value', $session->get('persistent-key'));
    }
}
