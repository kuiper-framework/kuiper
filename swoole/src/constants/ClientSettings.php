<?php

declare(strict_types=1);

namespace kuiper\swoole\constants;

/**
 * Swoole Client configuration constants.
 * Used for TCP client connection and protocol settings.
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
