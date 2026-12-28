---
name: webhooks-for-laravel
description: >
  Install, configure, and apply the Webhooks for Laravel package in a Laravel
  application — send signed outbound webhooks, receive and verify inbound ones,
  and switch on only the layers the application needs.
license: MIT
metadata:
  author: "PUSHERY"
---

# Webhooks for Laravel

Use this skill when a Laravel application installs or integrates the
`pushery/webhooks-for-laravel` package.

## Primary Goal

Apply the package's public API in the smallest correct way for the consuming
application. This package is **config-gated**: almost everything is off until it
is switched on, so the smallest correct integration is usually much smaller than
the feature list suggests.

## Workflow

### 1. Install

```bash
composer require pushery/webhooks-for-laravel
```

Four of the eight service providers are registered automatically through package
discovery. **Four are not, and nothing tells you** — the opt-in ones, which are
also the ones that put something on a page:

```php
// bootstrap/providers.php — add the ones whose layer you switch on
Pushery\Webhooks\Platform\SelfServicePortalServiceProvider::class,   // self-service portal
Pushery\Webhooks\Dashboard\WebhooksDashboardServiceProvider::class,  // observability dashboard
Pushery\Webhooks\WebhooksUiServiceProvider::class,                    // operator console
Pushery\Webhooks\Pulse\WebhookPulseServiceProvider::class,           // Laravel Pulse card
```

Without the matching line, the layer's config switch reads as on and the page
fails at render with `Unable to find component: [webhooks.…]` — a message that
sends you looking at Livewire rather than at a missing provider.

### 2. Decide which layers the application needs

Four layers sit on a shared crypto/transport core — the core is the first row below, and it
is the one row with no switch:

| Layer | What it does | Default |
| --- | --- | --- |
| Core | Signing dialects, SSRF guard, HTTP transport | Always on |
| Server | Outbound delivery — sign, queue, retry, back off | On |
| Platform | Endpoint subscriptions, event fan-out, self-service portal | On · portal needs a manual provider |
| Client | Inbound receiving — verify, de-duplicate, store, queue | Off |
| Dashboard | Customer-facing observability UI over the delivery log | Off · needs a manual provider |

Two dependencies between the gates bite silently:

- **Platform implies Server.** Fan-out delivers *through* the Server engine, so
  `platform.enabled=true` boots Server regardless of `server.enabled`. To stop
  outbound delivery entirely, set **both** to `false`.
- **Dashboard requires Platform.** The dashboard reads Platform's
  `webhook_deliveries` log, whose migration only runs while `platform.enabled=true`.
- **Anything with a screen requires two more packages.** The dashboard and the
  self-service portal are Livewire components whose views are built from WireKit
  components, and neither is a hard dependency of this package — turning the layer on
  without them fails at render with `Unable to locate a class or view for component
  [wirekit::card]`, not at boot:

  ```bash
  composer require livewire/livewire pushery/wirekit
  ```

  A host on a different UI kit publishes the views instead
  (`--tag=webhooks-dashboard-views` / `--tag=webhooks-self-service-views`) and restyles
  them. Either way the host's own Tailwind build has to scan both packages' views.

### 3. Configure

```bash
php artisan vendor:publish --tag=webhooks-config
```

Every option in `config/webhooks.php` is documented inline. Publishing is
optional — the package merges its own defaults, so publish only when overriding
something.

**Keep the published file down to what you changed.** It is merged over the
shipped defaults all the way down, so deleting the rest is safe and is how you
keep receiving options later versions add. A map is merged key by key; a **list**
is replaced whole and never appended to (`platform.catalog`,
`dashboard.windows`, `dashboard.middleware`, `server.retryable_4xx`,
`core.ssrf.allowed_hosts` and the others are lists). To switch something off,
write `=> null` — removing the key means "no opinion" and gives you the default
back.

The migrations run from the package: every enabled layer registers its own,
and `php artisan migrate` runs them. To keep the tables in migrations of the
app instead, call `ignoreMigrations()` on that layer's provider from a service
provider's `register()` — `WebhooksServiceProvider`, `ServerServiceProvider`,
`WebhookClientServiceProvider` or `WebhooksDashboardServiceProvider`, one per
layer — and copy that layer's files from the package into `database/migrations`
itself, under their own names: the Platform's from
`vendor/pushery/webhooks-for-laravel/database/migrations`, the other layers'
from its `client`, `server`, `outbox` and `dashboard` subdirectories.

