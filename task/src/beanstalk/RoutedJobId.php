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
 * beanstalkd 可路由任务 id 的解析结果（{@see JobIdCodec::parse()}）.
 *
 * TaskHandle id 在驱动内部编码为 `e{端点hash}:{beanstalkJobId}:{payload摘要}`，
 * 三段含义：
 *  - endpointHash：投递成功实例的 `host:port` md5 前 12 位十六进制——纯函数，
 *    同配置在任何进程算出同值（跨进程 stat 的路由依据）；
 *  - jobId：beanstalkd 实例内的数字 job id（每实例独立自增，跨实例不唯一）；
 *  - payloadHash：投递 payload（serialize 字节串）md5 前 12 位——stat 侧
 *    peek 到 body 后比对，验证同 id job 的身份（撞号 / id 复用防御）.
 */
final class RoutedJobId
{
    public function __construct(
        public readonly string $endpointHash,
        public readonly string $jobId,
        public readonly string $payloadHash,
    ) {
    }
}
