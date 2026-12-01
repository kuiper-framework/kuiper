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

namespace kuiper\web\view;

use kuiper\web\exception\ViewException;

class PhpView implements ViewInterface
{
    public function __construct(
        private readonly string $baseDir,
        private readonly string $extension = '.php',
        private readonly bool $autoEscape = false,
        private readonly bool $includeHelpers = true,
    ) {
    }

    public function render(string $name, array $context = []): string
    {
        $file = $this->baseDir.'/'.$name.$this->extension;
        // 校验模板文件位于模板目录之内，防止 $name 携带 ../ 读取目录外文件
        $realFile = realpath($file);
        $realBase = realpath($this->baseDir);
        if (false === $realFile || false === $realBase
            || !str_starts_with($realFile, $realBase.DIRECTORY_SEPARATOR)) {
            throw new ViewException(sprintf('模板 "%s" 不存在或超出模板目录', $name));
        }

        return $this->renderTemplate($realFile, $this->prepareContext($context));
    }

    /**
     * 在独立的方法里执行模板：模板的变量表就是这个方法的作用域，
     * 参数名用几乎不会与模板变量重名的写法，否则 extract(EXTR_SKIP) 会跳过同名变量
     * （例如模板里的 $name 会被模板名顶掉）.
     *
     * @param array<mixed> $__templateContext
     */
    private function renderTemplate(string $__viewFile, array $__templateContext): string
    {
        extract($__templateContext, EXTR_SKIP);
        unset($__templateContext);

        ob_start();
        include $__viewFile;
        $content = ob_get_clean();

        return false === $content ? '' : $content;
    }

    /**
     * 准备视图上下文.
     *
     * - 如果启用自动转义，转义所有标量值
     * - 如果启用，注入 ViewHelpers
     *
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    private function prepareContext(array $context): array
    {
        if ($this->autoEscape) {
            $escaped = $this->escapeContext($context);
            $context = is_array($escaped) ? $escaped : [];
        }

        if ($this->includeHelpers) {
            $context['__helpers'] = new ViewHelpers();
        }

        return $context;
    }

    /**
     * 递归转义上下文中的所有值.
     *
     * @param mixed $context
     *
     * @return mixed
     */
    private function escapeContext(mixed $context): mixed
    {
        if (is_scalar($context) || $context instanceof \Stringable) {
            return htmlspecialchars(
                (string) $context,
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
        }

        if (is_array($context)) {
            return array_map([$this, 'escapeContext'], $context);
        }

        return $context;
    }
}