The migration tags are deprecated and leave with the next major release. Do
not publish one:

| Tag | Publishes |
| --- | --- |
| `webhooks-migrations` | Deprecated. Platform: subscriptions + the delivery log |
| `webhooks-client-migrations` | Deprecated. Client: `webhook_calls` |
| `webhooks-server-migrations` | Deprecated. Server: `webhook_server_deliveries` for persistence, `webhook_delivery_streams` for ordered delivery |
| `webhooks-outbox-migrations` | Deprecated. The outbox: `webhook_outbox` and `webhook_outbox_streams` |
| `webhooks-dashboard-migrations` | Deprecated. The dashboard's hourly materialized view |

The remaining tags publish what a host may restyle or reword. A published view
replaces the package's own, so it no longer picks up fixes from later versions:
publish only the views you change.

| Tag | Publishes |
| --- | --- |
| `webhooks-views` | Every view except the operator console, into `resources/views/vendor/webhooks` |
| `webhooks-dashboard-views` | The dashboard's views alone |
| `webhooks-self-service-views` | The self-service portal's views alone |
| `webhooks-ui` | The operator console in plain markup |
| `webhooks-ui-wirekit` | The operator console styled with WireKit |
| `webhooks-lang` | The translations, into `lang/vendor/webhooks` |
| `webhooks` | The config, the views and the translations at once; no migration and neither console variant |

`webhooks-ui` and `webhooks-ui-wirekit` write to the same place, so publish one of
them and never both: whichever runs last wins.

The persistent layers need **PostgreSQL or MySQL 8.4+**. An application that only
sends needs no database at all — see the send-only path below.

### 4. Apply the package

**Send a signed webhook.** The delivery is queued, signed with a Standard
Webhooks signature, and retried with backoff:

```php
use Pushery\Webhooks\Server\PendingWebhook;

PendingWebhook::create()
    ->url('https://example.com/webhooks')
    ->payload(['invoice_id' => 'in_123', 'amount' => 4200])
    ->useSecret('whsec_your_endpoint_secret')
    ->dispatch();
```

`dispatch()` returns the queued `WebhookDeliveryData`. Its `messageId` is stable
across retries and is the correlation key to record against the application's own
log. Use `->dispatchSync()` to send inline instead of queueing.

The queued job is encrypted with `APP_KEY`, its body included, while it waits and
in `failed_jobs` (`webhooks.server.encrypt_jobs`, on by default). A listener of an
attempt event that implements `ShouldQueue` writes a job of its own with the
delivery in it, so give it `ShouldBeEncrypted` as well.

A receiver behind an API gateway that asks every request for a key it issued gets it
with `->useBearerToken($token)`, sent as `Authorization: Bearer` beside the signature
and sealed in the queue like the secret. To send the key that holds at each attempt,
name a class implementing `Pushery\Webhooks\Server\Delivery\ResolvesBearerTokens` with
`->resolveBearerTokenUsing()`. Never put such a key into `withHeaders()`: those headers
are stored in the queue in cleartext.

An event about one resource carries it in the shape of the API with
`->payload(Pushery\Webhooks\Server\JsonApiPayload::for($type, $resource))`, where
`$resource` is the application's `JsonApiResource`: Standard Webhooks' envelope of
`type`, `timestamp` and `data`, with the resource object the API answers under `data`.
Do not wrap a whole JSON:API document into `data`; the envelope is no document.

**Fan an event out, or aim it at one endpoint.** With the Platform layer on,
`Webhooks::dispatch($type, $payload, $tenant)` delivers to every active endpoint
subscribed to that type. Its third argument narrows to a **tenant**, not to an
endpoint — two endpoints of the same customer share one — so when the application
routes *rule to endpoint* rather than *event to every endpoint of that type*, use:

```php
use Pushery\Webhooks\Facades\Webhooks;
use Pushery\Webhooks\Models\WebhookSubscription;

$subscription = WebhookSubscription::query()->firstOrFail(); // the subscription your rule picked

$delivery = Webhooks::dispatchTo($subscription, 'invoice.paid', ['invoice_id' => 'in_123']);
```

