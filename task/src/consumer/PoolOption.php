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

namespace kuiper\task\consumer;

use kuiper\task\beanstalk\EndpointResolverInterface;

/**
 * 消费编排池配置（自 job-queue JobConsumerOption 收敛）.
 *
 * env 键（装配处解析，见 TaskPoolConfiguration）：
 *  - TASK_POOL_TUBES：tube 并发配置，支持 `default=2&important=4`、
 *    JSON `[{"tube":"default","concurrency":2}]` 或数字（默认 tube 并发）；
 *  - TASK_POOL_MAX_JOB_REQUEST：单 worker 周期重启阈值（默认 1000，
 *    处理满自动退出由 master 拉起，防长生命周期内存泄漏）；
 *  - TASK_POOL_DRAIN_TIMEOUT：master 停止时等待 worker 优雅退出的
 *    上限秒（默认 10，超时升级 SIGKILL；k8s 下应小于
 *    terminationGracePeriodSeconds）；
 *  - TASK_POOL_HEALTH_FILE：健康文件路径（未配置禁用健康检查）；
 *  - TASK_POOL_PID_PATH：pid 文件目录（--stop 需要）；
 *  - TASK_POOL_ENDPOINT_REFRESH_INTERVAL：端点重解析周期秒（默认 30，
 *    SRV 动态端点专用）；
 *  - 静态端点列表 / SRV 记录名沿用 beanstalkd 驱动的
 *    TASK_BEANSTALK_ENDPOINTS / TASK_BEANSTALK_SRV_NAME.
 */
class PoolOption
{
    /**
     * @var array<int, array{host: string, port: int}>
     */
    private array $endpoints = [];

    /**
     * 动态端点来源（SRV）：存在时 master 按周期重新解析做槽位 diff 自愈.
     */
    private ?EndpointResolverInterface $endpointResolver = null;

    /**
     * @var array<int, array{tube: string, concurrency: int}>
     */
    private array $tubeConfig = [];

    private int $maxJobRequest = 1000;

    private int $drainTimeout = 10;

    private ?string $healthFile = null;

    private ?string $pidPath = null;

    private int $endpointRefreshInterval = 30;

    private int $sleepInterval = 1;

    public function __construct(
        private readonly string $defaultTube = 'default',
    ) {
    }

    public function getDefaultTube(): string
    {
        return $this->defaultTube;
    }

    /**
     * @param array<int, array{host: string, port: int}> $endpoints
     */
    public function setEndpoints(array $endpoints): void
    {
        $normalized = [];
        foreach ($endpoints as $endpoint) {
            $host = (string) $endpoint['host'];
            $port = (int) $endpoint['port'];
            if ('' === $host || $port <= 0) {
                throw new \InvalidArgumentException('Invalid endpoint: '.json_encode($endpoint));
            }
            $normalized[] = ['host' => $host, 'port' => $port];
        }
        $this->endpoints = $normalized;
        if ([] === $this->tubeConfig) {
            $this->tubeConfig = [
                ['tube' => $this->defaultTube, 'concurrency' => 1],
            ];
        }
    }

    /**
     * @return array<int, array{host: string, port: int}>
     */
    public function getEndpoints(): array
    {
        return $this->endpoints;
    }

    public function setEndpointResolver(?EndpointResolverInterface $resolver): void
    {
        $this->endpointResolver = $resolver;
    }

    public function getEndpointResolver(): ?EndpointResolverInterface
    {
        return $this->endpointResolver;
    }

    /**
     * tube 并发配置：支持数字（默认 tube 并发）、`tube=并发&tube2=并发2`
     * 查询串、JSON 数组或 [['tube'=>..,'concurrency'=>..],..] 数组.
     *
     * @param int|string|array<mixed>|null $tubes
     */
    public function setTubeConfig(int|string|array|null $tubes): void
    {
        if (null === $tubes || '' === $tubes) {
            return;
        }
        $this->tubeConfig = $this->createTubeConfig($tubes);
    }

