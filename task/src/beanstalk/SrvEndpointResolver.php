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

namespace kuiper\task\beanstalk;

/**
 * DNS SRV 端点解析器（自 job-queue 生产实践平移）.
 *
 * SRV 记录的 target 由 CoreDNS 发布，实例 pod 重建后 IP 变化时 target
 * 随之变化，周期重新解析可让消费编排组件自愈（停止消失端点的槽位、
 * 为新端点补位）.
 *
 * 装配：env `TASK_BEANSTALK_SRV_NAME` 指定 SRV 记录名时由
 * BeanstalkTaskConfiguration 构造（端口过滤用 TASK_BEANSTALK_PORT）.
 */
class SrvEndpointResolver implements EndpointResolverInterface
{
    /**
     * @var callable(string, int): (array<int, array<string, mixed>>|false)
     */
    private $lookup;

    /**
     * @param callable(string, int): (array<int, array<string, mixed>>|false)|null $lookup DNS 查询函数，默认 dns_get_record
     *                                                                                     （测试注入 stub 免真实 DNS）
     */
    public function __construct(
        private readonly string $name,
        private readonly int $port,
        ?callable $lookup = null,
    ) {
        $this->lookup = $lookup ?? static fn (string $query, int $type): array|false => dns_get_record($query, $type);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function resolve(): array
    {
        $records = ($this->lookup)($this->name, DNS_SRV);
        if (false === $records) {
            return [];
        }

        $endpoints = [];
        foreach ($records as $record) {
            if (($record['port'] ?? null) !== $this->port) {
                continue;
            }
            $target = $record['target'] ?? '';
            if (!\is_string($target) || '' === $target) {
                continue;
            }
            $endpoints[] = [
                // CoreDNS 的 SRV target 带尾点（如 "pod.svc.cluster.local."），需去掉
                'host' => rtrim($target, '.'),
                'port' => $this->port,
            ];
        }

        return $endpoints;
    }
}
