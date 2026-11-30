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

namespace kuiper\serializer\compiler;

use kuiper\reflection\ReflectionTypeInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * 编译后的类型验证器.
 *
 * 使用编译的 PHP 代码进行类型验证，提升性能
 */
class CompiledTypeValidator implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const TEMP_DIR = 'kuiper_validator_cache';

    /** @var array<string, callable> */
    private array $compiledValidators = [];

    private readonly string $tempDir;

    public function __construct(
        private readonly TypeValidationCodeGenerator $generator,
        /** @phpstan-ignore property.onlyWritten */
        private readonly string $secretKey = 'default-secret-key',
    ) {
        $this->tempDir = sys_get_temp_dir().'/'.self::TEMP_DIR;
        $this->ensureTempDirExists();
    }

    public function validate(ReflectionTypeInterface $type, mixed $value): bool
    {
        $cacheKey = $this->getCacheKey($type);
        $validator = $this->getValidator($cacheKey, $type);

        return $validator($value);
    }

    private function getValidator(string $cacheKey, ReflectionTypeInterface $type): callable
    {
        // 1. 检查内存缓存
        if (isset($this->compiledValidators[$cacheKey])) {
            return $this->compiledValidators[$cacheKey];
        }

        // 2. 生成并编译验证器
        $code = $this->generator->generate($type);
        $this->validateGeneratedCode($code);
        $validator = $this->compileValidator($code);

        // 3. 保存到内存缓存
        $this->compiledValidators[$cacheKey] = $validator;

        return $validator;
    }

    private function compileValidator(string $code): callable
    {
        // 使用临时文件 + require 替代 eval()，更安全
        $signature = hash('sha256', $code);
        $tmpFile = $this->tempDir.'/validator_'.$signature.'.php';

        if (!file_exists($tmpFile)) {
            $phpCode = '<?php return function($value) { return '.$code.'; };';
            // 线程唯一临时文件 + 原子 rename，避免读到其他 worker 写了一半的文件
            $tempFile = $tmpFile.'.tmp.'.getmypid().'-'.bin2hex(random_bytes(8));
            if (false === @file_put_contents($tempFile, $phpCode) || !@rename($tempFile, $tmpFile)) {
                @unlink($tempFile);
                if (!file_exists($tmpFile)) {
                    throw new \RuntimeException(sprintf('Cannot write validator file: %s', $tmpFile));
                }
            }
        }

        $function = require $tmpFile;

        if (!is_callable($function)) {
            throw new \RuntimeException('Failed to compile type validator');
        }

        $this->logger?->debug('Compiled type validator', ['signature' => $signature]);

        return $function;
    }

    private function getCacheKey(ReflectionTypeInterface $type): string
    {
        // 使用类型名称而不是 MD5，避免哈希冲突
        $typeName = $type->getName();

        return 'validator_'.str_replace('\\', '_', $typeName);
    }

    private function ensureTempDirExists(): void
    {
        if (!is_dir($this->tempDir) && !@mkdir($this->tempDir, 0755, true) && !is_dir($this->tempDir)) {
            throw new \RuntimeException(sprintf('Cannot create validator temp directory: %s', $this->tempDir));
        }
    }

    private function validateGeneratedCode(string $code): void
    {
        // 白名单验证：只允许安全的代码模式
        $allowedPatterns = [
            '/^true$/',                                               // 字面量 true（用于 mixed/未知类型）
            '/^is_[a-z_]+\(\$value\)(?:\s*\|\|\s*[^\n]+)?$/',  // is_int(), is_string() 等
            '/^is_array\(\$value\)$/',                              // is_array()
            '/^is_bool\(\$value\)(?:\s*\|\|\s*[^\n]+)?$/',        // is_bool()
            '/^\$value instanceof \\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*$/',  // instanceof
            '/^(?:is_[a-z_]+\(\$value\)|\$value instanceof \\\\[a-zA-Z0-9_\\\\]+)(?:\s*\|\|\s*)+$/',  // 组合条件
            // 数组元素校验（TypeValidationCodeGenerator::generateArrayValidator 生成）
            '/^is_array\(\$value\) && array_reduce\(\$value, function\(\$carry, \$item\) \{ return \$carry && \(.+\); \}, true\)$/',
        ];

        $code = trim($code);
        $isValid = false;

        foreach ($allowedPatterns as $pattern) {
            if (preg_match($pattern, $code)) {
                $isValid = true;
                break;
            }
        }

        if (!$isValid) {
            throw new \RuntimeException('Generated code contains unsafe patterns: '.$code);
        }
    }
}