    /**
     * @param int|string|array<mixed> $tubes
     *
     * @return array<int, array{tube: string, concurrency: int}>
     */
    private function createTubeConfig(int|string|array $tubes): array
    {
        $config = [];
        if (\is_int($tubes)) {
            $config = [['tube' => $this->defaultTube, 'concurrency' => $tubes]];
        } elseif (\is_string($tubes)) {
            $tubes = trim($tubes);
            if (str_starts_with($tubes, '[')) {
                $parsed = json_decode($tubes, true);
                if (!\is_array($parsed)) {
                    throw new \InvalidArgumentException('Invalid tube config: '.$tubes);
                }
                $config = $parsed;
            } else {
                parse_str($tubes, $arr);
                foreach ($arr as $tube => $concurrency) {
                    $config[] = ['tube' => (string) $tube, 'concurrency' => (int) $concurrency];
                }
            }
        } else {
            $config = $tubes;
        }
        foreach ($config as $tube) {
            if (!\is_array($tube) || !isset($tube['tube'], $tube['concurrency']) || !\is_string($tube['tube'])) {
                throw new \InvalidArgumentException('Invalid tube config: '.json_encode($tube));
            }
            if ((int) $tube['concurrency'] < 1) {
                throw new \InvalidArgumentException('Tube concurrency must be >= 1: '.json_encode($tube));
            }
        }
        if ([] === $config) {
            throw new \InvalidArgumentException('Tube config must not be empty');
        }
        if (!in_array($this->defaultTube, array_column($config, 'tube'), true)) {
            // 消费编排必须覆盖默认 tube：投递端 PutOptions::tube 未指定时
            // 落在驱动默认 tube，漏配会让默认队列堆积无人消费
            throw new \InvalidArgumentException("Tube {$this->defaultTube} not found in tube config");
        }

        return array_map(static fn (array $tube): array => [
            'tube' => (string) $tube['tube'],
            'concurrency' => (int) $tube['concurrency'],
        ], $config);
    }

    /**
     * @return array<int, array{tube: string, concurrency: int}>
     */
    public function getTubeConfig(): array
    {
        return $this->tubeConfig;
    }

    public function setMaxJobRequest(int $maxJobRequest): void
    {
        if ($maxJobRequest < 1) {
            throw new \InvalidArgumentException('maxJobRequest must be >= 1');
        }
        $this->maxJobRequest = $maxJobRequest;
    }

    public function getMaxJobRequest(): int
    {
        return $this->maxJobRequest;
    }

    public function setDrainTimeout(int $drainTimeout): void
    {
        if ($drainTimeout < 1) {
            throw new \InvalidArgumentException('drainTimeout must be >= 1');
        }
        $this->drainTimeout = $drainTimeout;
    }

    public function getDrainTimeout(): int
    {
        return $this->drainTimeout;
    }

    public function setHealthFile(?string $healthFile): void
    {
        $this->healthFile = $healthFile;
    }

    public function getHealthFile(): ?string
    {
        return $this->healthFile;
    }

    public function setPidPath(?string $pidPath): void
    {
        $this->pidPath = $pidPath;
    }

    public function getPidPath(): ?string
    {
        return $this->pidPath;
    }

    public function setEndpointRefreshInterval(int $endpointRefreshInterval): void
    {
        $this->endpointRefreshInterval = $endpointRefreshInterval;
    }

    public function getEndpointRefreshInterval(): int
    {
        return $this->endpointRefreshInterval;
    }

    public function setSleepInterval(int $sleepInterval): void
    {
        $this->sleepInterval = $sleepInterval;
    }

    public function getSleepInterval(): int
    {
        return $this->sleepInterval;
    }

    /**
     * pid 文件路径：按 tube 名命名（与并发数无关）——并发数调整后
     * --stop 仍能找到 pid 文件，不同 tube 集合的消费者互不误杀.
     */
    public function getPidfile(): ?string
    {
        if (null === $this->pidPath) {
            return null;
        }
        $tubes = array_unique(array_merge([$this->defaultTube], array_column($this->tubeConfig, 'tube')));
        sort($tubes);

        return $this->pidPath.'/task-pool-'.implode('_', $tubes).'.pid';
    }
}
