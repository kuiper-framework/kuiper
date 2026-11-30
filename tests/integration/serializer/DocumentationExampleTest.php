<?php

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * Serializer 模块文档示例集成测试.
 *
 * 验证所有文档示例代码可正常运行
 */
class DocumentationExampleTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                \UnitEnum::class => new PhpEnumNormalizer(),
            ]
        );
    }

    /**
     * 测试简单对象序列化.
     */
    public function testSimpleObjectSerialization(): void
    {
        $user = new TestUser('Alice', 30, 'alice@example.com');

        // 标准化为数组
        $array = $this->serializer->normalize($user);
        $this->assertIsArray($array);
        $this->assertEquals('Alice', $array['name']);
        $this->assertEquals(30, $array['age']);
        $this->assertEquals('alice@example.com', $array['email']);

        // 序列化为 JSON
        $json = $this->serializer->toJson($user);
        $this->assertJson($json);
        $this->assertStringContainsString('Alice', $json);
    }

    /**
     * 测试简单对象反序列化.
     */
    public function testSimpleObjectDeserialization(): void
    {
        $json = '{"name":"Bob","age":25,"email":"bob@example.com"}';

        $result = $this->serializer->fromJson($json, TestUser::class);
        $this->assertInstanceOf(TestUser::class, $result);
        $this->assertEquals('Bob', $result->getName());
        $this->assertEquals(25, $result->getAge());
        $this->assertEquals('bob@example.com', $result->getEmail());
    }

    /**
     * 测试数组反序列化.
     */
    public function testArrayDeserialization(): void
    {
        $json = '[{"name":"Alice","age":30},{"name":"Bob","age":25}]';

        $result = $this->serializer->fromJson($json, 'array<'.TestUser::class.'>');
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertInstanceOf(TestUser::class, $result[0]);
        $this->assertEquals('Alice', $result[0]->getName());
    }

    /**
     * 测试 DateTime 序列化.
     */
    public function testDateTimeSerialization(): void
    {
        $event = new TestEvent(
            'Conference',
            new \DateTimeImmutable('2024-03-15 10:30:00', new \DateTimeZone('UTC'))
        );

        $array = $this->serializer->normalize($event);
        $this->assertIsArray($array);
        $this->assertEquals('Conference', $array['name']);
        $this->assertIsString($array['startTime']);
        $this->assertStringContainsString('2024-03-15', $array['startTime']);
    }

    /**
     * 测试 DateTime 反序列化.
     */
    public function testDateTimeDeserialization(): void
    {
        $json = '{"name":"Meeting","startTime":"2024-03-15T14:30:00+08:00"}';

        $result = $this->serializer->fromJson($json, TestEvent::class);
        $this->assertInstanceOf(TestEvent::class, $result);
        $this->assertEquals('Meeting', $result->getName());
        $this->assertInstanceOf(\DateTimeImmutable::class, $result->getStartTime());
    }

    /**
     * 测试枚举序列化.
     */
    public function testEnumSerialization(): void
    {
        $task = new TestTask(
            'Review code',
            TestPriority::HIGH,
            TestStatus::PENDING
        );

        $array = $this->serializer->normalize($task);
        $this->assertIsArray($array);
        $this->assertEquals('Review code', $array['title']);
        $this->assertEquals('HIGH', $array['priority']);
        // BackedEnum 序列化返回名称
        $this->assertEquals('PENDING', $array['status']);
    }

    /**
     * 测试枚举反序列化.
     */
    public function testEnumDeserialization(): void
    {
        // 通过名称反序列化 UnitEnum
        $json = '{"title":"Task 1","priority":"HIGH","status":"pending"}';
        $result = $this->serializer->fromJson($json, TestTask::class);
        $this->assertInstanceOf(TestTask::class, $result);
        $this->assertEquals(TestPriority::HIGH, $result->getPriority());
        $this->assertEquals(TestStatus::PENDING, $result->getStatus());
    }

    /**
     * 测试嵌套对象序列化.
     */
    public function testNestedObjectSerialization(): void
    {
        $address = new TestAddress('Beijing', 'Tech Street', '100000');
        $company = new TestCompany('Tech Corp', $address);

        $json = $this->serializer->toJson($company, JSON_PRETTY_PRINT);
        $this->assertJson($json);

        $decoded = json_decode($json, true);
        $this->assertEquals('Tech Corp', $decoded['name']);
        $this->assertEquals('Beijing', $decoded['address']['city']);
    }

    /**
     * 测试嵌套对象反序列化.
     */
    public function testNestedObjectDeserialization(): void
    {
        $json = '{"name":"Tech Corp","address":{"city":"Beijing","street":"Tech Street","zipCode":"100000"}}';

        $result = $this->serializer->fromJson($json, TestCompany::class);
        $this->assertInstanceOf(TestCompany::class, $result);
        $this->assertInstanceOf(TestAddress::class, $result->getAddress());
        $this->assertEquals('Beijing', $result->getAddress()->getCity());
    }

    /**
     * 测试自定义 normalizer 注册.
     */
    public function testCustomNormalizerRegistration(): void
    {
        $customSerializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                \UnitEnum::class => new PhpEnumNormalizer(),
                TestMoney::class => new TestMoneyNormalizer(),
            ]
        );

        $price = new TestPrice('Book', new TestMoney(1999, 'CNY'));
        $json = $customSerializer->toJson($price);

        $this->assertJson($json);
        $this->assertStringContainsString('CNY 19.99', $json);

        // 反序列化
        $restored = $customSerializer->fromJson($json, TestPrice::class);
        $this->assertInstanceOf(TestPrice::class, $restored);
        $this->assertInstanceOf(TestMoney::class, $restored->getPrice());
        $this->assertEquals(1999, $restored->getPrice()->getAmount());
    }

    /**
     * 测试 JSON 编码选项.
     */
    public function testJsonEncodingOptions(): void
    {
        $data = ['name' => 'Test', 'value' => 123];

        // 默认编码
        $json1 = $this->serializer->toJson($data);
        $this->assertJson($json1);

        // 使用 JSON_PRETTY_PRINT
        $json2 = $this->serializer->toJson($data, JSON_PRETTY_PRINT);
        $this->assertJson($json2);
        $this->assertStringContainsString("\n", $json2);
    }

    /**
     * 测试异常序列化.
     */
    public function testExceptionSerialization(): void
    {
        $exception = new \RuntimeException('Test error', 500);

        $normalized = $this->serializer->normalize($exception);
        $this->assertIsArray($normalized);
        $this->assertEquals('Test error', $normalized['message']);
        $this->assertEquals(500, $normalized['code']);
    }

    /**
     * 测试空值处理.
     */
    public function testNullHandling(): void
    {
        $user = new TestUser('Test', 25, null);

        $json = $this->serializer->toJson($user);
        $this->assertJson($json);

        $decoded = json_decode($json, true);
        $this->assertNull($decoded['email']);
    }

    /**
     * 测试布尔值序列化.
     */
    public function testBooleanSerialization(): void
    {
        $data = ['active' => true, 'deleted' => false];

        $json = $this->serializer->toJson($data);
        $decoded = json_decode($json, true);

        $this->assertTrue($decoded['active']);
        $this->assertFalse($decoded['deleted']);
    }

    /**
     * 测试数字序列化.
     */
    public function testNumberSerialization(): void
    {
        $data = ['int' => 42, 'float' => 3.14];

        $json = $this->serializer->toJson($data);
        $decoded = json_decode($json, true);

        $this->assertEquals(42, $decoded['int']);
        $this->assertEquals(3.14, $decoded['float']);
    }
}

