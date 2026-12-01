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

namespace kuiper\runtime\tests;

use kuiper\runtime\Runtime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Runtime\GenericRuntime;

class RuntimeTest extends TestCase
{
    public function testMissingProjectDirThrowsReadableError(): void
    {
        // SymfonyRuntime/GenericRuntime 不提供 project_dir 默认值；此前直接取
        // $this->options['project_dir'] 得到 Undefined array key 警告 + TypeError，
        // 与真正原因无关。现在应抛出指明 project_dir 选项缺失的异常
        $runtime = (new \ReflectionClass(Runtime::class))->newInstanceWithoutConstructor();
        $options = new \ReflectionProperty(GenericRuntime::class, 'options');
        $options->setValue($runtime, []);

        $getBasePath = new \ReflectionMethod(Runtime::class, 'getBasePath');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('project_dir');
        $getBasePath->invoke($runtime);
    }
}