One subscription in, one `WebhookDelivery` out, no other endpoint touched. It is
the same delivery chain as a fan-out. Distinct from `ping()` (a fixed test body)
and `redeliver()` (a replay of an existing delivery). An inactive endpoint, or one
not subscribed to that type, raises `SubscriptionNotListening` rather than
receiving it or being skipped in silence.

**Keep the id the event already has.** When the application keeps its own id for
the event (an outbox row, a domain event), pass it as `eventId` to `dispatch()`
or `dispatchTo()`. It becomes the envelope's `id`, the `webhook-id` header and the
delivery log's `event_id`, so a receiver can match a webhook to that record. It
must be a UUID; a UUIDv7 more than a minute ahead of the clock, or an id an
endpoint has already received, raises `InvalidArgumentException`.

```php
$team = \App\Models\Team::query()->firstOrFail(); // the tenant
$event = \App\Models\BillingEvent::query()->latest('id')->firstOrFail(); // your own record of what happened
$payload = ['invoice_id' => 'in_123'];

Webhooks::dispatch('invoice.paid', $payload, $team, eventId: $event->id);
```

**Receive and verify one.** Switch the Client layer on and describe the producer:

```php
// config/webhooks.php
'client' => [
    'enabled' => true,
    'configs' => [
        [
            'name' => 'partner',
            'secret' => env('PARTNER_WEBHOOK_SECRET'),
            // Must be a ProcessWebhookJob subclass — anything else throws when
            // the config resolves.
            'process' => \App\Jobs\HandlePartnerWebhook::class,
        ],
    ],
],
```

```php
namespace App\Jobs;

use Pushery\Webhooks\Client\Jobs\ProcessWebhookJob;

class HandlePartnerWebhook extends ProcessWebhookJob
{
    public function handle(): void
    {
        // $this->webhookCall — the stored row
        // $this->message     — the parsed envelope

        // Not every producer sends JSON. Mollie posts a form body; some send XML.
        // `format` says how the body was read, and `readable()` is false only when
        // nothing read it — the one case where an empty payload means data is
        // missing rather than absent.
        if (! $this->message->format->readable()) {
            // $this->webhookCall->body() still returns the exact bytes.
            throw new \RuntimeException('Unread delivery');
        }
    }
}
```

Point a route at it with the macro, which is registered only while the Client
layer is on:

```php
use Illuminate\Support\Facades\Route;

Route::webhooks('webhooks/partner', 'partner');
```

An authentic request is verified, de-duplicated, stored and dispatched to the
job. An invalid, expired or malformed signature is answered `401` and never
reaches it.

**Embed a self-service panel in a screen the application already has.** Each panel
has a stable alias, and a host that mounts its own page usually does not want the
portal's URLs beside it:

```php
// bootstrap/providers.php — first, or the alias below does not exist
Pushery\Webhooks\Platform\SelfServicePortalServiceProvider::class,
```

```php
// config/webhooks.php
'platform' => ['self_service' => ['enabled' => true, 'register_routes' => false]],
```

```blade
<livewire:webhooks.self-service.endpoint-list />
```

With `register_routes` false the provider registers the components and none of
the portal's pages (the secret panel's script route stays), and the panels drop the
links they cannot resolve rather than failing to render. The `manage-webhook-endpoints` gate still applies on every request.

**Offer endpoints, the delivery log and replays through the application's own API.**
`Pushery\Webhooks\Platform\Support\SelfServiceEndpoints` keeps the portal's rules, so
a controller does not rebuild them. Decide who may act for the tenant before each call:

```php
use Pushery\Webhooks\Platform\Support\SelfServiceEndpoints;
use Pushery\Webhooks\Support\TenantIdentity;

$user = request()->user(); // who acts for the tenant
$url = 'https://example.com/webhooks';
$deliveryId = request()->integer('delivery'); // the delivery the customer asked to replay

$tenant = TenantIdentity::fromModel($team);
$endpoints = app(SelfServiceEndpoints::class);

$endpoint = $endpoints->register($tenant, $url, ['order.created'], 'Orders', actor: $user);
$endpoints->change($endpoint, $url, ['order.created', 'order.shipped'], 'Orders', actor: $user);
$page = $endpoints->deliveries($tenant, endpoint: $endpoint->id)->cursorPaginate(50);
$replay = $endpoints->redeliver($tenant, $deliveryId);
```

