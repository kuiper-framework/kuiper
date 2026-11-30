<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\client\RpcRequestFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\exception\RpcResponseException;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * TARS 客户端完整调用链（仅传输层用 mock 替代）：
 * 代理 → RpcExecutorFactory → TarsHttpJsonRpcCodec → RpcExecutor 反序列化 → 代理回填 out 参数.
 */
class TarsClientIntegrationTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $sentRequests = [];

    public function testBareObjectResultIsDenormalized(): void
    {
        $client = $this->createClient([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'longitude' => 116.4,
                'latitude' => 39.9,
                'country' => '中国',
                'province' => '北京',
                'city' => '北京',
                'district' => '朝阳区',
                'districtCode' => '110105',
            ],
        ]);

        $info = $client->query('114.114.114.114');

        $this->assertInstanceOf(TarsIpInfo::class, $info);
        $this->assertSame(116.4, $info->longitude);
        $this->assertSame(39.9, $info->latitude);
        $this->assertSame('中国', $info->country);
        $this->assertSame('朝阳区', $info->district);
        $this->assertSame('110105', $info->districtCode);
    }

    public function testRequestUsesPositionalParams(): void
    {
        $client = $this->createClient(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['a', 'b']]);

        $client->tags('114.114.114.114');

        $body = $this->sentRequests[0]['body'];
        $this->assertSame('IpObj.tags', $body['method']);
        $this->assertSame(['114.114.114.114'], $body['params']);
        $this->assertSame('2.0', $body['jsonrpc']);
        $this->assertSame('/rpc', $this->sentRequests[0]['path']);
        $this->assertSame('127.0.0.1:18081', $this->sentRequests[0]['authority']);
    }

    public function testOutParamsAreExcludedFromRequest(): void
    {
        $client = $this->createClient([
            '@extended' => '1.0',
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [true, 'ok', 3],
        ]);

        $errorMsg = null;
        $count = null;
        $client->multi(7, $errorMsg, $count);

        // 引用参数是输出，不出现在请求里
        $this->assertSame([7], $this->sentRequests[0]['body']['params']);
        // 客户端请求与 v0.8 客户端一致：总是带 @extended，id 是整数
        $this->assertSame('1.0', $this->sentRequests[0]['body']['@extended']);
        $this->assertIsInt($this->sentRequests[0]['body']['id']);
    }

    public function testNamedOutParamsAreBackfilledByDeclarationOrder(): void
    {
        // 报文里的键顺序与参数声明顺序相反，仍应按参数名回填
        $client = $this->createClient([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['count' => 3, 'errorMsg' => 'ok', '' => true],
        ]);

        $errorMsg = null;
        $count = null;
        $result = $client->multi(7, $errorMsg, $count);

        $this->assertTrue($result);
        $this->assertSame('ok', $errorMsg);
        $this->assertSame(3, $count);
    }

    public function testMissingOutParamInResponseIsNull(): void
    {
        $client = $this->createClient([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['' => true, 'errorMsg' => 'ok'],
        ]);

        $errorMsg = null;
        $count = null;
        $result = $client->multi(7, $errorMsg, $count);

        $this->assertTrue($result);
        $this->assertSame('ok', $errorMsg);
        $this->assertNull($count);
    }

    public function testPositionalOutParamsAreBackfilled(): void
    {
        $client = $this->createClient([
            '@extended' => '1.0',
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [true, 'ok', 3],
        ]);

        $errorMsg = null;
        $count = null;
        $result = $client->multi(7, $errorMsg, $count);

        $this->assertTrue($result);
        $this->assertSame('ok', $errorMsg);
        $this->assertSame(3, $count);
    }

    public function testArrayReturnValueIsNotTreatedAsMultipleResults(): void
    {
        $client = $this->createClient(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['a', 'b']]);

        // 方法本身返回数组、且没有 out 参数：整个数组是返回值
        $this->assertSame(['a', 'b'], $client->tags('114.114.114.114'));
    }

    public function testNullResultForNullableReturn(): void
    {
        $client = $this->createClient(['jsonrpc' => '2.0', 'id' => 1, 'result' => null]);

        $this->assertNull($client->find('not-an-ip'));
    }

    public function testVoidMethod(): void
    {
        $client = $this->createClient(['jsonrpc' => '2.0', 'id' => 1, 'result' => null]);

        $this->assertNull($client->touch('114.114.114.114'));
    }

    public function testBusinessErrorCodeIsRaisedToCaller(): void
    {
        $client = $this->createClient([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => ['code' => 1011401, 'message' => 'IP地址不合法'],
        ]);

        try {
            $client->query('bad ip');
            $this->fail('expected RpcResponseException');
        } catch (RpcResponseException $e) {
            $this->assertSame(1011401, $e->getRpcCode());
            $this->assertSame('IP地址不合法', $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $responseBody
     */
    private function createClient(array $responseBody): TarsIpClient
    {
        $this->sentRequests = [];
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('send')->willReturnCallback(function (RequestInterface $request) use ($responseBody): Response {
            $this->sentRequests[] = [
                'path' => $request->getUri()->getPath(),
                'authority' => $request->getUri()->getAuthority(),
                'body' => json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR),
            ];

            return new Response(200, ['Content-Type' => 'application/json'], json_encode($responseBody, JSON_THROW_ON_ERROR));
        });

        $handler = new DefaultRpcRequestHandler(new GuzzleHttpTransporter($httpClient), new CodecRegistry([new TarsHttpJsonRpcCodec()]));
        $serializer = new Serializer();
        // 请求带上 endpoint：codec 据此生成请求 URL（host、port、path）
        $requestFactory = new RpcRequestFactory($serializer, Endpoint::fromString('http://127.0.0.1:18081/rpc'));
        $executorFactory = new RpcExecutorFactory($handler, [], $requestFactory, $serializer, null);

        $generated = (new ProxyGenerator())->generate(TarsIpClient::class);
        $generated->eval();
        $proxyClass = $generated->getClassName();

        return new $proxyClass($executorFactory);
    }
}

/**
 * 与 ip-server 的 IpServant 相同的形态：tars-generator 生成、无注解的 DTO.
 */
final class TarsIpInfo
{
    public float $longitude = 0;

    public float $latitude = 0;

    public string $country = '';

    public string $province = '';

    public string $city = '';

    public string $district = '';

    public string $districtCode = '';
}

#[RpcClient(service: 'IpObj', serialization: 'tars')]
interface TarsIpClient
{
    public function query(string $ip): TarsIpInfo;

    public function find(string $ip): ?TarsIpInfo;

    public function tags(string $ip): array;

    public function touch(string $ip): void;

    public function multi(int $id, ?string &$errorMsg, ?int &$count): bool;
}
