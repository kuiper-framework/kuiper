<?php

declare(strict_types=1);

namespace kuiper\integration\serializer;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\normalizer\ExceptionNormalizer;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use kuiper\serializer\NormalizerInterface;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Serializer Normalizer 文档中代码示例的集成测试
 * 确保文档中的标准化器示例始终有效且与API保持一致.
 */
class NormalizerTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                \UnitEnum::class => new PhpEnumNormalizer(),
                \Exception::class => new ExceptionNormalizer(),
            ]
        );
    }

    /**
     * 测试 NormalizerInterface 接口存在且可实现.
     */
    public function testNormalizerInterfaceExists(): void
    {
        $normalizer = new class implements NormalizerInterface {
            public function normalize(mixed $object): mixed
            {
                return $object;
            }

            public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
            {
                return $data;
            }
        };

        $this->assertInstanceOf(NormalizerInterface::class, $normalizer);
    }

    /**
     * 测试标准化 vs JSON 序列化.
     */
    public function testNormalizationVsJsonSerialization(): void
    {
        $user = new NormalizerTestUser('Alice', 30);

        // 标准化：对象 → 数组
        $array = $this->serializer->normalize($user);
        $this->assertIsArray($array);
        $this->assertEquals('Alice', $array['name']);
        $this->assertEquals(30, $array['age']);

        // JSON 序列化：数组 → JSON
        $json = $this->serializer->toJson($user);
        $this->assertJson($json);
        $this->assertStringContainsString('Alice', $json);

        // 反序列化：JSON → 对象
        $restored = $this->serializer->fromJson($json, NormalizerTestUser::class);
        $this->assertInstanceOf(NormalizerTestUser::class, $restored);
        $this->assertEquals('Alice', $restored->getName());
    }

    /**
     * 测试 DateTimeNormalizer - RFC3339 格式序列化.
     */
    public function testDateTimeNormalizerRfc3339Serialization(): void
    {
        $event = new NormalizerTestEvent('Conference', new \DateTimeImmutable('2024-03-15 10:00:00', new \DateTimeZone('UTC')));

        $json = $this->serializer->toJson($event);
        $this->assertJson($json);
        $this->assertStringContainsString('2024-03-15T10:00:00', $json);
        $this->assertStringContainsString('+00:00', $json);
    }

    /**
     * 测试 DateTimeNormalizer - 从 RFC3339 字符串反序列化.
     */
    public function testDateTimeNormalizerDeserializationFromRfc3339(): void
    {
        $json = '{"name":"Meeting","startTime":"2024-03-15T14:30:00+08:00"}';
        $event = $this->serializer->fromJson($json, NormalizerTestEvent::class);

        $this->assertInstanceOf(NormalizerTestEvent::class, $event);
        $this->assertInstanceOf(\DateTimeImmutable::class, $event->getStartTime());
        $this->assertEquals('Meeting', $event->getName());
    }

    /**
     * 测试 DateTimeNormalizer - 时区处理.
     */
    public function testDateTimeNormalizerTimezoneHandling(): void
    {
        $dt = new \DateTimeImmutable('2024-03-15 10:00:00', new \DateTimeZone('Asia/Shanghai'));
        $json = $this->serializer->toJson(['time' => $dt]);

        $this->assertStringContainsString('+08:00', $json);
    }

    /**
     * 测试 PhpEnumNormalizer - UnitEnum 序列化.
     */
    public function testPhpEnumNormalizerUnitEnum(): void
    {
        $task = new NormalizerTestTask('Review', NormalizerTestStatus::PENDING, NormalizerTestPriority::HIGH);

        $array = $this->serializer->normalize($task);
        $this->assertEquals('PENDING', $array['status']); // BackedEnum 序列化为名称
        $this->assertEquals('HIGH', $array['priority']);   // UnitEnum 序列化为名称
    }

    /**
     * 测试 PhpEnumNormalizer - BackedEnum 反序列化.
     */
    public function testPhpEnumNormalizerBackedEnumDeserialization(): void
    {
        // 通过名称反序列化
        $json1 = '{"title":"Task 1","status":"PENDING","priority":"HIGH"}';
        $task1 = $this->serializer->fromJson($json1, NormalizerTestTask::class);
        $this->assertEquals(NormalizerTestStatus::PENDING, $task1->getStatus());
        $this->assertEquals(NormalizerTestPriority::HIGH, $task1->getPriority());
    }

    /**
     * 测试 PhpEnumNormalizer - 在 DTO 中使用枚举.
     */
    public function testPhpEnumNormalizerInDto(): void
    {
        $order = new NormalizerTestOrderDto('ORD-001', NormalizerTestOrderStatus::PAID, new \DateTimeImmutable('2024-03-15T10:30:00+00:00'));

        $json = $this->serializer->toJson($order);
        $this->assertJson($json);
        $this->assertStringContainsString('"status":"PAID"', $json);
        $this->assertStringContainsString('ORD-001', $json);
    }

    /**
     * 测试 ExceptionNormalizer - 异常序列化.
     */
    public function testExceptionNormalizerSerialization(): void
    {
        try {
            throw new \RuntimeException('Something went wrong', 500);
        } catch (\Exception $e) {
            $normalized = $this->serializer->normalize($e);
            // ExceptionNormalizer 将异常序列化为 base64 编码的 JSON 字符串
            $this->assertIsString($normalized);
            $decoded = json_decode(base64_decode($normalized, true), true);
            $this->assertIsArray($decoded);
            $this->assertEquals('RuntimeException', $decoded['class']);
            $this->assertEquals('Something went wrong', $decoded['message']);
            $this->assertEquals(500, $decoded['code']);
        }
    }

    /**
     * 测试 ExceptionNormalizer - 在 DTO 中使用.
     */
    public function testExceptionNormalizerInDto(): void
    {
        $error = new NormalizerTestErrorResponse(
            success: false,
            error: new \InvalidArgumentException('Invalid parameter: userId'),
            timestamp: new \DateTimeImmutable('2024-03-15T10:30:00+00:00')
        );

        $json = $this->serializer->toJson($error);
        $this->assertJson($json);
        // ExceptionNormalizer 将异常序列化为 base64 编码字符串
        $data = json_decode($json, true);
        $this->assertArrayHasKey('error', $data);
        $this->assertIsString($data['error']);
        $decoded = json_decode(base64_decode($data['error'], true), true);
        $this->assertEquals('InvalidArgumentException', $decoded['class']);
        $this->assertEquals('Invalid parameter: userId', $decoded['message']);
    }

    /**
     * 测试自定义 Normalizer - MoneyNormalizer.
     */
    public function testCustomMoneyNormalizer(): void
    {
        $serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                NormalizerTestMoney::class => new NormalizerTestMoneyNormalizer(),
            ]
        );

        $price = new NormalizerTestPrice('Book', new NormalizerTestMoney(1999, 'CNY'));

        $json = $serializer->toJson($price);
        $this->assertJson($json);
        $this->assertStringContainsString('"amount":1999', $json);
        $this->assertStringContainsString('"currency":"CNY"', $json);
        $this->assertStringContainsString('CNY 19.99', $json);
    }

    /**
     * 测试自定义 Normalizer - Money 反序列化.
     */
    public function testCustomMoneyNormalizerDeserialization(): void
    {
        $serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                NormalizerTestMoney::class => new NormalizerTestMoneyNormalizer(),
            ]
        );

        $json = '{"productName":"Book","price":{"amount":2999,"currency":"USD"}}';
        $data = $serializer->fromJson($json, NormalizerTestPrice::class);

        $this->assertInstanceOf(NormalizerTestPrice::class, $data);
        $this->assertInstanceOf(NormalizerTestMoney::class, $data->getPrice());
        $this->assertEquals(2999, $data->getPrice()->getAmount());
        $this->assertEquals('USD', $data->getPrice()->getCurrency());
    }

    /**
     * 测试自定义 Normalizer - 脱敏处理.
     */
    public function testCustomPhoneNormalizerMasking(): void
    {
        $serializer = new Serializer(
            normalizers: [
                NormalizerTestPhone::class => new NormalizerTestPhoneNormalizer(),
            ]
        );

        $phone = new NormalizerTestPhone('13812348888', '+86');
        $json = $serializer->toJson(['phone' => $phone]);

        // 验证脱敏处理
        $this->assertStringContainsString('138****8888', $json);
        $this->assertStringNotContainsString('13812348888', $json);
    }

    /**
     * 测试自定义 Normalizer - GeoJSON 格式.
     */
    public function testCustomGeoPointNormalizer(): void
    {
        $serializer = new Serializer(
            normalizers: [
                NormalizerTestGeoPoint::class => new NormalizerTestGeoPointNormalizer(),
            ]
        );

        $point = new NormalizerTestGeoPoint(39.9042, 116.4074);
        $json = $serializer->toJson(['location' => $point]);

        // 验证 GeoJSON 格式
        $this->assertStringContainsString('"type":"Point"', $json);
        $this->assertStringContainsString('"coordinates":[116.4074,39.9042]', $json);
    }

    /**
     * 测试标准化器注册 - 构造函数注册.
     */
    public function testNormalizerRegistrationViaConstructor(): void
    {
        $serializer = new Serializer(
            normalizers: [
                NormalizerTestMoney::class => new NormalizerTestMoneyNormalizer(),
                NormalizerTestPhone::class => new NormalizerTestPhoneNormalizer(),
            ]
        );

        $money = new NormalizerTestMoney(1000, 'USD');
        $json = $serializer->toJson(['price' => $money]);

        $this->assertJson($json);
    }

    /**
     * 测试标准化器注册 - 方法注册.
     */
    public function testNormalizerRegistrationViaMethod(): void
    {
        $serializer = new Serializer();
        $serializer->addObjectNormalizer(NormalizerTestMoney::class, new NormalizerTestMoneyNormalizer());
        $serializer->addObjectNormalizer(NormalizerTestPhone::class, new NormalizerTestPhoneNormalizer());

        $money = new NormalizerTestMoney(1000, 'USD');
        $json = $serializer->toJson(['price' => $money]);

        $this->assertJson($json);
    }

    /**
     * 测试标准化器覆盖.
     */
    public function testNormalizerOverride(): void
    {
        $serializer = new Serializer();

        // 第一次注册
        $serializer->addObjectNormalizer(NormalizerTestMoney::class, new class implements NormalizerInterface {
            public function normalize(mixed $object): mixed
            {
                return ['version' => 'v1'];
            }

            public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
            {
                return new NormalizerTestMoney(0, '');
            }
        });

        // 第二次注册（覆盖）
        $serializer->addObjectNormalizer(NormalizerTestMoney::class, new NormalizerTestMoneyNormalizer());

        $money = new NormalizerTestMoney(1000, 'USD');
        $result = $serializer->normalize(['price' => $money]);

        // 验证使用的是第二个 normalizer
        $this->assertArrayHasKey('formatted', $result['price']);
    }
}

