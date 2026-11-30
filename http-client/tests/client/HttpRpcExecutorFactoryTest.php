<?php

declare(strict_types=1);

namespace kuiper\http\client\tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\HttpHeader;
use kuiper\http\client\attribute\PostMapping;
use kuiper\http\client\HttpClientException;
use kuiper\http\client\HttpProxyClientFactory;
use kuiper\http\client\request\File;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

class HttpRpcExecutorFactoryTest extends TestCase
{
    public function testMultipartRequestGetsBoundaryInContentType(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], 'ok')]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $file = tempnam(sys_get_temp_dir(), 'kuiper-upload');
        file_put_contents($file, 'file-content');

        $factory = new HttpProxyClientFactory(
            new Client(['handler' => $stack]),
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );
        $client = $factory->create(MultipartDemoClient::class);
        $client->upload(new File($file, 'demo.txt'));

        $request = $history[0]['request'];
        $contentType = $request->getHeaderLine('Content-Type');
        @unlink($file);

        $this->assertStringContainsString('multipart/form-data', $contentType);
        $this->assertStringContainsString('boundary=', $contentType);
        $this->assertStringContainsString('file-content', (string) $request->getBody());
    }

    public function testArrayReturnTypeIsDecodedEvenWithoutJsonContentType(): void
    {
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/plain'], '{"id":1}')]);
        $factory = new HttpProxyClientFactory(
            new Client(['handler' => HandlerStack::create($mock)]),
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );
        $client = $factory->create(PlainContentDemoClient::class);

        $result = $client->fetch();

        $this->assertSame(['id' => 1], $result);
    }

    public function testServerErrorIsWrappedIntoHttpClientException(): void
    {
        $mock = new MockHandler([new Response(500, [], 'server error')]);
        $factory = new HttpProxyClientFactory(
            new Client(['handler' => HandlerStack::create($mock)]),
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );
        $client = $factory->create(PlainContentDemoClient::class);

        try {
            $client->fetch();
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertInstanceOf(ServerException::class, $e->getPrevious());
        }
    }
}

#[HttpClient(url: 'https://api.test')]
#[HttpHeader('Content-Type', 'multipart/form-data')]
interface MultipartDemoClient
{
    #[PostMapping('/upload')]
    public function upload(File $file): string;
}

#[HttpClient(url: 'https://api.test')]
interface PlainContentDemoClient
{
    #[PostMapping('/fetch')]
    public function fetch(): array;
}
