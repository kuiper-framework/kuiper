<?php

/*
 * Verification for option A: the application container is built inside the
 * coroutine context in SwooleServer::start() BEFORE the workers are forked.
 *
 * Sequence (mimics SwooleServer::start()):
 * 1. master: Co\run builds the container; a boot call creates a pooled Guzzle
 *    connection (curl handles cached)
 * 2. master: resetAll() drops that connection before the run() loop ends
 * 3. master: (run() exits) — create and start the real server, workers are
 *    forked inheriting the built container with empty pools
 * 4. worker (WORKER_START): no rebuild, no reset
 * 5. worker (REQUEST): live traffic takes a fresh connection and must succeed
 */

require __DIR__.'/../../vendor/autoload.php';

use GuzzleHttp\Client;
use kuiper\swoole\constants\Event;
use kuiper\swoole\constants\ServerType;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\PoolFactory;
use kuiper\swoole\ServerPort;

Coroutine::enable();

$port = new ServerPort('127.0.0.1', 8102, ServerType::HTTP);

// ---- step 1+2: build container in coroutine context, then reset pools ----
Co\run(function () {
    $poolFactory = new PoolFactory(true);
    $GLOBALS['poolFactory'] = $poolFactory;
    $pool = $poolFactory->create('http', static function (): Client {
        return new Client(['timeout' => 10]);
    });

    $client = $pool->take();
    try {
        $r = $client->get('https://ipinfo.io/ip');
        echo 'boot call ok: '.trim((string) $r->getBody()).PHP_EOL;
    } catch (Throwable $e) {
        echo 'boot call ERR: '.get_class($e).': '.$e->getMessage().PHP_EOL;
    } finally {
        $pool->release($client);
    }

    $poolFactory->resetAll();
    echo 'pools reset'.PHP_EOL;
});

// ---- step 3: start the server after the run() loop exits ----
$s = new Swoole\Http\Server($port->getHost(), $port->getPort(), SWOOLE_PROCESS, $port->getSockType());
$s->set(['worker_num' => 1]);

$s->on(Event::WORKER_START->value, static function (): void {
    echo '[worker] inherits the built container, no rebuild'.PHP_EOL;
});

$s->on(Event::REQUEST->value, static function (Swoole\Http\Request $req, Swoole\Http\Response $resp): void {
    try {
        $pool = $GLOBALS['poolFactory']->create('http', static function (): Client {
            return new Client(['timeout' => 10]);
        });
        $client = $pool->take();
        try {
            $r = $client->get('https://ipinfo.io/ip');
            $resp->end((string) $r->getBody());
        } finally {
            $pool->release($client);
        }
    } catch (Throwable $e) {
        $resp->end(get_class($e).': '.$e->getMessage());
    }
});

$s->start();
