<?php

/** @noinspection PhpUnused */

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\db;

use kuiper\db\constants\ErrorCode;
use kuiper\db\event\ConnectedEvent;
use kuiper\db\event\DisconnectedEvent;
use kuiper\db\event\SqlExecutedEvent;
use kuiper\db\event\SqlPreparedEvent;
use kuiper\db\event\SqlQueriedEvent;
use kuiper\db\event\TimedOutEvent;
use kuiper\db\exception\PdoExceptionTranslator;
use kuiper\event\EventDispatcherAwareInterface;
use kuiper\event\EventDispatcherAwareTrait;
use kuiper\event\NullEventDispatcher;
use PDO;

/**
 * 惰性连接的 PDO 包装.
 *
 * 注意：本类继承 \PDO 但构造器不调用 parent::__construct（连接推迟到
 * 首次使用时建立），因此只有本类覆写/声明的方法可用；直接调用继承来的
 * 未覆写 PDO 方法（如 sqliteCreateFunction、pgsql* 系列）会操作一个从未
 * 初始化的父句柄并失败。
 */
class Connection extends \PDO implements ConnectionInterface, EventDispatcherAwareInterface, \Stringable
{
    use EventDispatcherAwareTrait;

    /**
     * @var int
     */
    private static int $GID = 1;

    /**
     * The attributes for a lazy connection.
     *
     * @var array<mixed>
     */
    protected array $attributes = [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    ];

    /**
     * The PDO connection itself.
     */
    protected ?\PDO $pdo = null;

    protected bool $longRunning = true;

    protected int $timeout = 300;

    protected int $connectedAt = -1;

    protected bool $inTransaction = false;

    protected float $lastQueryStart = -1.0;

    private int $uniqueId = 0;

    /**
     * Constructor connection.
     *
     * @param string       $dsn        The data source name for a lazy PDO connection,
     * @param string|null  $username   the username for a lazy connection
     * @param string|null  $password   the password for a lazy connection
     * @param array<mixed> $options    driver-specific options for a lazy connection
     * @param array<mixed> $attributes attributes to set after a lazy connection
     *
     * @see http://php.net/manual/en/pdo.construct.php
     *
     * @noinspection MagicMethodsValidityInspection
     * @noinspection PhpMissingParentConstructorInspection
     */
    public function __construct(
        private readonly string $dsn,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly array $options = [],
        array $attributes = [],
    ) {
        $this->attributes = array_replace($this->attributes, $attributes);
        $this->setEventDispatcher(new NullEventDispatcher());
    }

    /**
     * {@inheritdoc}
     */
    private function requirePdo(): \PDO
    {
        if (null === $this->pdo) {
            throw new \RuntimeException('Database connection is not established');
        }

        return $this->pdo;
    }

    public function connectToDatabase(): void
    {
        // don't connect twice
        if (null !== $this->pdo) {
            if (!$this->isTimeout()) {
                return;
            }
            $this->dispatch(new TimedOutEvent($this));
            $this->disconnect();
        }

        $this->pdo = new \PDO($this->dsn, $this->username, $this->password, $this->options);
        $this->uniqueId = self::$GID++;

        // set attributes
        foreach ($this->attributes as $attribute => $value) {
            $this->setAttribute($attribute, $value);
        }

        $this->connectedAt = time();
        $this->inTransaction = false;
        $this->dispatch(new ConnectedEvent($this));
    }

