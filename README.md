# Kuiper Framework

[![CI](https://github.com/kuiper-framework/kuiper/actions/workflows/test.yml/badge.svg)](https://github.com/kuiper-framework/kuiper/actions/workflows/test.yml)
[![Documentation](https://img.shields.io/badge/docs-kuiper--framework.github.io-blue)](https://kuiper-framework.github.io/)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.2-8892BF)](composer.json)

A modern PHP microservices framework with Spring Boot-style developer experience:
PHP 8 attributes instead of annotations, PSR standards throughout, and
zero-boilerplate auto-wiring.

## Features

- **Dependency injection** — PHP-DI container, `#[Component]` / `#[Bean]` / `#[Service]` attributes, conditional beans
- **Web** — Slim 4 under the hood, attribute routing (`#[GetMapping]`, `#[PostMapping]`, …), PSR-15 middleware, PHP or Twig views
- **RPC** — declarative client & server, JSON-RPC 2.0 and TARS codecs, HTTP/TCP/Swoole transporters, service discovery, connection pooling
- **Caching** — PSR-6 / PSR-16 with multi-level cache (memory → file → Redis)
- **Logging** — PSR-3 on Monolog, with Swoole coroutine support
- **Observability** — OpenTelemetry metrics & traces, with request-lifecycle events that flush spans in long-running processes
- **Resilience** — circuit breaker (failure rate over a sliding window) and retry (exponential backoff with jitter)
- **Serialization & reflection** — Symfony Serializer, DocBlock type parsing
- **Swoole integration** — HTTP server, coroutine connection pools, shared-memory counters

## Repository Layout

This repository is a monorepo: every component is an independently installable
package (`kuiper/cache`, `kuiper/rpc`, …) that is split out to its own
`kuiper-framework/<component>` repository. Sources live under `<component>/src/`,
tests under `<component>/tests/`, and the documentation under `docs/`.

```text
kuiper-framework/kuiper/
├── cache/src/          di/src/          logger/src/       rpc/src/
├── console/src/        event/src/       otel/src/        runtime/src/
├── db/src/             helper/src/      reflection/src/  serializer/src/
├── http-client/src/    resilience/src/  swoole/src/      web/src/
└── docs/               # VitePress 站点（单一来源）
```

Documentation lives in `docs/` next to the code: edit it here, push `v0.9`, and
the `Deploy Docs` workflow publishes it to
https://kuiper-framework.github.io/.

## Requirements

- PHP **8.2** or newer
- A PSR-7 implementation (`nyholm/psr7` or `slim/psr7`) for the web and OTel components
- Optional extensions and packages per component (see below)

## Installation

Kuiper is a monorepo: every component ships as its own Composer package
(`kuiper/runtime`, `kuiper/web`, `kuiper/rpc`, `kuiper/cache`, …). Install only what you need:

```bash
composer require kuiper/runtime kuiper/web nyholm/psr7   # minimal web app
composer require kuiper/rpc                              # RPC client & server
composer require kuiper/cache kuiper/db kuiper/otel      # add-ons as needed
```

Each package pulls the third-party dependencies it always needs — `kuiper/web` brings
`slim/slim`, `kuiper/logger` brings `monolog/monolog`, `kuiper/serializer` brings
`cuyz/valinor`, `kuiper/console` brings `symfony/console`, `kuiper/otel` brings the
OpenTelemetry SDK. A few dependencies stay optional and enable extra features:

```bash
composer require guzzlehttp/guzzle   # HTTP transport for kuiper/http-client & RPC client
composer require twig/twig           # Twig views for kuiper/web
composer require nyholm/psr7         # a PSR-7 implementation (web / OTel)
```

`ext-swoole` is required for `SERVER_MODE=swoole` and for Swoole coroutine
connection pools.

## Quick Start

A minimal application needs four things: the runtime entry point, a container
config, and your own code.

**1. `composer.json`**

```json
{
    "require": {
        "php": "^8.2",
        "kuiper/runtime": "^0.9",
        "kuiper/web": "^0.9",
        "nyholm/psr7": "^1"
    },
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    },
    "extra": {
        "runtime": {
            "class": "kuiper\\runtime\\Runtime"
        }
    }
}
```

**2. `public/index.php`**

```php
<?php

declare(strict_types=1);

use kuiper\runtime\MappedRequestHandler;
use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (ContainerInterface $container): MappedRequestHandler {
    return $container->get(MappedRequestHandler::class);
};
```

**3. `src/container.php`** — component scanning picks up your classes:

```php
<?php

declare(strict_types=1);

return [
    'component_scan' => [
        'App\\',
    ],
];
```

**4. `src/Controller/HelloController.php`**

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use kuiper\web\controller\ControllerTrait;
use Psr\Http\Message\ResponseInterface;

#[Controller]
class HelloController extends AbstractController
{
    use ControllerTrait;

    #[GetMapping('/hello')]
    public function hello(): ResponseInterface
    {
        return $this->json(['message' => 'Hello, Kuiper!']);
    }
}
```

Run it:

```bash
php -S 127.0.0.1:8000 -t public vendor/autoload_runtime.php
curl http://127.0.0.1:8000/hello
```

### Calling a remote service

Client interfaces are declared with an attribute; the container generates the
proxy and resolves the address from configuration or the environment.

```php
<?php

declare(strict_types=1);

namespace App\Rpc;

use kuiper\rpc\attribute\RpcClient;

#[RpcClient(service: 'HelloService', ns: 'demo')]
interface HelloService
{
    public function greet(string $name): string;
}
```

```php
final class Greeter
{
    public function __construct(private readonly HelloService $helloService)
    {
    }

    public function greet(string $name): string
    {
        return $this->helloService->greet($name);
    }
}
```

Address resolution order (later wins): `application.rpc.default` →
`application.rpc.services[]` → `#[RpcClient(endpoint: …)]` → environment
variable `RPC_{NS}_{SERVICE}__{KEY}`.

```yaml
application:
  rpc:
    default:
      serialization: tars
      timeout: 10.0            # seconds — always set it in production
      connect_timeout: 2.0
      middlewares:
        - kuiper\rpc\client\middleware\AccessLog
        - kuiper\resilience\middleware\CircuitBreaker
        - kuiper\resilience\middleware\Retry
```

## Runtime Modes

The same application runs on three runtimes; the request-lifecycle events and
their semantics are identical across all of them.

| Mode | How to run | Notes |
|---|---|---|
| Built-in server / FPM | `php -S 127.0.0.1:8000 -t public vendor/autoload_runtime.php` | one request per PHP process in FPM |
| Swoole | `SERVER_MODE=swoole php public/index.php` | `SWOOLE_PORT` (default `8080`), multi-worker, coroutines optional |
| FrankenPHP | `SERVER_MODE=frankenphp php public/index.php` | worker mode, Caddy serves static assets |

Under the hood: `kuiper\runtime\Psr15Runner`, `kuiper\runtime\SwooleHttpRunner`
and `kuiper\runtime\FrankenPhpWorkerRunner`.

## Modules

| Module | What it gives you |
|---|---|
| [DI](/modules/di/) | PHP-DI container, attributes, conditional beans, configuration classes |
| [Web](/modules/web/) | Slim 4, attribute routing, middleware, views, error handling |
| [RPC](/modules/rpc/) | Client & server, codecs, transporters, service discovery, connection pool |
| [Cache](/modules/cache/) | PSR-6/PSR-16, multi-level cache, Redis/file/array drivers |
| [Logger](/modules/logger/) | PSR-3 logging, Monolog, Swoole coroutine support |
| [OTel](/modules/otel/) | OpenTelemetry metrics & traces, request-lifecycle events |
| [Resilience](/modules/resilience/) | Circuit breaker & retry with sliding-window evaluation |
| [Serializer](/modules/serializer/) | Symfony Serializer integration, DTO normalization |
| [Reflection](/modules/reflection/) | DocBlock type parsing, runtime type resolution |
| [Swoole](/modules/swoole/) | HTTP server, coroutine pools, shared-memory counters |

## Configuration

Configuration lives under `application.*` in `src/config.php` and can be
overridden per environment with `.env` files or environment variables.

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'name' => 'my-app',
        'web' => [
            'view' => ['engine' => 'php'],
        ],
        'logging' => [
            'path' => dirname(__DIR__).'/logs',
        ],
    ],
];
```

Configuration classes (`#[Configuration]`) register beans; they are discovered
through each package's `extra.kuiper.configuration` manifest, so most projects
never list them by hand.

## Documentation

The full documentation lives at **[kuiper-framework.github.io](https://kuiper-framework.github.io/)**.
Current documentation covers **v0.9.4** (stable, released 2026-12-04);
v0.10 is in development:

- [Getting started](https://kuiper-framework.github.io/guide/getting-started)
- [Migration from v0.8](https://kuiper-framework.github.io/guide/migration-v0.9)
- [RPC client best practices](https://kuiper-framework.github.io/modules/rpc/best-practices)

Documentation for **v0.8 and earlier** is archived in the
[old repository](https://github.com/wenbinye/kuiper/tree/v0.8/docs)
(read-only); the former kuiper.wiki site is offline.

To work on the docs locally:

```bash
composer docs:dev     # cd docs && npm run dev
```

The site is built with VitePress (`docs/`), and the API reference is
generated with `composer docs:api`.

## Contributing

See [CONTRIBUTING.md](docs/CONTRIBUTING.md) for the full development guide —
local environment, `just` commands, branching convention, split-repo & release
flow, testing conventions, and AI worker collaboration rules.

```bash
composer install
composer test        # PHPStan level 9 + PHPUnit
composer lint        # PHPStan level 9
composer fix         # PHP-CS-Fixer (apply)
composer test:unit   # unit test suite only
composer test:integration
```

Pull requests are welcome. Please keep changes focused, add tests for new
behaviour, and update the matching page under `docs/modules/` — the
documentation is versioned with the code.

## License

Released under the [MIT License](LICENSE).