A refusal is a `ValidationException` on `name`, `url`, `eventTypes` or `delivery`
(`422`), and an endpoint or a delivery of another tenant is a `ModelNotFoundException`
(`404`). The log never selects the payload, and the replay spends the tenant's
`replays_per_minute` like the portal does.

**Check the operator console per action.** `Pushery\Webhooks\Livewire\SubscriptionManager`
and `DeliveryLog` are unscoped across every tenant and must sit behind an
operator-only gate of the host's. That page gate does not re-run on each Livewire
interaction, so set `admin.ability` when a revoked capability has to bite
immediately:

```php
'admin' => ['ability' => 'webhooks.operate'],
```

The action name (`create`, `edit`, `toggle`, `rotate`, `delete`, `redeliver`, `ping`)
is passed to the gate. Default `null` means no per-action check. It is not tenant
scoping.

**If the capabilities come from a permission package, use `admin.abilities` instead.** A package
that resolves permissions through its own `Gate::before` hook reads the first positional gate
argument as a guard name and shifts it off, so the action name turns into a guard nobody defined and
every action denies every operator — silently. Grep your own vendor tree for `Gate::before` if you
are unsure. An ability taken from the map is authorized with no argument at all:

```php
'admin' => ['abilities' => ['*' => 'manage webhooks']],
```

`'*'` is the catch-all; an exact action key wins over it.

`rotate` is the one to reach for in an incident: it issues a new signing secret and
shows it once, while the previous secret keeps verifying until the rotation window
closes — so a leak is closed immediately without knocking the receiver offline.

**Send-only, with no database.** When the application wants nothing but the
signed, SSRF-guarded, retrying sender:

```php
// config/webhooks.php
'platform' => ['enabled' => false],
'server' => ['persistence' => ['enabled' => false]],
```

`PendingWebhook` keeps working — it needs only a queue — and no migration runs.

### 5. Run the scheduler, and know the commands

The package schedules its own maintenance, so the application has to run Laravel's
scheduler. Nothing reports it when the scheduler does not run: the delivery log is
never pruned, on PostgreSQL a new month gets no partition of its own, an endpoint
that went quiet keeps a rotated-out secret valid, and the dashboard's counts stop
moving.

| Command | Cadence |
| --- | --- |
| `webhooks:partition-maintenance` | Daily: on PostgreSQL creates the coming delivery-log partitions and drops those past the retention window; on MySQL deletes the rows past it |
| `webhooks:revoke-rotated-secrets` | Hourly: clears every endpoint secret whose rotation window has closed |
| `webhooks:refresh-endpoint-health` | `platform.health.refresh`, every fifteen minutes by default, only while `platform.health.enabled` |
| `webhooks:refresh-metrics` | `dashboard.metrics.refresh`, every five minutes by default, with the Dashboard layer |
| `webhooks:outbox` | Every minute, only while `server.outbox.enabled`: sends the outbox entries that are due |

`model:prune` runs daily as well: on the inbound call log while the Client layer is
on, on the standalone delivery log while `server.persistence.enabled`, and on the
outbox while `server.outbox.enabled`. An
application with a database per tenant sets `schedule.enabled` to `false` and runs
these commands from its own tenant loop.

On a database, a file or a storage cache store, or a failover store that writes to
one of them, schedule the pruning of the package's expired cache keys as well. Those
stores delete an expired key only when it is read again, and the receiver keeps a key
for every delivery id and the outbound rate limit one for every minute a subscription
sends in, which nothing reads again:

```php
use Illuminate\Support\Facades\Schedule;
use Pushery\Webhooks\Support\PruneExpiredCacheKeys;

Schedule::call(PruneExpiredCacheKeys::class)->daily();
```

Seven more are for the application to run when it needs them:

- `webhooks:preflight` checks that the database the persistent layers use is
  supported, that the schema agrees with the configuration, and, with the Client
  layer on, that every inbound client config can verify a delivery. With
  `platform.validate_payloads` on it also reads every schema of the event
  catalog. It exits non-zero when a check fails, so a deploy script can stop on it.
