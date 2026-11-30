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

namespace kuiper\rpc\transporter;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

class GuzzleHttpTransporter implements TransporterInterface
{
    public function __construct(private readonly ClientInterface $httpClient)
    {
    }

    public function close(): void
    {
    }

    public function sendDirect(mixed $connection, TransportRequestInterface $request): TransportResponseInterface
    {
        return $this->send($request);
    }

    public function send(TransportRequestInterface $request): TransportResponseInterface
    {
        if (!$request instanceof HttpTransportRequest) {
            throw new \InvalidArgumentException('GuzzleHttpTransporter requires HttpTransportRequest');
        }

        $headers = [];
        foreach ($request->getHeaders() as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            $headers[$name] = is_array($value)
                ? array_values(array_filter($value, 'is_string'))
                : (is_string($value) ? $value : '');
        }
        unset($headers['Host']);

        $guzzleRequest = new \GuzzleHttp\Psr7\Request(
            $request->getMethod(),
            $request->getUri(),
            $headers,
            $request->getContent()
        );

        try {
            $response = $this->httpClient->send($guzzleRequest);

            return new HttpTransportResponse(
                $response->getStatusCode(),
                (string) $response->getBody(),
                $response->getHeaders()
            );
        } catch (ConnectException $e) {
            throw new ConnectionException($this, 'Connection failed: '.$e->getMessage(), 0, $e);
        } catch (RequestException $e) {
            throw new \kuiper\rpc\exception\RequestException($this, $e->getMessage(), $e->getCode(), $e);
        }
    }
}
