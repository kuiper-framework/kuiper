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

namespace kuiper\http\client\attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
class RequestMapping
{
    public function __construct(
        private readonly string $path,
        private readonly string $method = '',
    ) {
        // method 为空要到发起请求时才会被 Guzzle 以 "Method must be a non-empty string"
        // 报错，很难定位到注解；构造时立即失败并指名注解
        if ('' === $method) {
            throw new \InvalidArgumentException('RequestMapping requires a non-empty HTTP method, e.g. #[RequestMapping(\'/path\', \'POST\')]');
        }
    }

    /**
     * @return string
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return string
     */
    public function getMethod(): string
    {
        return $this->method;
    }
}
