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

namespace kuiper\http\client\request;

/**
 * 原始 Guzzle 请求选项载体（与 PSR-7 的 Request 无关）.
 *
 * 作为 #[RequestMapping] 方法的参数类型时，该参数独占本次请求的全部
 * Guzzle 选项（见 {@see \kuiper\http\client\HttpRpcExecutorFactory::buildOptions()}），
 * 其余参数与已收集的 query 会被忽略。
 *
 * @deprecated 类名与 PSR-7 Request 混淆，语义（独占选项）也未在接口层面表达；
 *             建议改用 #[QueryParam]/#[HttpHeader] 声明参数。下个 major
 *             将更名为 RawRequestOptions 或移除。
 */
class Request
{
    /**
     * @param array<mixed> $options raw Guzzle request options
     */
    public function __construct(private readonly array $options)
    {
    }

    /**
     * @return array<mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }
}
