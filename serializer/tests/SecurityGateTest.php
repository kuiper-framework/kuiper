<?php

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\fixtures\InstantiateTracker;
use kuiper\serializer\fixtures\TestNestedChild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 反序列化安全闸门测试（变异测试试点 #30 的幸存变异体修复）.
 *
 * Infection 变异测试显示：删除 checkClassAllowed 调用、黑名单数组项、
 * unserialize 的 allowed_classes 选项后，测试套件依然全绿——这些安全
 * 行为此前没有任何断言。本文件把三个安全闸门全部锁死：
 *
 * 1. strict_mode 白名单（Serializer::$allowedClasses 非空时启用）
 * 2. 危险类黑名单（非严格模式下的 isDangerousClass）
 * 3. v0.8 报文对象注入防护（ExceptionNormalizer::tryUnserialize 的
 *    allowed_classes=false，见 ExceptionNormalizerCompatTest）
 */
class SecurityGateTest extends TestCase
{
    // ===== strict_mode 白名单 =====

    public function testStrictModeRejectsClassOutsideWhitelist(): void
    {
        $serializer = new Serializer(allowedClasses: [TestNestedChild::class]);

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage("Class '".\stdClass::class."' is not in the deserialization whitelist");

        $serializer->fromJson('{"a": 1}', \stdClass::class);
    }

    public function testStrictModeAllowsWhitelistedClass(): void
    {
        $serializer = new Serializer(allowedClasses: [TestNestedChild::class]);

        $obj = $serializer->fromJson('{"foo": "bar"}', TestNestedChild::class);

        $this->assertInstanceOf(TestNestedChild::class, $obj);
        $this->assertSame('bar', $obj->foo);
    }

    public function testStrictModeWildcardAllowsWholeNamespace(): void
    {
        $serializer = new Serializer(allowedClasses: ['kuiper\serializer\fixtures\*']);

        $obj = $serializer->fromJson('{"foo": "bar"}', TestNestedChild::class);

        $this->assertInstanceOf(TestNestedChild::class, $obj);
    }

    public function testStrictModeWildcardDoesNotMatchSiblingNamespace(): void
    {
        // 通配符只匹配前缀下的子命名空间，不得放行相邻命名空间
        $serializer = new Serializer(allowedClasses: ['kuiper\serializer\fixtures\*']);

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage('is not in the deserialization whitelist');

        $serializer->fromJson('[]', \stdClass::class);
    }

    public function testStrictModeEmptyWhitelistKeepsBlacklistOnly(): void
    {
        // allowedClasses 为空数组 = 非严格模式：白名单不启用，只查黑名单
        $serializer = new Serializer();

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage('blacklisted');

        $serializer->fromJson('[]', \ReflectionClass::class);
    }

    // ===== 危险类黑名单 =====

    /**
     * 黑名单里每个在本机可解析的类都必须单独断言：删除黑名单数组中的
     * 任意一项（Infection ArrayItemRemoval）都会被对应用例杀死.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function provideDangerousClasses(): iterable
    {
        yield 'ReflectionClass' => [\ReflectionClass::class];
        yield 'ReflectionFunction' => [\ReflectionFunction::class];
        yield 'ReflectionMethod' => [\ReflectionMethod::class];
        yield 'ReflectionProperty' => [\ReflectionProperty::class];
        yield 'SimpleXMLElement' => [\SimpleXMLElement::class];
        yield 'DOMDocument' => [\DOMDocument::class];
        yield 'SplObjectStorage' => [\SplObjectStorage::class];
        yield 'GuzzleHttp FileCookieJar' => ['GuzzleHttp\Cookie\FileCookieJar'];
        yield 'Monolog RotatingFileHandler' => ['Monolog\Handler\RotatingFileHandler'];
    }

    /**
     * @param class-string $dangerousClass
     */
    #[DataProvider('provideDangerousClasses')]
    public function testBlacklistedClassIsRejectedOnDenormalize(string $dangerousClass): void
    {
        $serializer = new Serializer();

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage("Class '$dangerousClass' is blacklisted");

        $serializer->fromJson('[]', $dangerousClass);
    }

    public function testDangerousSubclassIsRejected(): void
    {
        // 黑名单按 is_a 递归匹配子类：&& 变异（精确名比较）必须被子类用例杀死
        $subclass = get_class(new class(\stdClass::class) extends \ReflectionClass {
        });
        $serializer = new Serializer();

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage('blacklisted');

        $serializer->fromJson('[]', $subclass);
    }

    /**
     * 报文里埋入带副作用的类对象：allowed_classes=false 必须阻止实例化
     * （__PHP_Incomplete_Class 占位，不执行构造函数），数组 payload 本身
     * 仍要能还原成异常.
     */
    public function testV08PayloadWithObjectCannotInstantiateInjectedClass(): void
    {
        InstantiateTracker::$constructed = 0;

        // 手写 serialize 字符串（等同攻击者构造报文，不经过本地实例化）：
        // a:3 payload 里第 3 个值是 InstantiateTracker 的对象段
        $payload = sprintf(
            'a:3:{s:5:"class";s:%d:"%s";s:7:"message";s:15:"upstream failed";s:4:"evil";O:%d:"%s":0:{}}',
            \strlen(\RuntimeException::class),
            \RuntimeException::class,
            \strlen(InstantiateTracker::class),
            InstantiateTracker::class
        );

        $normalizer = new \kuiper\serializer\normalizer\ExceptionNormalizer();
        $exception = $normalizer->denormalize(base64_encode($payload), \Exception::class);

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame('upstream failed', $exception->getMessage());
        $this->assertSame(0, InstantiateTracker::$constructed, '报文中的对象必须不得被实例化');
    }

    // ===== normalizer 注入校验 =====

    public function testConstructorRejectsNonNormalizerValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement NormalizerInterface');

        new Serializer(normalizers: [TestNestedChild::class => new \stdClass()]);
    }
}
