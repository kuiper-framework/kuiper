<?php

declare(strict_types=1);

namespace kuiper\web\view;

use PHPUnit\Framework\TestCase;

class PhpViewRenderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/kuiper-phpview-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        file_put_contents($this->dir.'/zero.php', '<?= 0 ?>');
        file_put_contents($this->dir.'/false.php', '<?= false ?>');
        file_put_contents($this->dir.'/greet.php', 'Hello <?= htmlspecialchars($who) ?>');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*.php') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testRendersZeroAsString(): void
    {
        $this->assertSame('0', (new PhpView($this->dir))->render('zero'));
    }

    public function testRendersFalsyOutputAsEmptyString(): void
    {
        $this->assertSame('', (new PhpView($this->dir))->render('false'));
    }

    public function testRendersContextVariables(): void
    {
        $this->assertSame('Hello &lt;b&gt;', (new PhpView($this->dir))->render('greet', ['who' => '<b>']));
    }

    public function testTemplateVariablesShadowingInternalNamesAreNotDropped(): void
    {
        // 模板变量叫 name / context / content 时，不能被 PhpView 自己的参数或局部变量顶掉
        file_put_contents($this->dir.'/shadow.php', '<?= $name ?>|<?= $context ?>|<?= $content ?>');

        $this->assertSame(
            'Alice|ctx|body',
            (new PhpView($this->dir))->render('shadow', ['name' => 'Alice', 'context' => 'ctx', 'content' => 'body'])
        );
    }
}
