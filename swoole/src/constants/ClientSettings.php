<?php

declare(strict_types=1);

namespace kuiper\swoole\constants;

/**
 * Swoole Client configuration constants.
 * Used for TCP client connection and protocol settings.
 *
 * @deprecated 全仓库（含生产代码）没有任何调用方，其注释声称的
 *             ReflectionType::parse()->sanitize() 接入点也不存在。
 *             Swoole Client 的配置项请直接以数组形式传递给
 *             \Swoole\Client::set()。该类仅为兼容保留，将在下个大版本移除。
 */
class ClientSettings
{
    // Protocol settings
    public const OPEN_LENGTH_CHECK = 'open_length_check';
    public const OPEN_EOF_CHECK = 'open_eof_check';
    public const PACKAGE_LENGTH_TYPE = 'package_length_type';
    public const PACKAGE_LENGTH_OFFSET = 'package_length_offset';
    public const PACKAGE_BODY_OFFSET = 'package_body_offset';
    public const PACKAGE_MAX_LENGTH = 'package_max_length';
    public const PACKAGE_EOF = 'package_eof';

    // Timeout settings
    public const CONNECT_TIMEOUT = 'connect_timeout';
    public const RECV_TIMEOUT = 'recv_timeout';

    /**
     * @var array<string, string> Maps setting name to PHP type
     */
    private static array $types = [
        self::OPEN_LENGTH_CHECK => 'bool',
        self::OPEN_EOF_CHECK => 'bool',
        self::PACKAGE_LENGTH_TYPE => 'string',
        self::PACKAGE_LENGTH_OFFSET => 'int',
        self::PACKAGE_BODY_OFFSET => 'int',
        self::PACKAGE_MAX_LENGTH => 'int',
        self::PACKAGE_EOF => 'string',
        self::CONNECT_TIMEOUT => 'float',
        self::RECV_TIMEOUT => 'float',
    ];

    /**
     * Check if a setting name is valid.
     */
    public static function has(string $name): bool
    {
        return isset(self::$types[$name]);
    }

    /**
     * Get the PHP type for a setting.
     * Used by ReflectionType::parse()->sanitize() for value validation.
     */
    public static function type(string $name): string
    {
        if (!isset(self::$types[$name])) {
            throw new \InvalidArgumentException("Unknown ClientSettings: {$name}");
        }

        return self::$types[$name];
    }
}
