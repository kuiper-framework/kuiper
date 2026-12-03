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

namespace kuiper\helper;

use PHPUnit\Framework\TestCase;

class ComposerJsonTest extends TestCase
{
    private string $validJsonPath;
    private string $invalidJsonPath;
    private string $emptyJsonPath;

    protected function setUp(): void
    {
        $this->validJsonPath = sys_get_temp_dir().'/composer_valid.json';
        $this->invalidJsonPath = sys_get_temp_dir().'/composer_invalid.json';
        $this->emptyJsonPath = sys_get_temp_dir().'/composer_empty.json';

        // 创建有效的 JSON 文件
        file_put_contents($this->validJsonPath, json_encode([
            'name' => 'test/test',
            'version' => '1.0.0',
        ]));

        // 创建无效的 JSON 文件
        file_put_contents($this->invalidJsonPath, '{invalid json}');

        // 创建空的 JSON 文件
        file_put_contents($this->emptyJsonPath, '{}');
    }

    protected function tearDown(): void
    {
        if (file_exists($this->validJsonPath)) {
            unlink($this->validJsonPath);
        }
        if (file_exists($this->invalidJsonPath)) {
            unlink($this->invalidJsonPath);
        }
        if (file_exists($this->emptyJsonPath)) {
            unlink($this->emptyJsonPath);
        }
    }

    public function testReadWithValidJson(): void
    {
        $config = ComposerJson::read($this->validJsonPath);

        $this->assertInstanceOf(Config::class, $config);
        $this->assertEquals('test/test', $config->get('name'));
        $this->assertEquals('1.0.0', $config->get('version'));
    }

    public function testReadWithInvalidPathThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot read composer.json');

        ComposerJson::read('/nonexistent/path/composer.json');
    }

    public function testReadWithInvalidJsonThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Failed to parse composer.json/');

        ComposerJson::read($this->invalidJsonPath);
    }

    public function testReadWithEmptyJsonThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid composer.json');

        ComposerJson::read($this->emptyJsonPath);
    }

    public function testReadReturnsConfigObject(): void
    {
        $config = ComposerJson::read($this->validJsonPath);

        $this->assertInstanceOf(Config::class, $config);
        $this->assertIsArray($config->toArray());
        $this->assertArrayHasKey('name', $config->toArray());
    }

    public function testDetectInCurrentDirectory(): void
    {
        // 从测试所在目录向上探测 composer.json：
        // monorepo 布局命中 helper/composer.json，拆包仓布局命中仓根 composer.json
        $path = ComposerJson::detect(__DIR__);

        $this->assertStringContainsString('composer.json', $path);
        $this->assertFileExists($path);
    }

    public function testDetectFailsWhenNoComposerJson(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot detect project path');

        // 使用一个不包含 composer.json 的目录
        $tempDir = sys_get_temp_dir().'/test_no_composer_'.uniqid();
        mkdir($tempDir);

        try {
            ComposerJson::detect($tempDir);
        } finally {
            rmdir($tempDir);
        }
    }
}
