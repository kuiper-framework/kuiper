<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\ErrorDataEncoderInterface;
use kuiper\rpc\codec\JsonErrorDataEncoder;
use kuiper\rpc\codec\PhpSerializeErrorDataEncoder;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 双栈兼容（TODO #55）：error.data 编码格式 × 错误路径 HTTP 状态码.
 *
 * 默认行为必须与 0.9 现状一致（base64(json)、HTTP 200）；两个兼容开关
 * 分别恢复 v0.8 的 base64(php-serialize) 与 500 语义。
 */
class TarsErrorCompatibilityTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $this->request = new RpcRequest(
            new RpcMethod('Demo', new ServiceLocatorImpl('Demo', '', '1.0'), 'query', []),
            [],
            Endpoint::fromString('http://127.0.0.1:8080/rpc')
        );
    }

    /**
     * @return array<string, array{0: ErrorDataEncoderInterface|null, 1: int, 2: int}>
     */
    public static function compatibilityMatrix(): array
    {
        return [
            'default json + 200' => [null, TarsHttpJsonRpcCodec::ERROR_STATUS_OK, 200],
            'json + 500' => [new JsonErrorDataEncoder(), TarsHttpJsonRpcCodec::ERROR_STATUS_SERVER_ERROR, 500],
            'php-serialize + 200' => [new PhpSerializeErrorDataEncoder(), TarsHttpJsonRpcCodec::ERROR_STATUS_OK, 200],
            'php-serialize + 500' => [new PhpSerializeErrorDataEncoder(), 500, 500],
        ];
    }

    #[DataProvider('compatibilityMatrix')]
    public function testErrorResponseHonoursConfiguredEncodingAndStatus(
        ?ErrorDataEncoderInterface $encoder,
        int $configuredStatus,
        int $expectedStatus,
    ): void {
        $codec = new TarsHttpJsonRpcCodec($encoder, $configuredStatus);
        $transport = $codec->encodeResponse(new RpcResponse($this->request, [], new \RuntimeException('biz', 1011400)));

        if (!$transport instanceof HttpTransportResponse) {
            $this->fail('expected HttpTransportResponse');
        }
        $this->assertSame($expectedStatus, $transport->getStatusCode());

        $content = json_decode((string) $transport->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1011400, $content['error']['code']);
        $this->assertSame('biz', $content['error']['message']);

        if ($encoder instanceof PhpSerializeErrorDataEncoder) {
            $decoded = unserialize(base64_decode((string) $content['error']['data'], true), ['allowed_classes' => false]);
            $this->assertIsArray($decoded);
            $this->assertSame(\RuntimeException::class, $decoded['class']);
        } else {
            $decoded = json_decode(base64_decode((string) $content['error']['data'], true), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertSame(\RuntimeException::class, $decoded['class']);
        }
    }

    public function testSuccessResponseStatusStaysTwoHundredInV08Mode(): void
    {
        $codec = new TarsHttpJsonRpcCodec(new PhpSerializeErrorDataEncoder(), 500);

        $transport = $codec->encodeResponse(new RpcResponse($this->request, [true]));

        if (!$transport instanceof HttpTransportResponse) {
            $this->fail('expected HttpTransportResponse');
        }
        $this->assertSame(200, $transport->getStatusCode());
    }

    public function testPhpSerializeDataCanBeRebuiltByV08Client(): void
    {
        $codec = new TarsHttpJsonRpcCodec(new PhpSerializeErrorDataEncoder());
        $transport = $codec->encodeResponse(
            new RpcResponse($this->request, [], new \RuntimeException('invalid ip', 1011401))
        );
        $content = json_decode((string) $transport->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // 复刻 v0.8 ExceptionNormalizer::denormalize 的数组分支：unserialize 后
        // 按 class/message/code 用反射构造原始异常
        $rebuilt = self::denormalizeLikeV08((string) $content['error']['data']);

        $this->assertInstanceOf(\RuntimeException::class, $rebuilt);
        $this->assertSame('invalid ip', $rebuilt->getMessage());
        $this->assertSame(1011401, $rebuilt->getCode());
    }

    public function testJsonDataIsNotDecodableAsV08Payload(): void
    {
        // 现状：0.9 的 base64(json) 在 v0.8 客户端 unserialize 失败，
        // 降级为按 error.code/message 抛 ServerException（码与消息不变）
        $codec = new TarsHttpJsonRpcCodec();
        $transport = $codec->encodeResponse(
            new RpcResponse($this->request, [], new \RuntimeException('invalid ip', 1011401))
        );
        $content = json_decode((string) $transport->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $serialized = base64_decode((string) $content['error']['data'], true);
        $this->assertIsString($serialized);
        $this->assertFalse(@unserialize($serialized, ['allowed_classes' => false]));
    }

    public function testEncodeExceptionIsOverridableInSubclass(): void
    {
        $codec = new class extends TarsHttpJsonRpcCodec {
            protected function encodeException(\Throwable $error): string
            {
                return 'custom:'.$error->getMessage();
            }
        };

        $transport = $codec->encodeResponse(new RpcResponse($this->request, [], new \RuntimeException('boom')));
        $content = json_decode((string) $transport->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('custom:boom', $content['error']['data']);
    }

    /**
     * 复刻 v0.8 ExceptionNormalizer::denormalize 中「数组 → 原始异常」的分支.
     */
    private static function denormalizeLikeV08(string $data): \Throwable
    {
        $serialized = base64_decode($data, true);
        self::assertIsString($serialized);
        $exception = unserialize($serialized, ['allowed_classes' => true]);
        self::assertIsArray($exception);
        self::assertArrayHasKey('class', $exception);
        self::assertArrayHasKey('message', $exception);
        self::assertArrayHasKey('code', $exception);
        $class = new \ReflectionClass((string) $exception['class']);
        $constructor = $class->getConstructor();
        self::assertNotNull($constructor);
        $paramNames = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $constructor->getParameters());
        self::assertContains('message', $paramNames);
        self::assertContains('code', $paramNames);

        $instance = $class->newInstance((string) $exception['message'], (int) $exception['code']);
        self::assertInstanceOf(\Throwable::class, $instance);

        return $instance;
    }
}