// ==================== 测试用实体类 ====================

class NormalizerTestUser
{
    public function __construct(
        private readonly string $name,
        private readonly int $age,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getAge(): int
    {
        return $this->age;
    }
}

class NormalizerTestEvent
{
    public function __construct(
        private readonly string $name,
        private readonly \DateTimeImmutable $startTime,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStartTime(): \DateTimeImmutable
    {
        return $this->startTime;
    }
}

enum NormalizerTestStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
}

enum NormalizerTestPriority
{
    case LOW;
    case MEDIUM;
    case HIGH;
}

class NormalizerTestTask
{
    public function __construct(
        private readonly string $title,
        private readonly NormalizerTestStatus $status,
        private readonly NormalizerTestPriority $priority,
    ) {
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getStatus(): NormalizerTestStatus
    {
        return $this->status;
    }

    public function getPriority(): NormalizerTestPriority
    {
        return $this->priority;
    }
}

enum NormalizerTestOrderStatus: string
{
    case CREATED = 'created';
    case PAID = 'paid';
    case SHIPPED = 'shipped';
    case COMPLETED = 'completed';
}

class NormalizerTestOrderDto
{
    public function __construct(
        public readonly string $orderId,
        public readonly NormalizerTestOrderStatus $status,
        public readonly ?\DateTimeImmutable $paidAt = null,
    ) {
    }
}

class NormalizerTestErrorResponse
{
    public function __construct(
        public readonly bool $success = false,
        public readonly ?\Exception $error = null,
        public readonly ?\DateTimeImmutable $timestamp = null,
    ) {
    }
}

// ==================== Money 值对象和 Normalizer ====================

class NormalizerTestMoney
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function toString(): string
    {
        $major = intdiv($this->amount, 100);
        $minor = abs($this->amount % 100);

        return sprintf('%s %d.%02d', $this->currency, $major, $minor);
    }
}

class NormalizerTestPrice
{
    public function __construct(
        private readonly string $productName,
        private readonly NormalizerTestMoney $price,
    ) {
    }

