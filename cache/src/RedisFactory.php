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

namespace kuiper\cache;

/**
 * Redis 连接工厂（改写自 symfony/cache 的 RedisTrait::createConnection）.
 *
 * @phpstan-type RedisHostEntry array{scheme: string, host?: string, port?: int, path?: string, ...}
 * @phpstan-type RedisParams array{
 *     scheme?: string,
 *     host?: string,
 *     port?: int,
 *     user?: string,
 *     pass?: string,
 *     path?: string,
 *     query?: string,
 *     fragment?: string,
 *     class: string|null,
 *     persistent: bool|int|string,
 *     persistent_id: string|null,
 *     timeout: float|int,
 *     read_timeout: float|int,
 *     retry_interval: int,
 *     tcp_keepalive: int,
 *     lazy: bool|null,
 *     redis_cluster: bool,
 *     redis_sentinel: string|null,
 *     dbindex: int|numeric-string,
 *     failover: string,
 *     auth?: mixed,
 *     lazy_connect?: bool,
 *     connect_timeout?: float|int,
 *     cluster?: string,
 *     replication?: bool|string,
 *     service?: string|null,
 *     parameters?: array<string, mixed>,
 *     exceptions?: bool,
 *     ...
 * }
 */
class RedisFactory
{
    /**
     * @var array<mixed>
     */
    private static $defaultConnectionOptions = [
        'class' => null,
        'persistent' => 0,
        'persistent_id' => null,
        'timeout' => 30,
        'read_timeout' => 0,
        'retry_interval' => 0,
        'tcp_keepalive' => 0,
        'lazy' => null,
        'redis_cluster' => false,
        'redis_sentinel' => null,
        'dbindex' => 0,
        'failover' => 'none',
    ];

    /**
     * @param array<mixed> $options 支持 host/port/password/database，
     *                              以及可选的 user（Redis 6 ACL）与 scheme（redis|rediss）
     */
    public static function buildDsn(array $options): string
    {
        // 支持 rediss://（TLS），非法 scheme 回落 redis
        $scheme = $options['scheme'] ?? 'redis';
        if (!is_string($scheme) || !\in_array($scheme, ['redis', 'rediss'], true)) {
            $scheme = 'redis';
        }
        $password = $options['password'] ?? '';
        $user = $options['user'] ?? '';
        $host = $options['host'] ?? 'localhost';
        $port = $options['port'] ?? 6379;

        // 凭据必须 rawurlencode：密码含 '@' / ':' 会使 DSN 解析错位
        $auth = '';
        if (is_scalar($password) && '' !== (string) $password) {
            $auth = (is_scalar($user) && '' !== (string) $user ? rawurlencode((string) $user).':' : '')
                .rawurlencode((string) $password).'@';
        } elseif (is_scalar($user) && '' !== (string) $user) {
            $auth = rawurlencode((string) $user).'@';
        }

        $dsn = sprintf(
            '%s://%s%s:%d',
            $scheme,
            $auth,
            is_scalar($host) ? (string) $host : 'localhost',
            is_numeric($port) ? (int) $port : 6379
        );
        $db = $options['database'] ?? 0;
        $database = is_numeric($db) ? (int) $db : 0;
        if (0 !== $database) {
            $dsn .= '/'.$database;
        }

        return $dsn;
    }

