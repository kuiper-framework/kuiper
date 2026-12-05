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
 * beanstalkd 驱动内部的任务 id 编解码.
 *
 * beanstalkd 的 job id 是每实例独立自增数字，跨实例不唯一——多实例
 * 部署下裸数字 id 直接 statsJob 会撞到其他实例上同 id 的别的任务.
 * 编码为可路由形态 `e{端点hash}:{beanstalkJobId}:{payload摘要}` 后：
 *  - put 侧：记录实际投递成功的实例与 payload 摘要，stat 可直达实例
 *    并验证 job 身份（无扫描、无撞号）；
 *  - stat 侧：解析前缀路由到实例，peek job body 比对摘要——不允许
 *    静默返回未验证身份的同 id 任务状态；
 *  - 兼容期：无前缀的裸数字 id（旧版本签发的 handle）不匹配本格式，
 *    由 {@see \kuiper\task\BeanstalkQueue} 走扫描路径兜底.
 *
 * 端点标识选型（跨进程一致性）：不用「首个成功连接序号」——端点表
 * 随扩缩容变化后序号漂移，跨进程不稳定；用端点配置的确定性 hash
 * （`host:port` md5 前 12 位十六进制，48 bit）：纯函数，同端点配置
 * 在任何进程算出同值. 端点数典型为个位数，48 bit 空间碰撞概率
 * （~n²/2⁴⁹）可忽略.
 */
final class JobIdCodec
{
    /**
     * 编码格式：e + 端点 hash（12 位小写十六进制）+ ':' + 数字 job id
     * + ':' + payload 摘要（12 位小写十六进制）.
     */
    private const ID_PATTERN = '/^e([0-9a-f]{12}):(\d+):([0-9a-f]{12})$/';

    /**
     * hash 截断长度（md5 前 12 位十六进制 = 48 bit）.
     */
    private const HASH_LENGTH = 12;

    /**
     * 编码可路由任务 id.
     *
     * @param string     $endpointHash {@see self::endpointHash()} 的结果
     * @param int|string $jobId        beanstalkd 实例内数字 job id
     *                                 （pheanstalk JobId::getId() 的数字串）
     * @param string     $payloadHash  {@see self::payloadHash()} 的结果
     */
    public static function encode(string $endpointHash, int|string $jobId, string $payloadHash): string
    {
        return 'e'.$endpointHash.':'.(int) $jobId.':'.$payloadHash;
    }

    /**
     * 解析可路由任务 id；非本编码格式（含裸数字旧 handle）返回 null.
     */
    public static function parse(string $id): ?RoutedJobId
    {
        if (1 !== preg_match(self::ID_PATTERN, $id, $m)) {
            return null;
        }

        return new RoutedJobId($m[1], $m[2], $m[3]);
    }

    /**
     * 端点稳定标识：`host:port` 的 md5 前 12 位十六进制.
     *
     * 纯函数——同端点配置在任何进程算出同值，多进程 stat 路由一致.
     */
    public static function endpointHash(string $host, int $port): string
    {
        return substr(md5($host.':'.$port), 0, self::HASH_LENGTH);
    }

    /**
     * payload 身份摘要：serialize 字节串的 md5 前 12 位十六进制.
     *
     * 摘要在 put 侧对写出的字节串计算并编入 id；stat 侧对 peek 到的
     * body 字节串重算比对——两边比对的是同一字节串（beanstalkd 原样
     * 存储），不依赖 serialize 的跨版本确定性.
     */
    public static function payloadHash(string $serializedPayload): string
    {
        return substr(md5($serializedPayload), 0, self::HASH_LENGTH);
    }
}
