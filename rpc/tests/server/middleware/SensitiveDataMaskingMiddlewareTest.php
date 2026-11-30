<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\middleware\fixtures\CollectingLogger;
use kuiper\rpc\server\middleware\fixtures\RecordingHandler;
use kuiper\rpc\server\middleware\SensitiveDataMaskingMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

class SensitiveDataMaskingMiddlewareTest extends TestCase
{
    public function testSensitiveFieldsAreMaskedInLog(): void
    {
        $logger = new CollectingLogger();
        $middleware = new SensitiveDataMaskingMiddleware();
        $middleware->setLogger($logger);

        $request = $this->createRequest([
            'name' => 'kuiper',
            'password' => 'super-secret',
            'profile' => [
                'apiKey' => 'ak-123',
                'city' => 'Hangzhou',
            ],
        ]);

        $middleware->process($request, new RecordingHandler());

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $this->assertSame('UserService', $record['context']['service']);
        $this->assertSame('getUser', $record['context']['method']);

        $params = $record['context']['params'];
        $this->assertIsArray($params);
        $this->assertSame('kuiper', $params['name']);
        $this->assertSame('***', $params['password']);

        $profile = $params['profile'];
        $this->assertIsArray($profile);
        $this->assertSame('***', $profile['apiKey']);
        $this->assertSame('Hangzhou', $profile['city']);
    }

    public function testOriginalRequestIsPassedDownstream(): void
    {
        $middleware = new SensitiveDataMaskingMiddleware();
        $request = $this->createRequest(['password' => 'super-secret']);
        $handler = new RecordingHandler();

        $middleware->process($request, $handler);

        $this->assertNotNull($handler->request);
        $this->assertSame(
            ['password' => 'super-secret'],
            $handler->request->getRpcMethod()->getArguments()
        );
    }

    public function testCustomMaskValueIsUsed(): void
    {
        $logger = new CollectingLogger();
        $middleware = new SensitiveDataMaskingMiddleware(['password'], '###');
        $middleware->setLogger($logger);

        $middleware->process($this->createRequest(['password' => 'secret', 'token' => 't-1']), new RecordingHandler());

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $params = $record['context']['params'];
        $this->assertIsArray($params);
        $this->assertSame('###', $params['password']);
        $this->assertSame('t-1', $params['token']);
    }

    public function testWorksWithoutLogger(): void
    {
        $middleware = new SensitiveDataMaskingMiddleware();

        $response = $middleware->process($this->createRequest(['password' => 'secret']), new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());
    }

    /**
     * @param array<mixed> $arguments
     */
    private function createRequest(array $arguments = []): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', $arguments);

        return new RpcRequest($rpcMethod);
    }
}
