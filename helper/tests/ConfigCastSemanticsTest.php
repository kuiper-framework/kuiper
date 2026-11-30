<?php

declare(strict_types=1);

namespace kuiper\helper;

use PHPUnit\Framework\TestCase;

/**
 * Config 取值方法保持 PHP 强制转换语义：只有键不存在时才返回默认值。
 */
class ConfigCastSemanticsTest extends TestCase
{
    private Config $config;

    protected function setUp(): void
    {
        $this->config = Config::create([
            'flag' => true,
            'off' => false,
            'port' => '8080',
            'text' => 'abc',
            'zero' => '0',
            'sec' => ['a' => 1],
            'empty' => [],
        ]);
    }

    public function testGetIntCastsLikePhp(): void
    {
        $this->assertSame(1, $this->config->getInt('flag'));
        $this->assertSame(0, $this->config->getInt('off'));
        $this->assertSame(8080, $this->config->getInt('port'));
        $this->assertSame(0, $this->config->getInt('text'));
        $this->assertSame(1, $this->config->getInt('sec'));
        $this->assertSame(0, $this->config->getInt('empty'));
    }

    public function testGetFloatCastsLikePhp(): void
    {
        $this->assertSame(1.0, $this->config->getFloat('flag'));
        $this->assertSame(1.5, $this->config->getFloat('ratio', 1.5));
        $this->assertSame(1.5, $this->config->getNumber('missing', 1.5));
    }

    public function testGetBoolCastsLikePhp(): void
    {
        $this->assertTrue($this->config->getBool('flag'));
        $this->assertFalse($this->config->getBool('off'));
        $this->assertTrue($this->config->getBool('port'));
        $this->assertFalse($this->config->getBool('zero'));
        $this->assertTrue($this->config->getBool('sec'));
        $this->assertFalse($this->config->getBool('empty'));
        $this->assertFalse($this->config->getBool('missing'));
    }

    public function testGetStringCastsLikePhp(): void
    {
        $this->assertSame('1', $this->config->getString('flag'));
        $this->assertSame('', $this->config->getString('off'));
        $this->assertSame('', $this->config->getString('missing'));
        $this->assertSame('x', $this->config->getString('missing', 'x'));
    }

    public function testDefaultsAreOnlyUsedForMissingKeys(): void
    {
        $this->assertSame(7, $this->config->getInt('missing', 7));
        $this->assertSame('d', $this->config->getString('missing', 'd'));
        $this->assertSame(1, $this->config->getInt('flag', 7));
    }
}