- `webhooks:ed25519-keygen` prints an Ed25519 keypair for asymmetric signing
  (`v1a`). The secret key stays with the sender; receivers hold only the public key.
- `webhooks:egress-ips` prints `core.egress.published_ips`, the addresses your
  consumers add to their firewalls, as `--format=json`, `txt` or `md`.
- `webhooks:prune-orphaned-payloads` deletes offloaded payload objects that no
  delivery-log or call-log row references any more. It is not scheduled: while a
  `large_payload` setting, on the server or on an inbound client config, offloads
  bodies to a disk, schedule it yourself or give the disk a lifecycle policy.
  `--dry-run` reports what it would delete.
- `webhooks:reencrypt` encrypts the endpoint secrets and the outbox entries again
  under the current `APP_KEY`. Run it after moving the old key to
  `APP_PREVIOUS_KEYS`, and remove that key once a second run has nothing left to
  encrypt and the deliveries queued before the rotation have been sent. It exits
  non-zero for a value no configured key can decrypt. `--dry-run` decrypts every
  value and reports what a run would encrypt again, without writing.
- `webhooks:owner-key-type` changes the `owner_id` columns of the subscriptions
  table, the delivery log and the dashboard rollup to `platform.owner_key_type`, for
  an installation migrated before it chose the type. It runs only while those
  tables are empty and exits non-zero otherwise, except toward `text`, where every row
  keeps its key; `--dry-run` reports what would change. `text` is the type for owners
  of different key types in the same tables, such as a numbered account and a UUID workspace.
  It reads and changes the tables on `database.ddl_connection`, like
  `webhooks:partition-maintenance`: a host whose runtime role does not own them names the owner there.
- `webhooks:import-calls`, with the Client layer on, backfills the `webhook_calls`
  log from the inbound-webhook table the application used before this package. It
  can run again without duplicating rows.

## Examples

A billing application that emits `invoice.paid` to one customer endpoint and
needs no inbound receiving, no portal and no dashboard:

```php
// config/webhooks.php — the whole configuration
'client' => ['enabled' => false],
'dashboard' => ['enabled' => false],
```

```php
namespace App\Listeners;

use App\Events\InvoicePaid;
use Pushery\Webhooks\Server\PendingWebhook;

class NotifyInvoicePaid
{
    public function handle(InvoicePaid $event): void
    {
        PendingWebhook::create()
            ->url($event->invoice->customer->webhook_url)
            ->payload([
                'type' => 'invoice.paid',
                'invoice_id' => $event->invoice->id,
                'amount' => $event->invoice->amount_cents,
            ])
            ->useSecret($event->invoice->customer->webhook_secret)
            ->dispatch();
    }
}
```

A delivery sent with `PendingWebhook` reaches neither the Platform's delivery
log nor its endpoint health: both cover the deliveries the Platform fans out to
its subscriptions. `WEBHOOKS_SERVER_PERSISTENCE_ENABLED=true` records each
direct delivery in `webhook_server_deliveries` instead. Turning Platform off as
well keeps the sender and creates none of the Platform's tables.

A monitoring application that reads a status endpoint each customer enters, with the
customer's token:

```php
use Pushery\Webhooks\Core\Http\GuardedFetch;

$customer = \App\Models\Customer::query()->firstOrFail(); // a customer who entered a status URL and a token

$response = app(GuardedFetch::class)->get(
    $customer->status_url,
    maxBytes: 64 * 1024,
    headers: ['Authorization' => 'Bearer '.$customer->status_token],
    connectTimeout: 3,
    timeout: 10,
);

$healthy = $response->status === 200;
```

`get()` checks the address with the SSRF guard and pins the connection to it, so an
address the guard refuses throws `BlockedDestination` before a request leaves. A
redirect comes back as the response instead of being followed, and a body past
`maxBytes` throws `ResponseTooLarge` as soon as it passes the limit. Do not reach for
Laravel's HTTP client on a URL a customer typed; it follows redirects and resolves the
name again on every request.

To judge an address the application stores rather than fetches, the literal target of a
link for one, ask the classifier the guard uses,
`Pushery\Webhooks\Core\Ssrf\AddressClassifier`: `app(AddressClassifier::class)->isBlocked($ip)`.
It resolves nothing and ignores `https_only`, `allowed_hosts` and `block_private_networks`.
Do not use `filter_var()` with `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` for
this; it passes carrier-grade NAT, site-local IPv6 and `::7f00:1` as public.

