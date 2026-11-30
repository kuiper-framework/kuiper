<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 只抛出异常的控制器（错误处理测试用）.
 */
#[Controller]
class FailingController extends AbstractController
{
    #[GetMapping('/failing/runtime')]
    public function runtimeException(): ResponseInterface
    {
        throw new \RuntimeException('controller failure');
    }
}
