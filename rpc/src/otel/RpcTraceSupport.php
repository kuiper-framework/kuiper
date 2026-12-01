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

namespace kuiper\rpc\otel;

use kuiper\helper\ConfigInterface;

use function kuiper\helper\env;

use kuiper\otel\Telemetry;

/**
 * OTel RPC 跟踪的共享工具（客户端/服务端保持一致的单一事实来源）.
 *
 * 历史上 registerOtelMiddleware 与 shortClassName 在客户端、服务端配置类
 * 与两个 Trace 中间件之间复制了四份，靠注释约定保持一致。
 */
final class RpcTraceSupport
{
    /**
     * 把跟踪中间件注册进 application.rpc 配置（幂等；OTel 未启用时 no-op）.
     *
     * @param ConfigInterface $config     全局配置
     * @param string          $section    rpcConfig 下的配置节（客户端 default / 服务端 server）
     * @param string          $key        中间件列表的配置键（客户端 middlewares / 服务端 middleware）
     * @param class-string    $middleware TraceRpcClient / TraceRpcServer
     * @param bool            $prepend    true 插到链首（服务端要求最早执行），false 追加
     */
    public static function registerOtelMiddleware(ConfigInterface $config, string $section, string $key, string $middleware, bool $prepend): void
    {
        if (!class_exists(Telemetry::class)) {
            return;
        }
        if ('true' !== env('OTEL_ENABLED', 'false') || 'true' !== env('OTEL_INSTRUMENTATION_RPC_ENABLED', 'true')) {
            return;
        }
        /** @var array<mixed> $rpcConfig */
        $rpcConfig = $config->get('application.rpc', []);
        $rpcConfig = is_array($rpcConfig) ? $rpcConfig : [];
        $sectionConfig = $rpcConfig[$section] ?? [];
        $sectionConfig = is_array($sectionConfig) ? $sectionConfig : [];
        /** @var array<mixed> $middlewares */
        $middlewares = $sectionConfig[$key] ?? [];
        $middlewares = is_array($middlewares) ? $middlewares : [];
        if (!in_array($middleware, $middlewares, true)) {
            if ($prepend) {
                array_unshift($middlewares, $middleware);
            } else {
                $middlewares[] = $middleware;
            }
            $sectionConfig[$key] = $middlewares;
            $rpcConfig[$section] = $sectionConfig;
            $config->set('application.rpc', $rpcConfig);
        }
    }

    /**
     * 取类名/定位器的末段：客户端 targetClass 是 PHP 接口名（\ 分隔），
     * 服务端是服务定位器名（. 分隔），统一保证两端 span 名一致.
     */
    public static function shortClassName(string $className): string
    {
        $pos = strrpos($className, '\\');
        if (false !== $pos) {
            $className = substr($className, $pos + 1);
        }
        $pos = strrpos($className, '.');

        return false === $pos ? $className : substr($className, $pos + 1);
    }
}
