<?php

declare(strict_types=1);

namespace E2eProcess;

use kuiper\task\QueueInterface;
use kuiper\task\TaskDrivers;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 任务投递入口与能力探测端点.
 */
#[Controller]
class TaskController extends AbstractController
{
    public function __construct(private readonly ContainerInterface $container)
    {
    }

    #[PostMapping('/task')]
    public function dispatchTask(): ResponseInterface
    {
        /** @var QueueInterface $queue */
        $queue = $this->container->get(QueueInterface::class);
        $taskId = $queue->put(new HelloTask('hello-from-http'))->getId();

        return $this->respondJson(['taskId' => $taskId, 'driver' => TaskDrivers::resolve()]);
    }

    #[GetMapping('/task-capability')]
    public function taskCapability(): ResponseInterface
    {
        // 驱动选择探测：未装配任何驱动时（不装 task 组件）为 disabled
        return $this->respondJson([
            'taskQueue' => $this->container->has(QueueInterface::class) ? TaskDrivers::resolve() : 'disabled',
        ]);
    }

    #[GetMapping('/ping')]
    public function ping(): ResponseInterface
    {
        return $this->respondJson(['pong' => true]);
    }

    private function respondJson(array $data): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
