<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client;

use kuiper\rpc\client\RpcRequestFactory;
use kuiper\rpc\message\RpcRequest;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

class RpcRequestFactoryTest extends TestCase
{
    public function testNestedDtoInArrayArgumentIsNormalized(): void
    {
        // 原实现对 array 参数原样返回，数组内嵌的 DTO json_encode 后
        // 变成带 \0ClassName\0 前缀私有属性的脏 JSON（私有属性全部丢失）
        $factory = new RpcRequestFactory(new Serializer());
        $proxy = new class implements ArrayPayloadService {
            public function save(array $payload): void
            {
            }
        };

        /** @var RpcRequest $request */
        $request = $factory->createRequest($proxy, 'save', [
            'payload' => ['city' => new CityDto('hangzhou')],
        ]);

        $arguments = $request->getRpcMethod()->getArguments();
        $this->assertSame(['city' => ['city' => 'hangzhou']], $arguments['payload']);
        // 编码后的 JSON 不含 \0 前缀的脏数据
        $json = json_encode($arguments, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString("\0", $json);
    }

    public function testScalarAndObjectArgumentsUnchanged(): void
    {
        $factory = new RpcRequestFactory(new Serializer());
        $proxy = new class implements ArrayPayloadService {
            public function save(array $payload): void
            {
            }
        };

        /** @var RpcRequest $request */
        $request = $factory->createRequest($proxy, 'save', [
            'id' => 42,
            'name' => 'demo',
            'city' => new CityDto('hangzhou'),
        ]);

        $arguments = $request->getRpcMethod()->getArguments();
        $this->assertSame(42, $arguments['id']);
        $this->assertSame('demo', $arguments['name']);
        $this->assertSame(['city' => 'hangzhou'], $arguments['city']);
    }
}

interface ArrayPayloadService
{
    /**
     * @param array<mixed> $payload
     */
    public function save(array $payload): void;
}

class CityDto
{
    public function __construct(private readonly string $city)
    {
    }

    public function getCity(): string
    {
        return $this->city;
    }
}
