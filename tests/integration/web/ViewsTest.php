<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\web\view\PhpView;
use kuiper\web\view\TwigView;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * 视图渲染：PhpView 与 TwigView 真实渲染模板.
 */
class ViewsTest extends TestCase
{
    private string $templateDir;

    protected function setUp(): void
    {
        $this->templateDir = __DIR__.'/fixtures/view/templates';
    }

    public function testPhpViewRendersTemplateWithContext(): void
    {
        $view = new PhpView($this->templateDir);

        $this->assertSame('<h1>Hello, World!</h1>', trim($view->render('hello', ['name' => 'World'])));
    }

    public function testPhpViewEscapesContextWhenAutoEscapeEnabled(): void
    {
        $view = new PhpView($this->templateDir, '.php', true);

        // autoEscape 在渲染前对上下文统一转义（raw.php 直接输出变量）
        $html = trim($view->render('raw', ['name' => '<script>']));

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testTwigViewRendersTemplateWithContext(): void
    {
        $twig = new Environment(new FilesystemLoader($this->templateDir));
        $view = new TwigView($twig, '.twig');

        $this->assertSame('<h1>Hello, World!</h1>', trim($view->render('page', ['name' => 'World'])));
    }

    public function testTwigViewEscapesByDefault(): void
    {
        $twig = new Environment(new FilesystemLoader($this->templateDir));
        $view = new TwigView($twig, '.twig');

        $html = $view->render('page', ['name' => '<script>']);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }
}
