<?php

declare(strict_types=1);

namespace kuiper\serializer\compiler;

use kuiper\reflection\parser\PhpstanTypeParser;
use PHPUnit\Framework\TestCase;

class TypeValidationCodeGeneratorTest extends TestCase
{
    private TypeValidationCodeGenerator $generator;
    private PhpstanTypeParser $parser;

    protected function setUp(): void
    {
        $this->generator = new TypeValidationCodeGenerator();
        $this->parser = new PhpstanTypeParser();
    }

    /**
     * 安全地编译代码为可调用函数.
     */
    private function compileValidator(string $code): callable
    {
        $tmpDir = sys_get_temp_dir().'/kuiper_test_validators';
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0755, true);
        }

        $signature = hash('sha256', $code);
        $tmpFile = $tmpDir.'/validator_'.$signature.'.php';

        if (!file_exists($tmpFile)) {
            $phpCode = '<?php return function($value) { return '.$code.'; };';
            file_put_contents($tmpFile, $phpCode);
        }

        $validator = require $tmpFile;

        if (!is_callable($validator)) {
            $this->fail('Failed to compile validator');
        }

        return $validator;
    }

    public function testGenerateIntValidator()
    {
        $type = $this->parser->parse('int');
        $code = $this->generator->generate($type);

        $this->assertStringContainsString('is_int($value)', $code);
        $this->assertStringContainsString('preg_match("/^-?\d+$/", $value)', $code);

        // 测试生成的代码可以正确执行
        $validator = $this->compileValidator($code);
        $this->assertTrue($validator(42));
        $this->assertTrue($validator('42'));
        $this->assertFalse($validator('abc'));
    }

    public function testGenerateFloatValidator()
    {
        $type = $this->parser->parse('float');
        $code = $this->generator->generate($type);

        $this->assertStringContainsString('is_float($value)', $code);
        $this->assertStringContainsString('is_numeric($value)', $code);

        $validator = $this->compileValidator($code);
        $this->assertTrue($validator(3.14));
        $this->assertTrue($validator('3.14'));
        $this->assertFalse($validator('abc'));
    }

    public function testGenerateStringValidator()
    {
        $type = $this->parser->parse('string');
        $code = $this->generator->generate($type);

        $this->assertSame('is_string($value)', $code);

        $validator = $this->compileValidator($code);
        $this->assertTrue($validator('hello'));
        $this->assertFalse($validator(123));
    }

    public function testGenerateBoolValidator()
    {
        $type = $this->parser->parse('bool');
        $code = $this->generator->generate($type);

        $this->assertStringContainsString('is_bool($value)', $code);
        $this->assertStringContainsString('$value === "1"', $code);
        $this->assertStringContainsString('$value === "0"', $code);

        $validator = $this->compileValidator($code);
        $this->assertTrue($validator(true));
        $this->assertTrue($validator(false));
        $this->assertTrue($validator('1'));
        $this->assertTrue($validator(1));
        $this->assertTrue($validator('0'));
        $this->assertTrue($validator(0));
        $this->assertFalse($validator('2'));
    }

    public function testGenerateArrayValidator()
    {
        $type = $this->parser->parse('array');
        $code = $this->generator->generate($type);

        $this->assertSame('is_array($value)', $code);

        $validator = $this->compileValidator($code);
        $this->assertTrue($validator([]));
        $this->assertTrue($validator([1, 2, 3]));
        $this->assertFalse($validator('string'));
    }

    public function testGenerateIntArrayValidator()
    {
        $type = $this->parser->parse('int[]');
        $code = $this->generator->generate($type);

        // 验证生成的代码包含数组和元素类型检查
        $this->assertNotEmpty($code);
        $this->assertStringContainsString('is_array($value)', $code);
        $this->assertStringContainsString('is_int($item)', $code);

        $validator = $this->compileValidator($code);
        // int[] 验证器应该正确验证每个元素都是整数
        $this->assertTrue($validator([1, 2, 3]));
        $this->assertFalse($validator(['a', 'b']));
        $this->assertTrue($validator([]));
    }

    public function testGenerateUnionTypeValidator()
    {
        $type = $this->parser->parse('int|string');
        $code = $this->generator->generate($type);

        $this->assertStringContainsString(' || ', $code);
        $this->assertStringContainsString('is_int($value)', $code);
        $this->assertStringContainsString('is_string($value)', $code);

        $validator = $this->compileValidator($code);
        $this->assertTrue($validator(42));
        $this->assertTrue($validator('hello'));
        $this->assertFalse($validator([]));
    }

    /**
     * 含 null 的联合类型不能恒真：null 必须是独立分支（只接受 null），
     * 否则 int|string|null 对任意值都验证通过.
     */
    public function testGenerateValidatorWithNullInUnion(): void
    {
        $type = $this->parser->parse('int|string|null');
        $validator = $this->generator->generateValidator($type);

        $this->assertTrue($validator(42));
        $this->assertTrue($validator('hello'));
        $this->assertTrue($validator(null));
        $this->assertFalse($validator(['x']));
        $this->assertFalse($validator(new \stdClass()));
    }

    /**
     * 单独的 null 类型只接受 null.
     */
    public function testGenerateValidatorForNullType(): void
    {
        $type = $this->parser->parse('null');
        $validator = $this->generator->generateValidator($type);

        $this->assertTrue($validator(null));
        $this->assertFalse($validator(0));
        $this->assertFalse($validator(''));
    }

    public function testGenerateClassValidator()
    {
        $type = $this->parser->parse(\DateTime::class);
        $code = $this->generator->generate($type);

        $this->assertStringContainsString('instanceof \\'.\DateTime::class, $code);

        $validator = $this->compileValidator($code);
        $this->assertTrue($validator(new \DateTime()));
        $this->assertFalse($validator('string'));
    }
}
