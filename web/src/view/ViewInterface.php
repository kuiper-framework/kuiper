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

interface ViewInterface
{
    /**
     * Renders a template.
     *
     * @param string       $name    The template name
     * @param array<mixed> $context An array of parameters to pass to the template
     *
     * @return string The rendered template
     */
    public function render(string $name, array $context = []): string;
}