    /**
     * @return string
     */
    public function getDsn(): string
    {
        return $this->dsn;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function __toString(): string
    {
        // 未连接时 connectedAt = -1，直接格式化会显示 1969-12-31
        $connectedAt = $this->connectedAt > 0 ? date('Y-m-d H:i:s', $this->connectedAt) : 'never';

        return sprintf('PDO[%d] connected at %s', $this->uniqueId, $connectedAt);
    }

    /**
     * {@inheritdoc}
     */
    public function disconnect(): void
    {
        $this->pdo = null;
        $this->dispatch(new DisconnectedEvent($this));
    }

    public function reconnect(): void
    {
        $this->disconnect();
        $this->connectToDatabase();
    }

    /**
     * {@inheritdoc}
     */
    public function setAttribute($attribute, $value): bool
    {
        if (null !== $this->pdo) {
            return $this->requirePdo()->setAttribute($attribute, $value);
        }

        $this->attributes[$attribute] = $value;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function getAttribute(int $attribute): mixed
    {
        $this->connectToDatabase();

        return $this->requirePdo()->getAttribute($attribute);
    }

    /**
     * {@inheritdoc}
     */
    public function getPdo(): \PDO
    {
        $this->connectToDatabase();

        return $this->requirePdo();
    }

    /**
     * {@inheritdoc}
     */
    public function errorCode(): string
    {
        // 查询方法不应触发建连副作用
        return null === $this->pdo ? '' : ($this->pdo->errorCode() ?? '');
    }

    /**
     * {@inheritdoc}
     *
     * @return array<mixed>
     */
    public function errorInfo(): array
    {
        // 查询方法不应触发建连副作用
        return null === $this->pdo ? ['', null, null] : $this->pdo->errorInfo();
    }

    /**
     * {@inheritdoc}
     */
    public function quote($value, $parameter_type = \PDO::PARAM_STR): string
    {
        $this->connectToDatabase();

        // non-array quoting
        if (!is_array($value)) {
            return $this->requirePdo()->quote((string) $value, $parameter_type);
        }

        // quote array values, not keys, then combine with commas
        foreach ($value as $k => $v) {
            $value[$k] = $this->requirePdo()->quote((string) $v, $parameter_type);
        }

        return implode(', ', $value);
    }

    /**
     * {@inheritdoc}
     */
    public function exec($statement): int
    {
        $this->connectToDatabase();
        $this->beforeQuery();
        try {
            // @ 只压制诊断输出，不影响断连自愈——不要以为删掉它「更安全」：
            // 实测（mysqlnd 8.2 / MySQL 8.0，wait_timeout 优雅关闭现场）守规矩的
            // 应用 error handler（检查 error_reporting()）在 @ 下不会把
            // 「Packets out of order」告警升级成 ErrorException，但 PDO 随后抛
            // PDOException 2006/2013，照样进下面的 catch；不检查 error_reporting()
            // 的 handler 则照旧升级成 ErrorException。两条路都能自愈。
            // kuiper/runtime 自身不注册 error handler，升级与否取决于应用侧。
            $affectedRows = @$this->requirePdo()->exec($statement);
        } catch (\PDOException|\ErrorException $e) {
            // 断连判定用 isDisconnectError（含 ErrorException）：mysqlnd
            // 网络层告警可能被应用全局 error handler 升级成 ErrorException，
            // 只认 PDOException 会漏掉「服务端已断连」需重建的现场
            if (!ErrorCode::isDisconnectError($e)) {
                throw $e instanceof \PDOException ? PdoExceptionTranslator::translate($e) : $e;
            }
            $this->reconnect();
            try {
                $affectedRows = @$this->requirePdo()->exec($statement);
            } catch (\PDOException|\ErrorException $retryError) {
                throw $retryError instanceof \PDOException ? PdoExceptionTranslator::translate($retryError) : $retryError;
            }
        }
        $this->dispatch(new SqlExecutedEvent($this, $statement));

        return (int) $affectedRows;
    }

    /**
     * {@inheritdoc}
     *
     * @param string $statement
     * @param int    $mode
     */
    public function query($statement, $mode = null, ...$fetch_mode_args): \PDOStatement|false
    {
        $this->connectToDatabase();

        // remove empty constructor params list if it exists
        $args = func_get_args();
        if (4 === count($args) && [] === $args[3]) {
            unset($args[3]);
        }

        $queryArgs = array_values($args);
        $query = array_shift($queryArgs);
        // 执行入口是信任边界，非法输入必须显式报错
        if (!is_string($query)) {
            throw new \InvalidArgumentException('query must be a string, got '.get_debug_type($query));
        }

        $this->beforeQuery();
        try {
            $sth = @$this->requirePdo()->query($query, ...$queryArgs);
        } catch (\PDOException|\ErrorException $e) {
            // 断连判定用 isDisconnectError（含 ErrorException），见 exec()：
            // @ 只压制诊断输出，断连仍由 PDOException 2006/2013 或被应用
            // error handler 升级的 ErrorException 到达这里
            if (!ErrorCode::isDisconnectError($e)) {
                throw $e instanceof \PDOException ? PdoExceptionTranslator::translate($e) : $e;
            }
            $this->reconnect();
            try {
                $sth = @$this->requirePdo()->query($query, ...$queryArgs);
            } catch (\PDOException|\ErrorException $retryError) {
                throw $retryError instanceof \PDOException ? PdoExceptionTranslator::translate($retryError) : $retryError;
            }
        }
        $this->dispatch(new SqlQueriedEvent($this, $statement, $args));

        return $sth instanceof \PDOStatement ? $sth : false;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $options
     */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->connectToDatabase();
        $this->beforeQuery();
        $sth = $this->requirePdo()->prepare($query, $options);
        $this->dispatch(new SqlPreparedEvent($this, $query));

        return $sth;
    }

    /**
     * {@inheritdoc}
     */
    public function lastInsertId(?string $name = null): string|false
    {
        if (null === $this->pdo) {
            throw new \BadMethodCallException('Cannot call lastInsertId without insert');
        }

        return $this->requirePdo()->lastInsertId($name);
    }

    /**
     * {@inheritdoc}
     */
    public function beginTransaction(): bool
    {
        $this->connectToDatabase();
        $result = $this->requirePdo()->beginTransaction();
        $this->inTransaction = true;

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function inTransaction(): bool
    {
        $this->connectToDatabase();

        return $this->requirePdo()->inTransaction();
    }

    /**
     * {@inheritdoc}
     */
    public function commit(): bool
    {
        $this->connectToDatabase();
        try {
            return $this->requirePdo()->commit();
        } finally {
            $this->inTransaction = false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function rollBack(): bool
    {
        $this->connectToDatabase();
        try {
            return $this->requirePdo()->rollBack();
        } finally {
            $this->inTransaction = false;
        }
    }

    public function setLongRunning(bool $longRunning = true): self
    {
        $this->longRunning = $longRunning;

        return $this;
    }

    public function isLongRunning(): bool
    {
        return $this->longRunning;
    }

    public function setTimeout(int $timeout): self
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function getLastQueryStart(): ?float
    {
        return $this->lastQueryStart;
    }

    public function getLastQueryElapsed(): float
    {
        return $this->lastQueryStart > 0 ? microtime(true) - $this->lastQueryStart : 0;
    }

    protected function isTimeout(): bool
    {
        if (!$this->longRunning) {
            return false;
        }
        if ($this->inTransaction) {
            return false;
        }

        return time() - $this->connectedAt > $this->timeout;
    }

    protected function beforeQuery(): void
    {
        $this->lastQueryStart = microtime(true);
    }

    protected function dispatch(object $event): void
    {
        $this->eventDispatcher?->dispatch($event);
    }

    /**
     * {@inheritdoc}
     *
     * @return array<mixed>
     */
    public static function getAvailableDrivers(): array
    {
        return \PDO::getAvailableDrivers();
    }

    /**
     * @deprecated 与 {@see ErrorCode::isRetryable()} 逐字重复且生产零调用，
     *             请直接使用 ErrorCode::isRetryable()
     */
    public static function isRetryableError(\PDOException $e): bool
    {
        return ErrorCode::isRetryable($e);
    }
}
