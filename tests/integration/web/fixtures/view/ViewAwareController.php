<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures\view;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use kuiper\web\view\ViewAwareInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 按文档的写法使用 ControllerTrait::render() 的控制器.
 */
#[Controller]
class ViewAwareController extends AbstractController implements ViewAwareInterface
{
    use ControllerTrait;

    #[GetMapping('/view-aware')]
    public function index(): ResponseInterface
    {
        return $this->render('hello', ['name' => 'World']);
    }
}