/**
 * 测试用用户类.
 */
class TestUser
{
    public function __construct(
        private readonly string $name,
        private readonly int $age,
        private readonly ?string $email = null,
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

    public function getEmail(): ?string
    {
        return $this->email;
    }
}

/**
 * 测试用事件类.
 */
class TestEvent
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

/**
 * 测试用枚举 - 有值枚举.
 */
enum TestStatus: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';
}

/**
 * 测试用枚举 - 纯枚举.
 */
enum TestPriority
{
    case LOW;
    case MEDIUM;
    case HIGH;
}

/**
 * 测试用任务类.
 */
class TestTask
{
    public function __construct(
        private readonly string $title,
        private readonly TestPriority $priority,
        private readonly TestStatus $status,
    ) {
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getPriority(): TestPriority
    {
        return $this->priority;
    }

    public function getStatus(): TestStatus
    {
        return $this->status;
    }
}

/**
 * 测试用地址类.
 */
class TestAddress
{
    public function __construct(
        private readonly string $city,
        private readonly string $street,
        private readonly string $zipCode,
    ) {
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function getStreet(): string
    {
        return $this->street;
    }

    public function getZipCode(): string
    {
        return $this->zipCode;
    }
}

/**
 * 测试用公司类.
 */
class TestCompany
{
    public function __construct(
        private readonly string $name,
        private readonly TestAddress $address,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getAddress(): TestAddress
    {
        return $this->address;
    }
}

/**
 * 测试用金额类.
 */
class TestMoney
{
    public function __construct(
        private readonly int $amount,
        private readonly string $currency,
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

/**
 * 测试用价格类.
 */
class TestPrice
{
    public function __construct(
        private readonly string $productName,
        private readonly TestMoney $price,
    ) {
    }

    public function getProductName(): string
    {
        return $this->productName;
    }

    public function getPrice(): TestMoney
    {
        return $this->price;
    }
}

/**
 * 测试用金额标准化器.
 */
class TestMoneyNormalizer implements NormalizerInterface
{
    public function normalize(mixed $object): mixed
    {
        if (!$object instanceof TestMoney) {
            return $object;
        }

        return [
            'amount' => $object->getAmount(),
            'currency' => $object->getCurrency(),
            'formatted' => $object->toString(),
        ];
    }

    public function denormalize(mixed $data, string|\kuiper\reflection\ReflectionTypeInterface $className): mixed
    {
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Expected array data');
        }

        return new TestMoney(
            (int) $data['amount'],
            (string) $data['currency']
        );
    }
}
