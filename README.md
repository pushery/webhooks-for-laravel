<p align="center">
  <a href="https://github.com/pushery/webhooks-for-laravel">
    <img src="https://raw.githubusercontent.com/pushery/webhooks-for-laravel/main/art/header.png" alt="Webhooks for Laravel" width="100%">
  </a>
</p>

# Webhooks for Laravel

[![Latest Version](https://img.shields.io/packagist/v/pushery/webhooks-for-laravel.svg)](https://packagist.org/packages/pushery/webhooks-for-laravel)
[![PHP Version](https://img.shields.io/packagist/dependency-v/pushery/webhooks-for-laravel/php.svg)](https://packagist.org/packages/pushery/webhooks-for-laravel)
[![Laravel Versions](https://badge.laravel.cloud/badge/pushery/webhooks-for-laravel?style=flat)](https://packagist.org/packages/pushery/webhooks-for-laravel)
[![License](https://img.shields.io/packagist/l/pushery/webhooks-for-laravel.svg)](LICENSE)

[![Tests: Pest 5](https://img.shields.io/badge/tests-Pest%205-8BC34A.svg)](https://pestphp.com)
![Coverage: 100%](https://img.shields.io/badge/coverage-100%25-brightgreen.svg)
![Type coverage: 100%](https://img.shields.io/badge/types-100%25-brightgreen.svg)
[![PHPStan: level 10](https://img.shields.io/badge/PHPStan-10-blue.svg)](https://phpstan.org)
[![Code style: Pint](https://img.shields.io/badge/code%20style-pint-orange.svg)](https://laravel.com/docs/pint)
![Tested on: PostgreSQL + MySQL](https://img.shields.io/badge/tested%20on-PostgreSQL%20%2B%20MySQL-336791.svg)

A webhooks toolkit for Laravel, gated by config. It **sends** signed
outbound webhooks, **receives** and verifies inbound ones, gives your customers a
**self-service** portal to manage their own endpoints, and puts an **observability**
dashboard over the whole delivery log — and you switch on only the layers you need.
Signatures are [Standard Webhooks](https://www.standardwebhooks.com) by default, so a
Standard Webhooks library in any language verifies every delivery with the endpoint's
secret. The engine is entirely in-house — no third-party webhook-engine
dependency — and its storage runs on **PostgreSQL or MySQL 8.4+** (or on no database
at all, if you only send).

```bash
composer require pushery/webhooks-for-laravel
```

Send a signed, queued, retrying webhook:

```php
use Pushery\Webhooks\Server\PendingWebhook;

PendingWebhook::create()
    ->url('https://example.com/webhooks')
    ->payload(['invoice_id' => 'in_123', 'amount' => 4200])
    ->useSecret('whsec_your_endpoint_secret')
    ->dispatch();
```

Everything ships under the `Pushery\Webhooks\` namespace.

## Documentation

**Full documentation lives at [docs.pushery.com/webhooks-for-laravel](https://docs.pushery.com/webhooks-for-laravel/).**

- [Installation](https://docs.pushery.com/webhooks-for-laravel/installation) — requirements, the per-layer publish tags, and the packages the UI needs
- [Quickstart](https://docs.pushery.com/webhooks-for-laravel/quickstart) — send a signed webhook, receive and verify one, or run send-only with no database
- [Choosing your database](https://docs.pushery.com/webhooks-for-laravel/choosing-your-database) — the three topologies, and what PostgreSQL buys over MySQL
- [The layers](https://docs.pushery.com/webhooks-for-laravel/layers) — sending, receiving, subscriptions and fan-out, the portal, the dashboard, the operator console
- [Signatures and interop](https://docs.pushery.com/webhooks-for-laravel/signatures-and-interop) — the wire format, every shipped scheme, and the published known-answer vectors
- [Configuration reference](https://docs.pushery.com/webhooks-for-laravel/reference/configuration) — every section, gate and default

## What you get

- **Sending** — an immutable, fluent `PendingWebhook` builder: signed and queued,
  exponential backoff with full jitter, `Retry-After` honored off the retry budget, a time
  to keep trying instead of a number of tries, ordered delivery per key, per-call
  timeouts, mutual TLS, secret rotation and Horizon tags. A delivery that names nothing to
  sign it with and no `doNotSign()` is reported, or refused where the configuration says so.
- **Receiving** — verify, throttle, de-duplicate, store and dispatch, with the exact
  received bytes preserved. Adapters ship for Standard Webhooks, Stripe, GitHub and
  plain HMAC, plus a seam for providers that authenticate without a signature at all.
  A middleware of yours tells a receiving route and the config it receives for with
  `ReceivingRoutes::isReceiving()` and `ReceivingRoutes::configNameOf()`.
- **Subscriptions and fan-out** — register endpoints per event type, fan an event out
  to every matching subscription, with an optional event catalog, JSON Schema payload
  validation and prefix wildcards.
- **A self-service portal** — real, full-page screens where a customer manages its own
  endpoints, rotates its signing secret and inspects endpoint health. Options you declare on
  an endpoint, such as whether it receives imported events, appear in its form as toggles.
- **Events for an audit log** — registering, changing, disabling, enabling and deleting an
  endpoint, changing the payload version or transform its deliveries are shaped by, changing
  an option you declare on it, and rotating or revealing its signing secret, each fire an event
  that names the actor: `WebhookEndpointRegistered`, `WebhookEndpointUpdated`,
  `WebhookEndpointPayloadUpdated`, `WebhookEndpointOptionsUpdated`, `WebhookEndpointDisabled`,
  `WebhookEndpointEnabled`, `WebhookEndpointDeleted`, `WebhookSecretRotated` and
  `WebhookSecretRevealed`.
- **An observability dashboard** — KPI cards, latency percentiles, a server-rendered
  activity chart, a filterable delivery table with one-click redelivery, and an
  optional JSON metrics endpoint.
- **Reliability** — a circuit breaker that auto-disables a dead endpoint, traffic-shaping
  rate limits, and retention that drops a partition on PostgreSQL and runs a chunked,
  indexed delete on MySQL.
- **Security by default** — every outbound URL is SSRF-vetted and the connection pinned
  to the validated IP, secrets are encrypted at rest, and sensitive inbound headers are
  redacted before storage.
- **A guarded fetch** — `GuardedFetch::get()` reads a URL your customer entered, a health
  or metrics endpoint for one, under the same SSRF guard: the connection is pinned to the
  validated address, no redirect is followed, TLS is verified, the body stops at the byte
  limit you set, refused past it or handed back as its head where you ask for that, and the
  headers and both timeouts are set per call.
- **Seven languages** — every string the shipped UI renders is translated, and the
  translations are publishable.
- **A fake for your tests** — `Webhooks::fake()` records every webhook instead of sending
  it, so a test asserts what your code dispatched, or that it dispatched nothing.

Each layer has a single switch, so you pay only for what you turn on. A send-only app
runs no migrations at all and needs no database.

## Requirements

- PHP 8.4+ (tested on 8.4.27, 8.5.x and 8.6.x) with `ext-curl`, `ext-json`, `ext-sodium`
- Laravel 13+
- PostgreSQL 13+ or MySQL 8.4+ — for the layers that persist, tested on PostgreSQL 18.7 and MySQL 8.4.13
- A queue worker for outbound delivery
- `livewire/livewire` and `pushery/wirekit` for the shipped UI screens, with Livewire 4.4.13 or newer recommended

## Security

Report vulnerabilities privately, per the [security policy](SECURITY.md).

## Built by PUSHERY

This package is built and maintained by [PUSHERY](https://www.pushery.com) — a
Berlin-based studio building Laravel applications, SaaS products, and open-source
tools.

Building a Laravel UI? [WireKit](https://www.wirekit.app) is PUSHERY's open-source
Livewire component kit.
Browse the rest of our work at [pushery.com](https://www.pushery.com).

## License

The MIT License (MIT). See [LICENSE](LICENSE) for details.