    /**
     * Creates a Redis connection using a DSN configuration.
     *
     * Example DSN:
     *   - redis://localhost
     *   - redis://example.com:1234
     *   - redis://secret@example.com/13
     *   - redis:///var/run/redis.sock
     *   - redis://secret@/var/run/redis.sock/13
     *
     * @param array<mixed> $options See self::$defaultConnectionOptions
     *
     * @return \Redis|\RedisArray|\RedisCluster|\Predis\ClientInterface According to the "class" option
     *
     * @throws \InvalidArgumentException when the DSN is invalid
     */
    public static function createConnection(string $dsn, array $options = [])
    {
        if (0 === strpos($dsn, 'redis:')) {
            $scheme = 'redis';
        } elseif (0 === strpos($dsn, 'rediss:')) {
            $scheme = 'rediss';
        } else {
            throw new \InvalidArgumentException(sprintf('Invalid Redis DSN: "%s" does not start with "redis:" or "rediss".', $dsn));
        }

        if (!\extension_loaded('redis') && !class_exists(\Predis\Client::class)) {
            throw new \RuntimeException(sprintf('Cannot find the "redis" extension nor the "predis/predis" package: "%s".', $dsn));
        }

        // 解析凭证：支持 user:password@（Redis 6 ACL）与 password@ 两种形态；
        // buildDsn 会 rawurlencode，这里对应 rawurldecode
        /** @var string|array{0: string, 1: string}|null $auth */
        $auth = null;
        $params = preg_replace_callback('#^'.$scheme.':(//)?(?:(?:([^:@]*+):)?([^@]*+)@)?#', function ($m) use (&$auth) {
            if (isset($m[3])) {
                $user = '' !== $m[2] ? rawurldecode($m[2]) : '';
                $password = rawurldecode($m[3]);
                if ('' === $user && '' === $password) {
                    $auth = null;
                } elseif ('' === $user) {
                    $auth = $password;
                } else {
                    // \Redis::auth() 支持 [user, password] 数组
                    $auth = [$user, $password];
                }
            }

            return 'file:'.($m[1] ?? '');
        }, $dsn);

        if (null === $params || false === $params = parse_url($params)) {
            throw new \InvalidArgumentException(sprintf('Invalid Redis DSN: "%s".', $dsn));
        }

        $query = $hosts = [];

        $tls = 'rediss' === $scheme;
        $tcpScheme = $tls ? 'tls' : 'tcp';

        if (isset($params['query'])) {
            parse_str($params['query'], $query);

            if (isset($query['host'])) {
                if (!\is_array($hosts = $query['host'])) {
                    throw new \InvalidArgumentException(sprintf('Invalid Redis DSN: "%s".', $dsn));
                }
                foreach ($hosts as $host => $parameters) {
                    if (\is_string($parameters)) {
                        parse_str($parameters, $parameters);
                    }
                    if (!\is_array($parameters)) {
                        $parameters = [];
                    }
                    if (false === $i = strrpos($host, ':')) {
                        $hosts[$host] = ['scheme' => $tcpScheme, 'host' => $host, 'port' => 6379] + $parameters;
                    } elseif ($port = (int) substr($host, 1 + $i)) {
                        $hosts[$host] = ['scheme' => $tcpScheme, 'host' => substr($host, 0, $i), 'port' => $port] + $parameters;
                    } else {
                        $hosts[$host] = ['scheme' => 'unix', 'path' => substr($host, 0, $i)] + $parameters;
                    }
                }
                /** @var list<RedisHostEntry> $hosts */
                $hosts = array_values($hosts);
            }
        }

        if (isset($params['host']) || isset($params['path'])) {
            if (!isset($params['dbindex']) && isset($params['path']) && preg_match('#/(\d+)$#', $params['path'], $m)) {
                $params['dbindex'] = $m[1];
                $params['path'] = substr($params['path'], 0, -\strlen($m[0]));
            }

            if (isset($params['host'])) {
                array_unshift($hosts, ['scheme' => $tcpScheme, 'host' => $params['host'], 'port' => $params['port'] ?? 6379]);
            } elseif (isset($params['path'])) {
                array_unshift($hosts, ['scheme' => 'unix', 'path' => $params['path']]);
            }
        }

        if (!$hosts) {
            throw new \InvalidArgumentException(sprintf('Invalid Redis DSN: "%s".', $dsn));
        }

        $params += $query + $options + self::$defaultConnectionOptions;
        /** @var RedisParams $params */
        if (isset($params['redis_sentinel']) && !class_exists(\Predis\Client::class)) {
            throw new \RuntimeException(sprintf('Redis Sentinel support requires the "predis/predis" package: "%s".', $dsn));
        }

        if (null === $params['class'] && !isset($params['redis_sentinel']) && \extension_loaded('redis')) {
            $class = $params['redis_cluster'] ? \RedisCluster::class : (1 < \count($hosts) ? \RedisArray::class : \Redis::class);
        } else {
            $class = null === $params['class'] ? \Predis\Client::class : $params['class'];
        }

        if (is_a($class, \Redis::class, true)) {
            $connect = $params['persistent'] || $params['persistent_id'] ? 'pconnect' : 'connect';
            $redis = new $class();

            $host = $hosts[0]['host'] ?? ($hosts[0]['path'] ?? '');
            $port = $hosts[0]['port'] ?? 0;

            if (isset($hosts[0]['host']) && $tls) {
                $host = 'tls://'.$host;
            }

            $error = '';
            try {
                $redis->{$connect}($host, $port, $params['timeout'], (string) $params['persistent_id'], $params['retry_interval'], $params['read_timeout']);

                set_error_handler(function (int $type, string $msg) use (&$error): bool {
                    $error = $msg;

                    return true;
                });
                try {
                    $isConnected = $redis->isConnected();
                } finally {
                    // isConnected() 抛异常时也必须恢复全局错误处理器，
                    // 否则处理器泄漏并吞掉进程内后续所有 warning
                    restore_error_handler();
                }

                if (!$isConnected) {
                    $errorDetail = '';
                    if (preg_match('/^Redis::p?connect\(\): (.*)/', $error, $matches)) {
                        $errorDetail = sprintf(' (%s)', $matches[1]);
                    }
                    throw new \InvalidArgumentException(sprintf('Redis connection "%s" failed: ', $dsn).$errorDetail.'.');
                }

                if ((null !== $auth && !$redis->auth($auth))
                    || ($params['dbindex'] && !$redis->select((int) $params['dbindex']))
                ) {
                    $e = preg_replace('/^ERR /', '', $redis->getLastError() ?? '') ?? '';
                    throw new \InvalidArgumentException(sprintf('Redis connection "%s" failed: ', $dsn).$e.'.');
                }

                if (0 < $params['tcp_keepalive'] && \defined('Redis::OPT_TCP_KEEPALIVE')) {
                    $redis->setOption(\Redis::OPT_TCP_KEEPALIVE, $params['tcp_keepalive']);
                }
            } catch (\RedisException $e) {
                throw new \InvalidArgumentException(sprintf('Redis connection "%s" failed: ', $dsn).$e->getMessage(), 0, $e);
            }
        } elseif (is_a($class, \RedisArray::class, true)) {
            $hosts = self::normalizeHostAddresses($hosts);
            $params['lazy_connect'] = $params['lazy'] ?? true;
            $params['connect_timeout'] = $params['timeout'];

            try {
                $redis = new $class($hosts, $params);
            } catch (\RedisClusterException $e) {
                throw new \InvalidArgumentException(sprintf('Redis connection "%s" failed: ', $dsn).$e->getMessage());
            }

            if (0 < $params['tcp_keepalive'] && \defined('Redis::OPT_TCP_KEEPALIVE')) {
                // RedisArray::setOption 的 value 参数类型为 string（原实现传 int 在 strict_types 下会抛 TypeError）
                $redis->setOption(\Redis::OPT_TCP_KEEPALIVE, (string) $params['tcp_keepalive']);
            }
        } elseif (is_a($class, \RedisCluster::class, true)) {
            $hosts = self::normalizeHostAddresses($hosts);

            try {
                $redis = new $class(null, $hosts, $params['timeout'], $params['read_timeout'], (bool) $params['persistent'], $params['auth'] ?? '');
            } catch (\RedisClusterException $e) {
                throw new \InvalidArgumentException(sprintf('Redis connection "%s" failed: ', $dsn).$e->getMessage());
            }

            if (0 < $params['tcp_keepalive'] && \defined('Redis::OPT_TCP_KEEPALIVE')) {
                $redis->setOption(\Redis::OPT_TCP_KEEPALIVE, $params['tcp_keepalive']);
            }
            switch ($params['failover']) {
                case 'error':
                    $redis->setOption(\RedisCluster::OPT_SLAVE_FAILOVER, \RedisCluster::FAILOVER_ERROR);
                    break;
                case 'distribute':
                    $redis->setOption(\RedisCluster::OPT_SLAVE_FAILOVER, \RedisCluster::FAILOVER_DISTRIBUTE);
                    break;
                case 'slaves':
                    $redis->setOption(\RedisCluster::OPT_SLAVE_FAILOVER, \RedisCluster::FAILOVER_DISTRIBUTE_SLAVES);
                    break;
            }
        } elseif (is_a($class, \Predis\ClientInterface::class, true)) {
            if ($params['redis_cluster']) {
                $params['cluster'] = 'redis';
                if (isset($params['redis_sentinel'])) {
                    throw new \InvalidArgumentException(sprintf('Cannot use both "redis_cluster" and "redis_sentinel" at the same time: "%s".', $dsn));
                }
            } elseif (isset($params['redis_sentinel'])) {
                $params['replication'] = 'sentinel';
                $params['service'] = $params['redis_sentinel'];
            }
            $params += ['parameters' => []];
            $params['parameters'] += [
                'persistent' => $params['persistent'],
                'timeout' => $params['timeout'],
                'read_write_timeout' => $params['read_timeout'],
                'tcp_nodelay' => true,
            ];
            if ($params['dbindex']) {
                $params['parameters']['database'] = $params['dbindex'];
            }
            if (null !== $auth) {
                if (is_array($auth)) {
                    // Predis 的 ACL 凭证：username 与 password 分开传
                    $params['parameters']['username'] = $auth[0];
                    $params['parameters']['password'] = $auth[1];
                } else {
                    $params['parameters']['password'] = $auth;
                }
            }
            if (1 === \count($hosts) && !($params['redis_cluster'] || $params['redis_sentinel'])) {
                $hosts = $hosts[0];
            } elseif (\in_array($params['failover'], ['slaves', 'distribute'], true) && !isset($params['replication'])) {
                $params['replication'] = true;
                $hosts[0] += ['alias' => 'master'];
            }
            $params['exceptions'] = false;

            $redis = new $class($hosts, array_diff_key($params, self::$defaultConnectionOptions));
            if (isset($params['redis_sentinel'])) {
                $connection = $redis->getConnection();
                if ($connection instanceof \Predis\Connection\Replication\SentinelReplication) {
                    $connection->setSentinelTimeout($params['timeout']);
                }
            }
        } elseif (class_exists($class, false)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a subclass of "Redis", "RedisArray", "RedisCluster" nor "Predis\ClientInterface".', $class));
        } else {
            throw new \InvalidArgumentException(sprintf('Class "%s" does not exist.', $class));
        }

        return $redis;
    }

    /**
     * 将 host 条目归一化为 RedisArray/RedisCluster 可用的地址字符串
     * （RedisArray/RedisCluster 两分支原各有一份相同的 switch，收敛于此）.
     *
     * @param array<array<string, mixed>> $hosts
     *
     * @return array<int, string>
     */
    private static function normalizeHostAddresses(array $hosts): array
    {
        $addresses = [];
        foreach ($hosts as $i => $host) {
            $hostname = is_scalar($host['host'] ?? null) ? (string) ($host['host'] ?? '') : '';
            switch ($host['scheme']) {
                case 'tcp':
                    $addresses[$i] = $hostname.':'.(is_numeric($host['port'] ?? null) ? (int) $host['port'] : 6379);
                    break;
                case 'tls':
                    $addresses[$i] = 'tls://'.$hostname.':'.(is_numeric($host['port'] ?? null) ? (int) $host['port'] : 6379);
                    break;
                default:
                    $addresses[$i] = is_string($host['path'] ?? null) ? $host['path'] : '';
            }
        }

        return $addresses;
    }
}