    public function getProductName(): string
    {
        return $this->productName;
    }

    public function getPrice(): NormalizerTestMoney
    {
        return $this->price;
    }
}

class NormalizerTestMoneyNormalizer implements NormalizerInterface
{
    public function normalize(mixed $object): mixed
    {
        if (!$object instanceof NormalizerTestMoney) {
            throw new \InvalidArgumentException('Expected Money object');
        }

        return [
            'amount' => $object->amount,
            'currency' => $object->currency,
            'formatted' => $object->toString(),
        ];
    }

    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Expected array data');
        }

        if (!isset($data['amount'], $data['currency'])) {
            throw new \InvalidArgumentException('Missing amount or currency');
        }

        return new NormalizerTestMoney(
            amount: (int) $data['amount'],
            currency: (string) $data['currency']
        );
    }
}

// ==================== Phone 值对象和 Normalizer（脱敏） ====================

class NormalizerTestPhone
{
    public function __construct(
        private readonly string $number,
        private readonly string $countryCode = '+86',
    ) {
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }
}

class NormalizerTestPhoneNormalizer implements NormalizerInterface
{
    public function normalize(mixed $object): mixed
    {
        if (!$object instanceof NormalizerTestPhone) {
            return $object;
        }

        $number = $object->getNumber();
        // 脱敏处理：138****8888
        $masked = substr($number, 0, 3).'****'.substr($number, -4);

        return [
            'number' => $masked,
            'countryCode' => $object->getCountryCode(),
        ];
    }

    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        return new NormalizerTestPhone($data['number'], $data['countryCode'] ?? '+86');
    }
}

// ==================== GeoPoint 值对象和 Normalizer（GeoJSON） ====================

class NormalizerTestGeoPoint
{
    public function __construct(
        private readonly float $latitude,
        private readonly float $longitude,
    ) {
    }

    public function getLatitude(): float
    {
        return $this->latitude;
    }

    public function getLongitude(): float
    {
        return $this->longitude;
    }
}

class NormalizerTestGeoPointNormalizer implements NormalizerInterface
{
    public function normalize(mixed $object): mixed
    {
        if (!$object instanceof NormalizerTestGeoPoint) {
            return $object;
        }

        // 序列化为 GeoJSON 格式
        return [
            'type' => 'Point',
            'coordinates' => [$object->getLongitude(), $object->getLatitude()],
        ];
    }

    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        if (isset($data['coordinates']) && is_array($data['coordinates'])) {
            return new NormalizerTestGeoPoint($data['coordinates'][1], $data['coordinates'][0]);
        }

        return new NormalizerTestGeoPoint($data['latitude'], $data['longitude']);
    }
}