## Anti-Patterns

- Do not enable every layer to "see what it does". Each one that persists adds
  tables and queries; the gates exist so an application pays only for what it uses.
- Do not publish a migration tag. The tags are deprecated, and a published
  migration runs beside the file the package registers: copy the layer's files
  instead, after calling `ignoreMigrations()` on its provider.
- Do not set `server.enabled=false` alone to stop outbound delivery. Platform
  boots Server regardless; set both.
- Do not dispatch without `useSecret()`, `useSecrets()` or `resolveSecretsUsing()`
  unless the delivery is meant to go unsigned, and then say so with `doNotSign()`.
  Without either it is reported as `UnsignedDeliveryNotChosen`, or refused under
  `server.signing.unsigned` = `refuse`. Keep the copy every setter returns:
  `$call->doNotSign();` on a line of its own changes nothing.
- Do not verify inbound signatures by hand. The Client layer's pipeline handles
  verification, replay windows and de-duplication; a hand-rolled comparison is
  where timing leaks and replay holes come from.
- Do not `json_decode` the raw body yourself when `$this->message->payload` looks
  empty, and do not treat that empty payload as "the producer sent nothing". The
  pipeline already reads JSON and declared form bodies; check
  `$this->message->format` first. Acknowledging a delivery nobody read is what
  stops the producer ever sending it again, and it leaves no error behind.
- Do not bulk-register endpoints through the self-service portal. Three brakes ship
  **on**: `platform.self_service.registrations_per_minute` (10),
  `platform.self_service.replays_per_minute` (10) and
  `platform.test_ping.max_per_minute` (5, refused with
  `Pushery\Webhooks\Exceptions\TestPingThrottled`). They bound what a *person* repeats,
  and the replay one bounds how often a customer can make the server send a request to
  a URL they chose. An import belongs on `Webhooks::subscribe()`, which is not braked;
  `null` removes any of them if the application genuinely needs it gone.
- Do not "fix" a delivery list that shows only the last 30 days by widening the
  component property — it is clamped and cannot reach past the config. Both lists are
  bounded on purpose (`platform.deliveries.window_days`,
  `dashboard.deliveries.window_days`): the delivery log is partitioned by month, and a
  read with no lower bound on `created_at` visits every partition there is. Raise the
  config key if the application needs a longer window, or set it to `0` to remove the
  bound entirely.
- Do not keep the limiter store on a store that loses keys. The endpoint hold and the
  outbound rate limit keep their state in the store `cache.limiter` names, or else the
  default store. A Redis under any `maxmemory-policy` but `noeviction`, Memcached
  without `-M`, a Redis without `appendonly yes`, and a store a deploy flushes with
  `cache:clear` or `optimize:clear` all lose it: a hold then ends early, and a minute
  can carry twice `max_per_minute`. Name a store of its own, a Redis connection and
  database no other store uses with `noeviction` and `appendonly yes`, or a database
  store with a table of its own. A full Redis under `noeviction` refuses writes
  instead of dropping keys.
- Do not publish the AsyncAPI document by calling `Artisan::call('webhooks:asyncapi')`
  from a route. The package registers its commands only in the console, so that route
  passes every test and fails in production. Return `Webhooks::asyncApi()` from the
  route instead; it builds the same document from the catalog.
- Do not put a customer's host on `core.ssrf.allowed_hosts`, and do not switch
  `core.ssrf.block_private_networks` off for one. Every address a customer chooses goes
  through the guard before it is called: a delivery's endpoint by itself, any other call
  through `GuardedFetch`. A host on `allowed_hosts` skips the guard altogether.
- Do not sign the calls between services of your own with `SignsRequests` where they
  pass an API gateway. Such a call shows who sends it with a key the receiving service
  issued, as `Authorization: Bearer`. `SignsRequests` and `VerifySignedRequest` are for a
  third party that asks for signed calls or sends them.

## Further reading

Full documentation, including the complete `PendingWebhook` builder, every
shipped verification adapter, the self-service portal and the dashboard:
<https://docs.pushery.com/webhooks-for-laravel/>
