<?php

declare(strict_types=1);

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace kuiper\web\exception;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;

/**
 * HTTP 速率限制超出异常.
 */
class HttpRateLimitExceededException extends HttpException
{
    private readonly int $reset;

    public function __construct(
        ServerRequestInterface $request,
        string $message = 'Rate limit exceeded',
        int $reset = 0,
    ) {
        parent::__construct($request, $message, 429);
        $this->reset = $reset;
    }

    public function getReset(): int
    {
        return $this->reset;
    }
}
