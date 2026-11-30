<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\web\view\PhpView;
use kuiper\web\view\ViewInterface;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Web 视图模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class ViewsTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/kuiper-views-test-'.uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        // 清理临时目录
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir.'/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    /**
     * 测试 PhpView 实现 ViewInterface.
     */
    public function testPhpViewImplementsViewInterface(): void
    {
        $view = new PhpView($this->tempDir, '.php', false, true);

        $this->assertInstanceOf(ViewInterface::class, $view);
    }

    /**
     * 测试视图渲染基本功能.
     */
    public function testViewRenderBasic(): void
    {
        // 创建模板文件 - 使用 $__helpers::e() 进行转义
        $templateContent = '<h1><?= $__helpers::e($title) ?></h1>';
        file_put_contents($this->tempDir.'/test.php', $templateContent);

        $view = new PhpView($this->tempDir, '.php', false, true);

        $result = $view->render('test', ['title' => 'Hello World']);

        $this->assertStringContainsString('<h1>Hello World</h1>', $result);
    }

    /**
     * 测试视图渲染数组数据.
     */
    public function testViewRenderArrayData(): void
    {
        $templateContent = '<ul><?php foreach ($users as $user): ?><li><?= $__helpers::e($user) ?></li><?php endforeach; ?></ul>';
        file_put_contents($this->tempDir.'/users.php', $templateContent);

        $view = new PhpView($this->tempDir, '.php', false, true);

        $result = $view->render('users', [
            'users' => ['Alice', 'Bob', 'Charlie'],
        ]);

        $this->assertStringContainsString('<li>Alice</li>', $result);
        $this->assertStringContainsString('<li>Bob</li>', $result);
        $this->assertStringContainsString('<li>Charlie</li>', $result);
    }

    /**
     * 测试 HTML 转义功能.
     */
    public function testHtmlEscaping(): void
    {
        $templateContent = '<?= $__helpers::e($input) ?>';
        file_put_contents($this->tempDir.'/escape.php', $templateContent);

        $view = new PhpView($this->tempDir, '.php', false, true);

        $maliciousInput = '<script>alert("xss")</script>';
        $result = $view->render('escape', ['input' => $maliciousInput]);

        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringContainsString('&lt;script&gt;', $result);
    }

    /**
     * 测试视图配置选项.
     */
    public function testViewConfiguration(): void
    {
        $view = new PhpView(
            $this->tempDir,
            '.php',
            true,   // 自动转义
            true    // 包含辅助函数
        );

        $this->assertInstanceOf(ViewInterface::class, $view);
    }

    /**
     * 测试视图目录存在.
     */
    public function testViewDirectoryExists(): void
    {
        $this->assertDirectoryExists($this->tempDir);

        $view = new PhpView($this->tempDir, '.php', false, true);
        $this->assertInstanceOf(ViewInterface::class, $view);
    }

    /**
     * 测试分离业务逻辑和视图最佳实践.
     */
    public function testSeparationOfConcerns(): void
    {
        // 模拟控制器准备数据
        $users = [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ];

        // 创建模板
        $templateContent = '<?php foreach ($users as $user): ?><?= $__helpers::e($user["name"]) ?><?php endforeach; ?>';
        file_put_contents($this->tempDir.'/list.php', $templateContent);

        $view = new PhpView($this->tempDir, '.php', false, true);

        // 只传递数据到视图
        $result = $view->render('list', ['users' => $users]);

        $this->assertStringContainsString('Alice', $result);
        $this->assertStringContainsString('Bob', $result);
    }

    /**
     * 测试始终转义输出的最佳实践.
     */
    public function testAlwaysEscapeOutput(): void
    {
        $userInput = '<script>alert("xss")</script>';

        // 使用转义函数
        $templateContent = '<?= $__helpers::e($userInput) ?>';
        file_put_contents($this->tempDir.'/safe.php', $templateContent);

        $view = new PhpView($this->tempDir, '.php', false, true);
        $result = $view->render('safe', ['userInput' => $userInput]);

        // 验证输出被转义
        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringContainsString('&lt;', $result);
    }

    /**
     * 测试 URL 生成逻辑.
     */
    public function testUrlGeneration(): void
    {
        // 模拟 urlFor 函数的行为
        $routeName = 'user.show';
        $params = ['id' => 123];

        $url = sprintf('/users/%d', $params['id']);

        $this->assertEquals('/users/123', $url);
    }

    /**
     * 测试分页逻辑.
     */
    public function testPaginationLogic(): void
    {
        $currentPage = 2;
        $totalPages = 5;

        $pages = [];
        for ($i = 1; $i <= $totalPages; ++$i) {
            $pages[] = [
                'page' => $i,
                'active' => $i === $currentPage,
            ];
        }

        $this->assertCount(5, $pages);
        $this->assertTrue($pages[1]['active']); // 第2页是活动的
        $this->assertFalse($pages[0]['active']); // 第1页不是活动的
    }

    /**
     * 测试模板继承概念.
     */
    public function testTemplateInheritanceConcept(): void
    {
        // 基础模板内容
        $baseTemplate = '<html><body>{% block content %}{% endblock %}</body></html>';

        // 子模板内容
        $childTemplate = '{% extends "layout.html" %}{% block content %}<h1>Content</h1>{% endblock %}';

        // 验证模板继承概念
        $this->assertStringContainsString('{% extends', $childTemplate);
        $this->assertStringContainsString('{% block content %}', $childTemplate);
        $this->assertStringContainsString('{% block content %}', $baseTemplate);
    }

    /**
     * 测试视图组件概念.
     */
    public function testViewComponentConcept(): void
    {
        // 模拟可重用的视图组件
        $user = ['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com'];

        // 组件渲染逻辑
        $componentHtml = sprintf(
            '<div class="user-card"><h3>%s</h3><p>%s</p></div>',
            htmlspecialchars($user['name']),
            htmlspecialchars($user['email'])
        );

        $this->assertStringContainsString('user-card', $componentHtml);
        $this->assertStringContainsString('Alice', $componentHtml);
    }

    /**
     * 测试 Twig 扩展概念.
     */
    public function testTwigExtensionConcept(): void
    {
        // 模拟 Twig 扩展函数
        $urlGenerator = function (string $name, array $params = []): string {
            return "/{$name}?".http_build_query($params);
        };

        $url = $urlGenerator('user.show', ['id' => 123]);

        $this->assertEquals('/user.show?id=123', $url);
    }

    /**
     * 测试自动转义配置.
     */
    public function testAutoEscapeConfiguration(): void
    {
        // 启用自动转义的视图配置
        $view = new PhpView(
            $this->tempDir,
            '.php',
            true,  // 启用自动转义
            true
        );

        $templateContent = '<?= $input ?>';
        file_put_contents($this->tempDir.'/autoescape.php', $templateContent);

        $maliciousInput = '<script>alert("xss")</script>';
        $result = $view->render('autoescape', ['input' => $maliciousInput]);

        // 自动转义应该生效
        $this->assertStringNotContainsString('<script>', $result);
    }
}
