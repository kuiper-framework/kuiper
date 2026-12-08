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

namespace kuiper\web\session;

use kuiper\web\http\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class CacheStoreSession implements SessionInterface
{
    use SessionTrait;

    /**
     * 本进程内累计被丢弃的会话条目数（按 key 计）.
     *
     * 该值增长说明有用户因会话对象未列入 allowed_classes 白名单而被登出，
     * 应作为可观测指标（日志/监控）暴露，避免静默全员登出（TODO #54）。
     */
    private static int $discardedIncompleteEntries = 0;

    private ?string $sessionId = null;

    /**
     * @var array<mixed>
     */
    private array $sessionData = [];
    private ?string $originalDataHash = null;

    public function __construct(
        private readonly \SessionHandlerInterface&\SessionIdInterface $sessionHandler,
        private readonly ServerRequestInterface $request,
        private readonly string $cookieName,
        private readonly int $cookieLifetime,
        bool $autoStart,
        private readonly ?string $signingKey = null,
        private readonly ?string $encryptionKey = null,
        private readonly ?bool $cookieSecure = null,
        private readonly bool $cookieHttpOnly = true,
        private readonly ?string $cookieSameSite = 'Lax',
        private readonly string $cookiePath = '/',
        private readonly ?string $cookieDomain = null,
        private readonly ?LoggerInterface $logger = null,
        /**
         * 反序列化白名单：仅显式列出的类允许还原，空数组等价于 false（默认加固）.
         *
         * 旧版本会话里直存业务身份对象时，需要把该类加入
         * application.web.session.allowed_classes 才能在升级后继续还原，
         * 否则对象会变成 __PHP_Incomplete_Class 并被丢弃（用户被登出）.
         *
         * @var list<string>
         */
        private readonly array $allowedClasses = [],
    ) {
        $this->validateKeys();
        $this->autoStart = $autoStart;

        // 输出不安全模式警告
        if (null === $this->signingKey && null === $this->encryptionKey) {
            @trigger_error(
                '会话数据未加密或签名，存在安全风险。建议在配置中提供 session_signing_key 或 session_encryption_key。',
                E_USER_WARNING
            );
        }
    }

    /**
     * 本进程内累计被丢弃的会话条目数.
     *
     * 数值增长即出现「会话对象不在白名单 → 用户被登出」，可作为监控指标暴露；
     * 计数按进程累计（swoole 常驻 worker 内持续累加），需要周期性采集。
     */
    public static function getDiscardedIncompleteEntryCount(): int
    {
        return self::$discardedIncompleteEntries;
    }

    /**
     * {@inheritdoc}
     */
    public function start(): void
    {
        if ($this->started) {
            return;
        }
        $cookies = $this->request->getCookieParams();
        if (isset($cookies[$this->cookieName]) && $this->validateSessionId($cookies[$this->cookieName])) {
            $this->sessionId = $cookies[$this->cookieName];
            $sessionDataRead = $this->sessionHandler->read($this->sessionId);
            $this->sessionData = $this->decode(is_string($sessionDataRead) ? $sessionDataRead : '');
            $this->originalDataHash = $this->calculateDataHash($this->sessionData);
        } else {
            $this->sessionId = null;
            $this->sessionData = [];
            $this->originalDataHash = $this->calculateDataHash([]);
        }

        $this->started = true;
    }

    /**
     * {@inheritdoc}
     */
    public function regenerateId(bool $deleteOldSession = true): void
    {
        if ($deleteOldSession) {
            if (null !== $this->sessionId) {
                $this->sessionHandler->destroy($this->sessionId);
            }
            $this->sessionData = [];
        }
        $this->sessionId = null;
    }

    /**
     * {@inheritdoc}
     */
    public function get($index, $defaultValue = null): mixed
    {
        $this->checkStart();

        return $this->sessionData[$index] ?? $defaultValue;
    }

    /**
     * {@inheritdoc}
     */
    public function set($index, $value): void
    {
        $this->checkStart();
        $this->sessionData[$index] = $value;
    }

    /**
     * {@inheritdoc}
     */
    public function has($index): bool
    {
        $this->checkStart();

        return isset($this->sessionData[$index]);
    }

    /**
     * {@inheritdoc}
     */
    public function remove($index): void
    {
        $this->checkStart();
        unset($this->sessionData[$index]);
    }

    /**
     * {@inheritdoc}
     */
    public function getId(): string
    {
        $this->checkStart();
        if (null === $this->sessionId) {
            $this->sessionId = $this->sessionHandler->create_sid();
        }

        return $this->sessionId;
    }

    /**
     * {@inheritdoc}
     */
    public function isStarted(): bool
    {
        return $this->started;
    }

    /**
     * {@inheritdoc}
     */
    public function destroy(bool $removeData = false): bool
    {
        if (null !== $this->sessionId) {
            $this->sessionHandler->destroy($this->sessionId);
        }
        if ($removeData) {
            $this->sessionData = [];
        }
        $this->started = false;
        $this->sessionId = null;

        return true;
    }

    /**
     * {@inheritdoc}
     *
     * @return mixed
     */
    public function current(): mixed
    {
        $this->checkStart();

        return current($this->sessionData);
    }

    /**
     * {@inheritdoc}
     */
    public function next(): void
    {
        $this->checkStart();

        next($this->sessionData);
    }

    /**
     * {@inheritdoc}
     *
     * @return mixed
     */
    public function key(): mixed
    {
        $this->checkStart();

        return key($this->sessionData);
    }

    /**
     * {@inheritdoc}
     */
    public function valid(): bool
    {
        $this->checkStart();

        return null !== key($this->sessionData);
    }

    /**
     * {@inheritdoc}
     */
    public function rewind(): void
    {
        $this->checkStart();

        reset($this->sessionData);
    }

    protected function validateSessionId(string $sid): bool
    {
        return SessionIdValidator::isValid($sid);
    }

    /**
     * 验证密钥格式和长度.
     */
    private function validateKeys(): void
    {
        if (null !== $this->signingKey) {
            // HMAC-SHA256 需要至少 32 字节密钥
            if (strlen($this->signingKey) < 32) {
                throw new \InvalidArgumentException('signingKey 必须至少 32 字节长度用于 HMAC-SHA256');
            }
        }

        if (null !== $this->encryptionKey) {
            // AES-256-GCM 需要正好 32 字节密钥
            if (32 !== strlen($this->encryptionKey)) {
                throw new \InvalidArgumentException('encryptionKey 必须正好 32 字节长度用于 AES-256-GCM');
            }
        }
    }

    /**
     * 丢弃反序列化后含 __PHP_Incomplete_Class 的键（含嵌套），并记录可观测信号.
     *
     * 旧版本允许会话里直存对象；加固改用 allowed_classes=false 后，这类
     * 值反序列化为 __PHP_Incomplete_Class。与其让调用方拿到一个既不是
     * 原对象也不是数组的残缺值再抛错，不如按未登录处理（该键被丢弃）。
     *
     * 该路径意味着「用户被判未登录」，绝不能静默：以 error 级别记录，
     * 同时累加进程内计数器（{@see self::getDiscardedIncompleteEntryCount()}），
     * 供监控采集；未注入 logger 时降级写 error_log，保证仍有输出。
     *
     * @param array<mixed> $sessionData
     *
     * @return array<mixed>
     */
    private function discardIncompleteClassEntries(array $sessionData): array
    {
        foreach ($sessionData as $key => $value) {
            if ($this->containsIncompleteClass($value)) {
                unset($sessionData[$key]);
                ++self::$discardedIncompleteEntries;
                $this->logDiscardedEntry($key);
            }
        }

        return $sessionData;
    }

    private function logDiscardedEntry(int|string $key): void
    {
        $message = '会话数据包含被禁止实例化的对象，已丢弃该键（用户需重新登录）；'
            .'如需还原业务身份对象，请将其类名加入 application.web.session.allowed_classes 白名单';
        $context = ['key' => $key, 'discarded_entries' => self::$discardedIncompleteEntries];

        if (null !== $this->logger) {
            $this->logger->error($message, $context);

            return;
        }

        // 未配置 logger 时也必须可观测，避免静默全员登出
        error_log(sprintf(
            '[kuiper\web] %s，key=%s，累计 %d 次',
            $message,
            (string) $key,
            self::$discardedIncompleteEntries
        ));
    }

    private function containsIncompleteClass(mixed $value): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsIncompleteClass($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param string $data
     *
     * @return array<mixed>
     */
    protected function decode($data): array
    {
        if (empty($data)) {
            return [];
        }

        // 不安全模式：使用 unserialize（向后兼容）。默认禁止对象实例化，
        // 避免会话存储中的恶意 payload 触发任意类的 __destruct/__wakeup；
        // 仅当配置了 application.web.session.allowed_classes 白名单时，
        // 白名单内的类才允许还原（旧格式直存身份对象的兼容路径）.
        if (null === $this->signingKey && null === $this->encryptionKey) {
            $sessionData = @unserialize($data, [
                'allowed_classes' => [] === $this->allowedClasses ? false : $this->allowedClasses,
            ]);
            if (!is_array($sessionData)) {
                return [];
            }

            // 不在 allowed_classes 白名单里的对象 payload 会变成
            // __PHP_Incomplete_Class：调用方（如 Auth::getIdentity）拿到它既
            // 不是原对象也不是数组，只能抛 UnauthorizedException。这里按键
            // 丢弃并记 error 日志/计数，让用户重新登录而不是收到一个硬错误。
            return $this->discardIncompleteClassEntries($sessionData);
        }

        // 安全模式：验证签名和/或解密
        try {
            $jsonData = $data;

            // 提取签名并验证
            if (null !== $this->signingKey) {
                $separator = strpos($jsonData, ':');
                if (false === $separator) {
                    throw new \RuntimeException('无效的会话数据格式：缺少签名分隔符');
                }

                $signature = substr($jsonData, 0, $separator);
                $jsonData = substr($jsonData, $separator + 1);

                if (!$this->verifySignature($jsonData, $signature)) {
                    throw new \RuntimeException('会话数据签名验证失败，数据可能被篡改');
                }
            }

            // 解密数据
            if (null !== $this->encryptionKey) {
                $jsonData = $this->decryptData($jsonData);
            }

            // 解析 JSON
            $sessionData = json_decode($jsonData, true, 512, JSON_THROW_ON_ERROR);

            return !is_array($sessionData) ? [] : $sessionData;
        } catch (\JsonException $e) {
            // 格式损坏：数据无法解析，丢弃并告警
            $this->logger?->warning('会话数据格式损坏，已丢弃', ['exception' => $e]);

            return [];
        } catch (\RuntimeException $e) {
            // 签名/解密失败意味着数据可能被篡改，按安全事件告警
            $this->logger?->warning('会话数据校验失败，已丢弃', ['exception' => $e]);

            return [];
        }
    }

    /**
     * @param mixed $session
     */
    protected function encode($session): string
    {
        // 有密钥时使用 JSON 序列化（更安全，支持子类）
        if (null !== $this->signingKey || null !== $this->encryptionKey) {
            $jsonData = json_encode($session, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (null !== $this->encryptionKey) {
                if (false === $jsonData) {
                    throw new \RuntimeException('Failed to encode session data');
                }
                $jsonData = $this->encryptData($jsonData);
            }

            if (false === $jsonData) {
                throw new \RuntimeException('Failed to encode session data');
            }
            if (null !== $this->signingKey) {
                $signature = $this->generateSignature($jsonData);

                // 格式: {signature}:{data}
                return $signature.':'.$jsonData;
            }

            return $jsonData;
        }

        // 无密钥时使用 serialize（向后兼容）
        return serialize($session);
    }

    /**
     * 生成 HMAC-SHA256 签名.
     */
    private function generateSignature(string $data): string
    {
        if (null === $this->signingKey) {
            throw new \RuntimeException('signing key is not configured');
        }

        return hash_hmac('sha256', $data, $this->signingKey);
    }

    /**
     * 验证 HMAC-SHA256 签名.
     */
    private function verifySignature(string $data, string $signature): bool
    {
        $expected = $this->generateSignature($data);

        return hash_equals($expected, $signature);
    }

    /**
     * 使用 AES-256-GCM 加密数据.
     */
    private function encryptData(string $data): string
    {
        $iv = random_bytes(12); // GCM 推荐的 IV 长度
        $tag = '';

        if (null === $this->encryptionKey) {
            throw new \RuntimeException('会话加密密钥未配置');
        }
        $ciphertext = openssl_encrypt(
            $data,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if (false === $ciphertext) {
            throw new \RuntimeException('会话数据加密失败');
        }

        // 格式: {base64(iv)}:{base64(tag)}:{base64(ciphertext)}
        return base64_encode($iv).':'.base64_encode($tag).':'.base64_encode($ciphertext);
    }

    /**
     * 使用 AES-256-GCM 解密数据.
     */
    private function decryptData(string $encryptedData): string
    {
        // 格式: {base64(iv)}:{base64(tag)}:{base64(ciphertext)}
        $parts = explode(':', $encryptedData, 3);
        if (3 !== count($parts)) {
            throw new \RuntimeException('无效的加密数据格式');
        }

        [$ivBase64, $tagBase64, $ciphertextBase64] = $parts;
        $iv = base64_decode($ivBase64, true);
        $tag = base64_decode($tagBase64, true);
        $ciphertext = base64_decode($ciphertextBase64, true);
        if (false === $iv || false === $tag || false === $ciphertext) {
            throw new \RuntimeException('会话数据 Base64 解码失败');
        }

        if (null === $this->encryptionKey) {
            throw new \RuntimeException('会话加密密钥未配置');
        }
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if (false === $plaintext) {
            throw new \RuntimeException('会话数据解密失败');
        }

        return $plaintext;
    }

    /**
     * 计算会话数据的哈希值，用于检测数据变化.
     *
     * 键序无关的稳定序列化：serialize() 保留键顺序，先递归 ksort 使
     * 键序不同的相同数据产生相同哈希
     *
     * @param array<mixed> $data
     */
    private function calculateDataHash(array $data): string
    {
        return hash('sha256', serialize($this->sortKeysRecursively($data)));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function sortKeysRecursively(array $data): array
    {
        ksort($data);
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = $this->sortKeysRecursively($value);
            }
        }

        return $data;
    }

    /**
     * {@inheritdoc}
     */
    public function setCookie(ResponseInterface $response): ResponseInterface
    {
        $cookies = ResponseHelper::parseSetCookieHeader($response->getHeader('set-cookie'));
        if ($this->isStarted()) {
            $sid = $this->getId();
            $currentHash = $this->calculateDataHash($this->sessionData);
            if ($this->originalDataHash !== $currentHash) {
                $sessionDataWrite = $this->encode($this->sessionData);
                $this->sessionHandler->write($sid, $sessionDataWrite);
                $this->originalDataHash = $currentHash;
            }
            // 安全属性来自显式配置，不再依赖 PHP 原生 session ini（本组件不使用原生 session）
            $attributes = ['Path' => $this->cookiePath];
            if (null !== $this->cookieDomain && '' !== $this->cookieDomain) {
                $attributes['Domain'] = $this->cookieDomain;
            }
            if ($this->cookieHttpOnly) {
                $attributes['HttpOnly'] = true;
            }
            if ($this->cookieLifetime > 0) {
                $attributes['Expires'] = gmdate('D, d M Y H:i:s T', time() + $this->cookieLifetime);
            }
            // cookieSecure 为 null 时按请求是否 https 自动决定；显式配置优先
            if ($this->cookieSecure ?? ('https' === $this->request->getUri()->getScheme())) {
                $attributes['Secure'] = true;
            }
            // SameSite=None 必须配合 Secure，配置为 None 时不输出该属性以避免 Cookie 被浏览器丢弃
            if (null !== $this->cookieSameSite && '' !== $this->cookieSameSite
                && 'none' !== strtolower($this->cookieSameSite)) {
                $attributes['SameSite'] = $this->cookieSameSite;
            }

            $cookies[$this->cookieName] = ResponseHelper::buildSetCookie($this->cookieName, $sid, $attributes);

            return ResponseHelper::setCookie($response, $cookies);
        }

        // not start, remove session cookie
        if (isset($cookies[$this->cookieName])) {
            unset($cookies[$this->cookieName]);

            return ResponseHelper::setCookie($response, $cookies);
        }

        return $response;
    }
}
