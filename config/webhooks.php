<?php

declare(strict_types=1);
use Pushery\Webhooks\Core\Signing\StandardWebhooksScheme;
use Pushery\Webhooks\Models\WebhookDelivery;
use Pushery\Webhooks\Support\EnvFlag;
use Pushery\Webhooks\Support\EnvLimit;

return [

    /*
    |--------------------------------------------------------------------------
    | Database — where the package stores its tables
    |--------------------------------------------------------------------------
    |
    | Null uses the application's own default connection. Point this at a dedicated
    | connection to keep the package's tables somewhere other than the app database —
    | the common case being a MySQL application that keeps these PostgreSQL-shaped
    | tables on a PostgreSQL side-car. The named connection must be one the package
    | supports (PostgreSQL or MySQL 8.4+); `php artisan webhooks:preflight` checks
    | it, and reads this connection unless `--connection` names another.
    |
    | 'ddl_connection' is the connection webhooks:partition-maintenance creates,
    | attaches and drops partitions of the delivery log through, and drains its
    | default partition with, the one webhooks:owner-key-type reads and changes
    | the owner_id columns on, and the one webhooks:refresh-metrics refreshes the
    | dashboard's materialized view through, which only its owner, or a role
    | granted MAINTAIN on it, may refresh. Null uses the connection above, or its direct
    | endpoint where the application gives it one (a `direct` key on a PostgreSQL
    | connection, which Laravel's migrator runs the migrations through). Set it
    | where the application's runtime role does not own the tables and the owner
    | signs in elsewhere, as under Row Level Security: PostgreSQL lets only the
    | owner of a partitioned table add a partition, and every query the
    | application makes at runtime stays on the connection above.
    |
    */

    'database' => [
        'connection' => env('WEBHOOKS_DB_CONNECTION'),
        'ddl_connection' => env('WEBHOOKS_DB_DDL_CONNECTION'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled maintenance
    |--------------------------------------------------------------------------
    |
    | The package schedules its own maintenance against the DEFAULT connection:
    | partition rolling, rotated-secret revocation, the dashboard rollup refresh,
    | endpoint-health sweeps, and log pruning. A single-database app wants this on
    | (the default).
    |
    | A DB-per-tenant host must turn it off: set 'enabled' => false and the package
    | registers nothing in the scheduler, then run the commands yourself inside your
    | own tenant loop (loop over active tenants, run each command on that tenant's
    | connection). Left on, the maintenance would run only on the central database and
    | never on a tenant's — the delivery log grows unbounded and the dashboard reads
    | empty. The commands themselves are unchanged either way.
    |
    | A host that keeps its tenants in one database under row level security keeps
    | the schedule on and names a tenant scope instead ('platform.tenant_scope'), so
    | the commands that read a tenant's rows reach them in its context.
    |
    */

    'schedule' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Core — signing, SSRF and HTTP transport (always on)
    |--------------------------------------------------------------------------
    |
    | The shared crypto + egress layer of the in-house engine. Standard Webhooks
    | is the default signature dialect. The SSRF policy here is the single source
    | of truth — no other layer mirrors it. Every outbound URL is vetted against
    | it at registration time and again immediately before each delivery.
    |
    */

    'core' => [
        // The dialect every outbound delivery is signed with unless a single call
        // overrides it with ->signUsing(). Must implement
        // Pushery\Webhooks\Core\Signing\SignatureScheme.
        'signing' => [
            'scheme' => StandardWebhooksScheme::class,
        ],

        // The egress policy. Read this before changing it: two of the four keys
        // weaken the guard rather than tighten it.
        //
        //   https_only             Refuse a plaintext http:// endpoint. An empty
        //                          WEBHOOKS_HTTPS_ONLY= counts as unset and keeps it on.
        //   block_private_networks The guard itself. Set to false and nothing is
        //                          classified: private, loopback, link-local and
        //                          cloud-metadata (169.254.169.254) destinations all
        //                          become reachable, and no IP is pinned. Leave true.
        //   blocked_hosts          The restrictive list — a host named here is always
        //                          refused. This is the one to add to. An IP address
        //                          here is refused however the URL spells it and
        //                          whatever name resolves to it; a name here is refused
        //                          as that name, and a different name for the same
        //                          server is not.
        //   allowed_hosts          A dangerous opt-out, not an allowlist. A host named
        //                          here skips DNS resolution, skips the private /
        //                          loopback / metadata IP classification and skips IP
        //                          pinning — so that host may resolve to an internal
        //                          address and its DNS record may rebind between the
        //                          check and the connection. Use it only for a known
        //                          internal endpoint whose risk you accept, never as a
        //                          way to "tighten" egress. Empty means nothing bypasses
        //                          the guard, which is what you want.
        'ssrf' => [
            'https_only' => EnvFlag::protection(env('WEBHOOKS_HTTPS_ONLY', true), true),
            'block_private_networks' => true,
            'allowed_hosts' => [],
            'blocked_hosts' => [],
        ],

        // Publish the fixed set of source IPs your deliveries egress from, so a
        // consumer can allowlist them on its firewall. 'published_ips' is the list
        // the webhooks:egress-ips command prints (json/txt/md). 'enabled' is the
        // master gate: while it is false a configured 'proxy' is ignored, so the proxy
        // can be stood down without deleting its URL. When it is true and 'proxy' is a
        // non-empty string, every outbound delivery is routed through it — and note
        // that this weakens the guard: the SSRF pin (CURLOPT_RESOLVE) binds a direct
        // connection to the vetted IP, but a proxy resolves the host itself, so the pin
        // is not enforced through a proxy. The operator's proxy
        // must enforce egress control itself. Off by default.
        'egress' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_EGRESS_ENABLED', false), false),
            'published_ips' => [],
            'proxy' => env('WEBHOOKS_EGRESS_PROXY'),
        ],

        // Exceptions that end the work they interrupt rather than fail the step they interrupt,
        // the end of a time budget your scheduler enforces for example. A delivery attempt and the
        // sweeps webhooks:refresh-endpoint-health and webhooks:revoke-rotated-secrets throw such
        // an exception on unchanged instead of counting a failed attempt or a failed endpoint. A
        // class named here matches its subclasses as well, and an exception that carries one in
        // its chain of previous exceptions.
        'passes_through' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Server — the outbound delivery engine (default on)
    |--------------------------------------------------------------------------
    |
    | Every setting here is the DEFAULT for each outbound call; the fluent builder
    | (PendingWebhook, via the WebhookSender facade) overrides any of them per delivery.
    |
    | Where delivery jobs run, and how they retry. no_retry_on_4xx keeps a 400/410
    | from being retried for hours (408/425/429 are still retried). large_payload
    | offloads a delivery-log payload larger than 'threshold' bytes to the 'disk'
    | Storage disk, leaving the row a pointer plus the body sha256 (off by default,
    | so every payload stays inline). Offloaded objects are content-addressed (identical
    | bodies share one object) and are not deleted when the row is pruned or its
    | partition is dropped — retention removes rows only. Reclaim them with a lifecycle
    | policy on the 'disk' that expires objects by last-modified age of at least your
    | retention window; every offload re-writes the object, so an object past that age
    | has no live row and is safe to expire. Or run `php artisan webhooks:prune-orphaned-payloads`
    | (a full-disk scan that deletes only objects no row still points at) — the app-side option
    | for a local disk or app-controlled deletion. http_verb, connect_timeout and timeout shape the
    | request itself; verify_ssl toggles TLS certificate verification on it; and
    | horizon_tags tags each delivery job with its subscription and event type for
    | per-endpoint observability in Laravel Horizon.
    |
    | The backoff is exponential with full jitter (base * 2^(n-1), capped). When
    | respect_retry_after is on and an endpoint answers a retryable 429 or 503 with a
    | Retry-After header, that hint is obeyed instead of the jittered delay (clamped to
    | retry_after_cap, its own ceiling — see below); both delta-seconds and an HTTP-date
    | form are understood.
    |
    */

    'server' => [
        // The outbound delivery engine. Note: the Platform layer delivers its fan-out
        // through this engine, so platform.enabled => true boots the Server regardless
        // of this switch. To stop outbound delivery entirely, set both to false. An empty
        // value counts as not set here, as it does for every switch in this file.
        'enabled' => EnvFlag::protection(env('WEBHOOKS_SERVER_ENABLED', true), true),
        'queue' => env('WEBHOOKS_SERVER_QUEUE', 'default'),
        'connection' => env('WEBHOOKS_SERVER_CONNECTION'),
        // A queued delivery carries its body, and the body is where a sender's personal data travels: a
        // name, an address, a bank account. With this on, the job is encrypted with the application key in
        // the queue while it waits and in `failed_jobs` once it gives up, as its signing secret already is.
        // A queue worker needs the same APP_KEY, which opening that secret already asks of it.
        'encrypt_jobs' => EnvFlag::protection(env('WEBHOOKS_SERVER_ENCRYPT_JOBS', true), true),

        // Asymmetric Ed25519 (v1a) signing, off by default. When enabled every outbound
        // delivery is signed with this one base64 Ed25519 secret key instead of the
        // endpoint's shared secret, and each receiver verifies with the matching public
        // key (pinned statically, or served from a JWKS endpoint) — so a leak of what a
        // receiver stores can never forge a delivery. Enabling it without a secret_key
        // is a hard error rather than a silent fall-back to HMAC. The symmetric Standard
        // Webhooks HMAC (core.signing.scheme) stays the default; generate a keypair with
        // `php artisan webhooks:ed25519-keygen`.
        //
        // canonicalize applies a deterministic JSON serialization, keys sorted by their
        // bytes (an RFC 8785-style canonical form), to the delivered body before it is signed,
        // so a receiver that re-canonicalizes reproduces the exact signed bytes
        // regardless of key order. Off by default: signing the exact bytes you send
        // is already correct, and turning this on changes the wire body, so a
        // receiver comparing raw bytes must canonicalize too. Deliberately conservative.
        'signing' => [
            'canonicalize' => EnvFlag::protection(env('WEBHOOKS_CANONICALIZE_JSON', false), false),
            'ed25519' => [
                'enabled' => false,
                'secret_key' => env('WEBHOOKS_ED25519_SECRET_KEY'),
            ],
            // A delivery that names no secret, no secrets resolver and no doNotSign() goes out unsigned
            // although nobody chose that. 'report' sends it and reports UnsignedDeliveryNotChosen to the
            // exception handler; 'refuse' throws it instead of building the delivery. doNotSign() sends
            // unsigned on purpose, and neither value reports it.
            'unsigned' => 'report',
        ],

        'http_verb' => 'post',
        'connect_timeout' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_CONNECT_TIMEOUT'), 3),
        'timeout' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_TIMEOUT'), 5),
        'tries' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_TRIES'), 3),
        // A time to keep trying instead of a number of tries, in seconds: every delivery, the
        // platform's fan-out included, retries on the backoff below until the time is up, with
        // the backoff's cap as the longest pause. Unset, 'tries' decides, as it always has. A
        // single call sets its own with PendingWebhook::retryForSeconds().
        'retry_for_seconds' => EnvLimit::optionalCeiling(env('WEBHOOKS_SERVER_RETRY_FOR_SECONDS'), null),

        // The retry schedule. 'base' and 'cap' bound the jittered exponential delay. A retry
        // is a released job, which even SQS holds back for up to 12 hours, so the cap is the
        // schedule's choice rather than a limit of the queue.
        //
        // retry_after_cap is a separate ceiling, and deliberately so: it is the longest
        // wait this queue can hold a newly dispatched job for (on SQS a message delay of at
        // most 15 minutes, which is the default's 900 seconds), while an endpoint's rate-limit
        // window (429/503 + Retry-After) is routinely much longer than that.
        // When an endpoint asks for longer than the cap, the delivery comes back at the
        // cap and that wait is not charged against 'tries' — up to retry_after_max_deferrals
        // times — so an endpoint answering "Retry-After: 3600" is still there to receive
        // the webhook when its window elapses, instead of the delivery being exhausted
        // half an hour earlier. An entry of the transactional outbox defers the same way,
        // waiting the cap in its table. Raise retry_after_cap on a queue that can hold longer
        // delays (Redis, database) to obey such a hint exactly. On SQS a deferral waits
        // 900 seconds at most whatever the cap says, because AWS refuses a longer delay.
        //
        // The deferral needs a connection that can hold a dispatched job back. An SQS queue
        // whose name ends in .fifo cannot, because a FIFO queue takes a delay only for the
        // whole queue, never per message: there the hint is clamped to the cap and charged as
        // an ordinary retry, which the queue does wait for, and the delivery may be exhausted
        // before the window elapses.
        //
        // A cap of 0 switches the hint off rather than shortening it to nothing: the delay
        // comes from the jittered schedule, exactly as if the endpoint had sent no header,
        // and nothing is deferred. Read the other way it would answer 'Retry-After: 60'
        // with an immediate retry against the endpoint that just asked for quiet — worse
        // than not having the feature. To switch it off, either 0 or
        // respect_retry_after => false will do; the second says so more plainly.
        'backoff' => [
            'base' => 10,
            'cap' => 900,
            'respect_retry_after' => true,
            'retry_after_cap' => 900,
            'retry_after_max_deferrals' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_RETRY_AFTER_MAX_DEFERRALS'), 6, zeroSwitchesOff: true),
        ],
        'no_retry_on_4xx' => true,
        // Which 4xx stay retryable while the switch above is on. Digit strings are read as
        // the codes they obviously are, because the usual way this list grows a string is
        // explode(',', env('...')) — and dropping those left an empty list, which reads as
        // the deliberate "no 4xx is retryable" and gave a host the exact opposite of what
        // they configured. A value nothing can make sense of is still dropped, a list that
        // survives as nothing falls back to these three, and 'webhooks:preflight' says so
        // in every case rather than leaving the file looking right.
        'retryable_4xx' => [408, 425, 429],

        // How many bytes of an endpoint's response are kept on the delivery log for
        // diagnosis. Everything beyond it is read off the wire and discarded, never
        // buffered — a tenant-supplied endpoint that answers with an endless stream can
        // cost a worker its timeout, but never its memory.
        'response_capture_bytes' => 65536,

        // Opt-in standalone delivery log for the Server layer used without the
        // Platform layer. When the Platform layer runs it owns the webhook_deliveries
        // table and its full delivery lifecycle, so this stays off — enabling both
        // would double-log. Turn it on only when a consumer drives PendingWebhook /
        // WebhookSender directly and still wants a persisted, prunable record of every
        // delivery: a listener then upserts each attempt into webhook_server_deliveries
        // keyed by the message id, and rows older than 'prune_after_days' are removed by
        // the scheduled model:prune command. Off by default; nothing is created or
        // written while disabled.
        'persistence' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_SERVER_PERSISTENCE_ENABLED', false), false),
            'prune_after_days' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_PERSISTENCE_PRUNE_AFTER_DAYS'), 30),
        ],

        // Ordered delivery, for PendingWebhook::orderedBy(): deliveries to one URL under one key
        // go out one at a time, each after the one before it succeeded. The streams live in the
        // webhook_delivery_streams table, which holds only the deliveries that have not succeeded
        // yet, and the Server layer migrates it while this is on. Off by default; dispatching an
        // ordered delivery while it is off throws rather than sending out of order.
        'ordering' => [
            'enabled' => false,
        ],

        // The transactional outbox, for Pushery\Webhooks\Server\Outbox::record(): a delivery is
        // written as a row in the transaction of the change it reports and sent once that
        // transaction has committed, so the two exist together or not at all. The rows live in
        // the webhook_outbox table on the package's connection, which the Server layer migrates
        // while this is on, and the change has to run on that same connection. A queued job sends
        // each entry after its commit; the webhooks:outbox sweep, scheduled every minute, sends what
        // such a job missed and every retry that has come due.
        //
        // max_attempts ends an entry after that many failed attempts; null, the default, keeps
        // trying until the receiver takes it or refuses it for good. An entry the Platform layer
        // writes (platform.outbox) takes the tries of its delivery instead. alarm_after_hours raises
        // WebhookOutboxEntryOverdue once for an entry still not delivered after that long, and 0
        // switches the alarm off. Delivered and skipped entries are pruned after prune_after_days,
        // and so are refused and given-up entries outside a stream. In a stream, a refused or
        // given-up entry stays, because it holds its stream until it is sent again or skipped.
        //
        // queue and connection put the relay's turns on a queue of their own, so a slow endpoint of
        // another webhook does not hold the outbox up. Without a value they take webhooks.server.queue
        // and webhooks.server.connection, with every other delivery of the Server layer. The turn of
        // an entry the Platform layer writes always takes webhooks.server.queue and
        // webhooks.server.connection, where its delivery would go as a job.
        'outbox' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_SERVER_OUTBOX_ENABLED', false), false),
            'queue' => env('WEBHOOKS_SERVER_OUTBOX_QUEUE'),
            'connection' => env('WEBHOOKS_SERVER_OUTBOX_CONNECTION'),
            'max_attempts' => EnvLimit::optionalCeiling(env('WEBHOOKS_SERVER_OUTBOX_MAX_ATTEMPTS'), null),
            'alarm_after_hours' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_OUTBOX_ALARM_AFTER_HOURS'), 72, zeroSwitchesOff: true),
            'prune_after_days' => EnvLimit::ceiling(env('WEBHOOKS_SERVER_OUTBOX_PRUNE_AFTER_DAYS'), 14),
        ],

        // A payload larger than 'threshold' bytes is written to 'disk', and the delivery log keeps
        // a stub and a pointer instead. The queued job still carries the whole body it signs and
        // sends; the sending guide says what that means on SQS.
        'large_payload' => ['enabled' => false, 'threshold' => 262144, 'disk' => 's3'],
        'verify_ssl' => true,
        'horizon_tags' => true,

        // Request options of your own, added to every delivery. For keys a middleware of
        // yours reads off the request, such as the purpose an egress policy asks every
        // outbound call for: Laravel's HTTP client hands them on untouched. A key Guzzle
        // reads itself is refused, because the transport owns redirects, TLS, the response
        // sink, the timeouts, the proxy and the IP pin.
        'request_options' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Platform — catalog, validation, delivery-log lifecycle (default on)
    |--------------------------------------------------------------------------
    |
    | The management layer around the engine: the event catalog your application
    | can emit, optional payload validation, the per-endpoint circuit breaker and
    | rate limit, and the delivery-log retention window.
    |
    | The 'catalog' lists the event types dispatched with
    | Pushery\Webhooks\WebhookEvent::dispatch('type', $payload). The optional 'schema' (a
    | JSON Schema array) validates the payload before delivery when
    | 'validate_payloads' is enabled; 'example' and 'description' document the
    | shape for the management UI and your public API reference. A type without a
    | schema, and every event while 'validate_payloads' is false, passes through
    | unchecked; a mismatch throws Pushery\Webhooks\Exceptions\InvalidPayloadException,
    | and a schema that cannot be read throws Pushery\Webhooks\Exceptions\UnreadableEventSchema.
    | webhooks:preflight finds the faults that show without a payload.
    |
    | After 'circuit_breaker.threshold' consecutive final failures an endpoint is
    | disabled automatically and a Pushery\Webhooks\Events\WebhookEndpointAutoDisabled
    | event is fired; a single successful delivery resets the counter. The
    | 'rate_limit' caps how many deliveries a single subscription may enqueue per
    | minute, backed by the cache store so any driver (including 'array' in tests)
    | works. The webhook_deliveries table is range-partitioned by month: the
    | webhooks:partition-maintenance command (scheduled daily) provisions the next
    | 'partition_months_ahead' months and drops partitions older than
    | 'retention_months'.
    |
    */

    'platform' => [
        'enabled' => EnvFlag::protection(env('WEBHOOKS_PLATFORM_ENABLED', true), true),

        // The primary-key type of the models that own webhook subscriptions: 'bigint'
        // (default), 'uuid' or 'ulid', or 'text' where owners of different key types own
        // endpoints, such as an account keyed by a number beside a workspace keyed by a
        // UUID. It fixes the storage type of the denormalized owner_id column across the
        // subscriptions table, the delivery log and the dashboard rollup — the three must
        // match or the tenant join breaks — so set it
        // to match your owner models and migrate; changing it on a populated database is a
        // schema migration, not a runtime toggle. A subscription with a null (global)
        // owner works under every setting.
        'owner_key_type' => env('WEBHOOKS_OWNER_KEY_TYPE', 'bigint'),

        // A class implementing Pushery\Webhooks\Platform\Tenancy\OutboundTenantScope, for an
        // application that keeps webhook_subscriptions and webhook_deliveries in one database
        // under a row level security policy by tenant. webhooks:revoke-rotated-secrets,
        // webhooks:refresh-endpoint-health, webhooks:reencrypt, webhooks:prune-orphaned-payloads
        // and DeliveryEngineCheck then read their rows once on the connection as it is and once
        // inside the scope's run() for each tenant it lists, and the check adds its counts up.
        // webhooks:outbox reads and writes the rows of a delivery in the context of the tenant
        // whose context shows its endpoint, and sends the request outside it. Null, the default,
        // reads them on the connection as it is, which under such a policy shows no tenant's rows.
        'tenant_scope' => null,

        // The catalog also decides what may be registered. While it is empty — the shipped
        // state — it constrains nothing and a subscription may name any event type. Write
        // one and the self-service form and the operator console refuse a type it does not
        // declare, because an endpoint registered for a type nothing publishes looks
        // configured and stays silent. It does not constrain dispatch: the fan-out never
        // consults it, so an application may still emit an undocumented type. An endpoint
        // registered before a type left the catalog stays editable.
        'catalog' => [
            // 'invoice.paid' => [
            //     'description' => 'Fired when an invoice is paid in full.',
            //     'example' => ['invoice_id' => 'in_123', 'amount' => 4200],
            //     'schema' => [
            //         'type' => 'object',
            //         'required' => ['invoice_id', 'amount'],
            //         'properties' => [
            //             'invoice_id' => ['type' => 'string'],
            //             'amount' => ['type' => 'integer', 'minimum' => 1],
            //         ],
            //         'additionalProperties' => false,
            //     ],
            //     // Optional: the ability subscribing an endpoint to this type takes, on top of
            //     // what the portal or the console asks. Without it the type is not offered, and
            //     // a save that adds it is refused. A prefix wildcard covering it takes it too.
            //     'ability' => 'subscribe-to-invoice-events',
            // ],
        ],

        // Settings of your own on an endpoint, each a switch its owner turns on or off: whether
        // it receives imported events, for instance. The self-service form shows a toggle for each
        // one, SelfServiceEndpoints and Webhooks::subscribe() and updateOptions() take them by
        // name, and $endpoint->option('name') reads one, with its default where the endpoint holds
        // no value. What an option does is up to the application: the package stores it and does
        // not read it when it delivers.
        'endpoint_options' => [
            // 'imported_events' => [
            //     'type' => 'boolean',
            //     'default' => false,
            //     // A translation key or the text itself, as the form shows it.
            //     'label' => 'endpoints.options.imported_events',
            //     'hint' => 'endpoints.options.imported_events_hint',
            //     // Optional: the ability changing it takes. A reader without it does not see the
            //     // toggle, and a save that changes the option is refused.
            //     'ability' => 'receive-imported-events',
            // ],
        ],

        'validate_payloads' => false,

        'circuit_breaker' => [
            'enabled' => true,
            'threshold' => 10,

            // A hold on an endpoint whose ATTEMPTS keep failing, beside the threshold above,
            // which counts exhausted deliveries and switches the endpoint off. Off while
            // 'attempts' is null. Once on, 'attempts' failed attempts within 'window' seconds
            // hold the endpoint for 'seconds': its deliveries wait in the queue without an
            // attempt, charged to neither their tries nor their time to keep trying, and the
            // workers they would have bound serve every other endpoint. Once the hold has run
            // out one delivery goes as the probe: if it gets through the hold is lifted, if it
            // fails the endpoint is held again. The counts live in the cache store Laravel's
            // rate limiter uses, so every worker reads the same hold.
            'hold' => [
                'attempts' => EnvLimit::optionalCeiling(env('WEBHOOKS_PLATFORM_HOLD_ATTEMPTS'), null),
                'window' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_HOLD_WINDOW'), 60),
                'seconds' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_HOLD_SECONDS'), 60),
            ],
        ],

        // Prefix wildcards in a subscription's event types. Off by default (exact matching).
        // When on, a subscription may list 'order.*' and receives every event under that
        // prefix — a concrete 'order.line.added' is delivered to subscribers of
        // 'order.line.added', 'order.line.*' and 'order.*' (one prefix per dot). Each arm is
        // still an indexed JSON-containment lookup, so the fan-out stays an index scan.
        'wildcards' => false,

        // Shapes a single endpoint's traffic — it does not throw messages away. A
        // subscription over its per-minute allowance still gets its delivery-log row and
        // its delivery; the delivery is enqueued with a delay, so a burst is spread
        // across the following minutes at max_per_minute instead of arriving at once. Each
        // minute of that schedule counts what is scheduled into it, so traffic that keeps
        // arriving faster than the allowance waits longer rather than raising the rate. A
        // Pushery\Webhooks\Events\WebhookDeliveryRateLimited event fires for every delivery that
        // is deferred this way, so the shaping is visible rather than a silent gap.
        //
        // The delay is the queue's to keep. The sync connection ignores it, and an SQS queue
        // whose name ends in .fifo takes a delay only for the whole queue, never per message:
        // on either, the delivery does not wait for its slot, and the event still fires with
        // the delay it should have had.
        'rate_limit' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_PLATFORM_RATE_LIMIT_ENABLED', true), true),
            'max_per_minute' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_RATE_LIMIT_MAX_PER_MINUTE'), 60),
        ],

        // Every delivery this layer writes, a fan-out of dispatch(), dispatchTo(), a ping and a
        // redelivery, goes out through the transactional outbox of the Server layer, recorded in
        // one transaction with its row in the delivery log. A call whose push fails after the
        // commit is then sent by the outbox's sweep; without it, such a row stays pending with no
        // call behind it. Off by default, and it needs server.outbox.enabled. Each delivery keeps
        // the tries it has as a queued job, server.tries, so one that runs out of them is given up
        // and counts for the circuit breaker as it would without the outbox;
        // server.outbox.max_attempts applies to the entries of the Server layer only. A delivery
        // the rate limit holds back becomes an entry due that much later.
        'outbox' => EnvFlag::protection(env('WEBHOOKS_PLATFORM_OUTBOX', false), false),

        // A brake on the manual test ping (Webhooks::ping), which the shaping above
        // deliberately does not touch — a ping bypasses the allowance on purpose, so an
        // operator can prove an endpoint works while it is over its budget. That exemption
        // leaves the one send a human can repeat at will completely unbounded, and it goes
        // to a destination the requester chose: the SSRF guard decides where a ping may
        // land, never how often, which is the half that makes an amplifier.
        //
        // Counted per endpoint rather than per account, because that is the bound the
        // destination cares about — how often it is hit, not how many pings one account
        // made across all of its endpoints. And counted per destination host within the
        // endpoint's owner as well, because endpoint URLs are not unique: without it, one
        // owner could multiply its pings to one host by registering it again and again.
        // Over the allowance the ping is refused
        // (Pushery\Webhooks\Exceptions\TestPingThrottled), not deferred: a test send that arrives
        // two minutes later has already failed at the only thing it was for.
        //
        // Set to null to remove the brake. On by default — a deliberate behavior change. A
        // value set through env() arrives as a digit string and is read as the number.
        'test_ping' => [
            'max_per_minute' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_TEST_PING_MAX_PER_MINUTE'), 5),
        ],

        // How long an endpoint's previous signing secret keeps verifying after a
        // rotation. Both secrets sign each delivery during the window, so a consumer can
        // migrate without dropping a webhook; once it closes, the old secret is cleared
        // from the row and can never sign again. That expiry is the entire point of
        // rotating: a window that never closes revokes nothing. Set to 0 to revoke the
        // old secret the instant it is rotated away.
        'secret_rotation_window_hours' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_SECRET_ROTATION_WINDOW_HOURS'), 24, floor: 0),

        'retention_months' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_RETENTION_MONTHS'), 3),

        'partition_months_ahead' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_PARTITION_MONTHS_AHEAD'), 3),

        // Let a tenant manage its own webhook endpoints (register, edit, rotate the
        // secret, delete) rather than only an operator. Off by default. The portal
        // ships its screens: full-page Livewire panels — the endpoint list, the
        // create/edit form, the signing-secret panel, the health matrix and the
        // payload-transform editor — mounted at 'route_prefix' behind 'middleware'.
        //
        // Two things switch it on, and both are required: set 'enabled' to true and
        // register Pushery\Webhooks\Platform\SelfServicePortalServiceProvider in the host's
        // bootstrap/providers.php — it is not auto-registered. It needs livewire/livewire
        // (and pushery/wirekit to render as shipped); a host on another UI kit publishes
        // the views with --tag=webhooks-self-service-views and restyles them.
        //
        // Enabling it activates the manage-webhook-endpoints gate + the row-level
        // WebhookSubscriptionPolicy, both scoped so a tenant only ever sees the
        // endpoints it owns. 'secret_reveal_ttl' is how many seconds a freshly created
        // or rotated secret stays revealable; 'allow_delete' toggles endpoint deletion;
        // 'max_endpoints_per_tenant' caps how many a single tenant may register
        // (null = unlimited).
        //
        // 'registrations_per_minute' brakes how often one tenant may register an endpoint.
        // The cap bounds how many it ends up with; this bounds how fast it gets there, which
        // is a different question and the one an automated client asks. Counted per tenant,
        // over attempts that reach the write path — validation and authorization run first,
        // so a rejected form costs nothing against it. Set to null to remove the brake. The
        // brakes here read a digit string from env() as the number it spells.
        //
        // It is on by default, and that is a deliberate behavior change: a host doing a bulk
        // import through the portal will meet it. Bulk registration belongs on the manager
        // (Webhooks::subscribe), which is not braked at all — this is the human surface.
        //
        // 'register_routes' is for a host that wants the panels but not the portal's own
        // pages. Set it to false and the provider registers the Livewire components and
        // none of the portal's pages — no page route, no prefix, no middleware stack of its
        // own — so you can embed <livewire:webhooks.self-service.endpoint-list /> in a
        // screen you already guard, instead of the same surface gaining a second URL beside
        // it. One route stays either way: /_webhooks/webhooks-ui.js, the script the secret
        // panel's countdown runs on, which an embedded panel needs as much as the portal
        // does. The panels drop the links they can no longer resolve (the transform editor,
        // the health board, the back link) rather than failing to render, so what you get is
        // the list, the form and the secret panel, working.
        'self_service' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_SELF_SERVICE_ENABLED', false), false),
            'middleware' => ['web', 'auth'],
            'route_prefix' => 'webhooks/endpoints',
            'register_routes' => true,

            // What a refusal says when a reader lacks manage-webhook-endpoints. The gate
            // itself is not configurable and is not weakened by this: an unauthorized reader
            // is refused either way, before any panel renders and on every later interaction.
            //
            // 403 is the honest answer and the default: the surface exists, you may not have
            // it. Set 404 if your application's convention is to hide rather than to deny —
            // "real, but not yours" also confirms that this installation runs an endpoint
            // portal, which rewards guessing URLs, and a host that answers 404 everywhere
            // else wants this surface to match rather than to stand out.
            //
            // Left at 403 the original authorization exception is rethrown untouched, so an
            // installation that never sets this key behaves exactly as it always has. This is
            // the same decision as client.*.undetermined_status, for the same reason: a
            // distinguishable answer is information a prober can read too, so which one to
            // give is the host's call rather than the package's.
            //
            // Row-level ownership is a separate and already-settled question: a foreign
            // endpoint id fails not-found before its policy everywhere in this package,
            // whatever this is set to.
            'refuse_with' => 403,
            'registrations_per_minute' => 10,

            // How many deliveries one tenant may replay per minute, through the portal's
            // "send again" action. Not decoration: replaying makes the server issue an HTTP
            // request to a URL the tenant registered, so with no brake one customer holding
            // the button down is an amplifier pointed wherever they like. The SSRF guard
            // decides where a request may go; this decides how many. A non-positive value
            // switches the brake off rather than refusing every replay.
            'replays_per_minute' => 10,

            // How many times one tenant may recompute the whole health matrix per minute.
            // The portal's most expensive action by a wide margin: two queries per endpoint,
            // synchronously, in the web request, multiplied by an endpoint count that
            // max_endpoints_per_tenant leaves unbounded by default. Low on purpose — the
            // scheduled refresh does the same work in the background, so pressing the button
            // again buys nothing the next tick would not. A non-positive value switches the
            // brake off rather than refusing every recompute.
            'recomputes_per_minute' => 2,
            'secret_reveal_ttl' => EnvLimit::ceiling(env('WEBHOOKS_SELF_SERVICE_SECRET_REVEAL_TTL'), 60),
            'allow_delete' => true,
            'max_endpoints_per_tenant' => EnvLimit::optionalCeiling(env('WEBHOOKS_SELF_SERVICE_MAX_ENDPOINTS_PER_TENANT'), null, floor: 0),
        ],

        // The tenant-facing delivery list in the self-service portal.
        'deliveries' => [
            // How many days back the list reads. This is a ceiling, not merely a default:
            // the panel's windowDays property may narrow beneath it and can never reach
            // past it, because every public Livewire property is writable from the browser
            // and widening is the expensive direction.
            //
            // It exists because webhook_deliveries is range-partitioned by month — the
            // decision that makes retention a DROP PARTITION rather than a DELETE — and a
            // read with no lower bound on created_at cannot be pruned, so it visits every
            // partition there is. Nothing goes red: the page loads, it just loads with the
            // whole history in the plan, and the cost arrives with the data rather than with
            // the change. A filter with no default is not a filter, it is an offer.
            //
            // Set 0 to switch the bound off entirely, for a host that would rather pay the
            // scan than ever hide a row.
            'window_days' => EnvLimit::ceiling(env('WEBHOOKS_PLATFORM_DELIVERIES_WINDOW_DAYS'), 30, zeroSwitchesOff: true),

            // Whether the list renders the stored error text of a failed delivery.
            //
            // Off by default, and that is a decision rather than an oversight: `error` holds
            // an HTTP client's exception message and can quote back whatever the receiving
            // server wrote. On the endpoint owner's own screen that text is the answer they
            // came for; on a portal where the reader is not the party that runs the
            // receiver, it is someone else's server talking. Which of the two this
            // installation is, is the host's knowledge — so this is a config key, and the
            // panel's showErrors property can only ever decline it, never grant it.
            'show_errors' => false,
        ],

        // Endpoint health scoring. Each active endpoint earns a 0-100 health score
        // blended from its recent delivery history: the success rate, a latency
        // penalty as p95 duration approaches 'latency_budget_ms', and a penalty as
        // the consecutive-failure streak approaches 'consecutive_penalty_at'. The
        // 'weights' set each signal's share of the blend; 'thresholds' maps a score
        // onto a healthy / degraded / failing band (below the degraded cut-off is
        // failing, and no recent history at all is unknown); 'window_hours' is how
        // far back the history reads. The webhooks:refresh-endpoint-health command
        // recomputes and caches the score on demand. When 'enabled' is true a
        // finished delivery also refreshes its own endpoint's cached score
        // automatically and the same command is scheduled on the 'refresh' cadence to
        // sweep every active endpoint — so an endpoint whose traffic dries up still
        // decays to its true band instead of freezing on the last score a delivery
        // left. Off by default, so the cached columns move only when you run the
        // command. The score query itself always works regardless. 'refresh' is a
        // schedule-frequency token (everyMinute, everyFiveMinutes, everyFifteenMinutes,
        // everyThirtyMinutes, hourly, …); an unknown token falls back to fifteen
        // minutes rather than silently never running.
        'health' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_HEALTH_ENABLED', false), false),
            'refresh' => 'everyFifteenMinutes',
            'window_hours' => 24,
            'latency_budget_ms' => 2000,
            'consecutive_penalty_at' => 5,
            // When delivery-driven refresh is enabled, a busy endpoint would otherwise
            // recompute its full percentile window on every finished delivery. This
            // debounces that: the recompute is skipped when the cached score is younger
            // than this many seconds, leaning on the scheduled command for freshness.
            // Set to 0 to recompute on every finished delivery.
            'refresh_min_interval_seconds' => EnvLimit::ceiling(env('WEBHOOKS_HEALTH_REFRESH_MIN_INTERVAL_SECONDS'), 60, zeroSwitchesOff: true),
            'weights' => [
                'success' => 0.7,
                'latency' => 0.15,
                'consecutive' => 0.15,
            ],
            'thresholds' => [
                'healthy' => 90,
                'degraded' => 60,
            ],
        ],

        // Per-endpoint payload transformation and versioning. Off by default: while
        // disabled, every endpoint receives the raw event payload unchanged (today's
        // behavior). When enabled, an endpoint that carries a 'payload_version' and/or
        // a stored 'transform' receives a reshaped body — a safe, declarative mapping
        // (include / exclude / rename / rewrap, plus a stamped payload_version) applied
        // to the event data before the body is signed, so the transformed bytes are the
        // exact signed-and-sent bytes. Two endpoints subscribed to the same event with
        // different versions therefore receive different bodies. 'versions' declares
        // reusable default rule sets an endpoint can inherit by naming a version instead
        // of storing its own transform.
        'payload_versioning' => [
            'enabled' => EnvFlag::protection(env('WEBHOOKS_PAYLOAD_VERSIONING_ENABLED', false), false),
            'versions' => [
                // 'v2' => [
                //     'exclude' => ['internal_note'],
                //     'rename' => ['invoice_id' => 'id'],
                //     'rewrap' => 'data',
                // ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Client — the inbound receiving handler (default off)
    |--------------------------------------------------------------------------
    |
    | Receives, verifies and stores incoming webhooks. Off by default — an app
    | that only sends never pays for a receiver. Enable it, then declare one entry
    | per producer under 'configs' and point a route at it with the
    | Route::webhooks($url, $name) macro; the $name selects the matching entry.
    |
    | Each entry defaults to the Standard Webhooks dialect, so it verifies any
    | Standard Webhooks producer — including this package's own Server layer — out
    | of the box. Set 'scheme' => 'auto' to state that first-party intent
    | explicitly; it resolves to the same default scheme with no extra plumbing.
    | An entry whose keys are public, a 'jwks' url or a whpk_ public key as its
    | 'secret', defaults to Ed25519 instead, the one scheme that verifies with a
    | public key. Naming any other scheme for such an entry is refused, because an
    | HMAC under a key anyone can read is a signature anyone can make.
    |
    | An invalid signature responds with 'invalid_status' (401 by default), never
    | 500: a request that can never verify must not tell the sender to retry. Two
    | sources have an outcome a signature over a key at hand never has: a 'verifier'
    | whose provider callback did not answer, and a 'jwks' key set that could not be
    | fetched. Either way authenticity was never established. That is still a
    | refusal (nothing is stored), but it is the only one a retry could resolve, so
    | 'undetermined_status' can answer it separately; unset, it stays identical to
    | 'invalid_status'. The signed timestamp is checked against
    | 'tolerance_seconds' for replay protection, and a repeated 'webhook_id' is
    | de-duplicated so an at-least-once sender (including our own Server on retry)
    | is never processed twice. A signed call to a route behind the
    | VerifySignedRequest middleware is remembered while its signature could
    | still verify, and the same call a second time is answered with
    | 'replayed_status'; unset, it stays identical to 'invalid_status'.
    |
    | 'process' is either a single job class (extend
    | Pushery\Webhooks\Client\Jobs\ProcessWebhookJob — it receives the stored call and the
    | parsed envelope) or a [event-type => job class] map for per-type routing.
    | 'store_headers' controls which request headers are persisted ('*' for all, a
    | list of names, or [] for none); the names in 'redact' (plus Authorization,
    | Cookie, Proxy-Authorization and the PHP_AUTH_* pair Symfony synthesizes from a
    | Basic line, always) are masked before storage. That last group is the one worth
    | knowing about: they are not headers the producer sent, so masking Authorization
    | alone used to leave the same password in clear text beside it. Stored calls are
    | pruned after 'delete_after_days' days by the scheduled model:prune command.
    |
    | 'rate_limit' throttles a single source with a fixed window
    | (['max_attempts' => 60, 'decay_seconds' => 60]): the first counted request opens a
    | window of 'decay_seconds', at most 'max_attempts' are accepted inside it, and the
    | whole allowance returns when it closes, so up to twice the limit can arrive across
    | a window boundary. An authentic request over the limit is answered 429 with a
    | Retry-After header and is neither stored nor dispatched, while a forged one never
    | counts (verification runs first). Omit the key (or leave it null) to receive
    | without limit. 'large_payload' offloads a body
    | larger than 'threshold' bytes to the 'disk' Storage disk, keeping only a pointer
    | plus the body sha256 in the row; rehydrate the full bytes with $call->body().
    | Offloaded objects are content-addressed and are not deleted by 'delete_after_days'
    | pruning (which removes rows only) — reclaim them with a lifecycle policy on the
    | 'disk' that expires objects by last-modified age of at least 'delete_after_days';
    | every offload re-writes the object, so an object past that age is unreferenced. Or run
    | `php artisan webhooks:prune-orphaned-payloads --disk=<disk>` to reclaim from the app side.
    |
    */

    'client' => [
        'enabled' => EnvFlag::protection(env('WEBHOOKS_CLIENT_ENABLED', false), false),

        // A queued handler job carries the envelope of a delivery, its data and its payload, and that is
        // where a producer's personal data travels: a customer's name, address and mail. With this on, the
        // job is encrypted with the application key in the queue while it waits and in `failed_jobs` once
        // it gives up. A queue worker needs the same APP_KEY as the application that receives.
        'encrypt_jobs' => EnvFlag::protection(env('WEBHOOKS_CLIENT_ENCRYPT_JOBS', true), true),

        // Keep true. A middleware is prepended to the global stack so the exact received
        // bytes of a request to a receiving route are captured before any other middleware can
        // parse or re-encode the body; signature verification then runs over those bytes. A
        // request to any other address is left unread. The capture tells a receiving route by
        // the request's method and path and never reads its host, which a middleware of yours
        // may make trusted only later in the stack. Set to false only if you supply your own
        // raw-body capture — with it off the receiver verifies over the request content read at
        // processing time, which can be a re-serialized body and then silently fails to verify
        // on some producers.
        //
        // Those captured bytes are then decoded into the envelope a handler reads: JSON, or a
        // form body the producer declared as application/x-www-form-urlencoded (Mollie's shape).
        // A body neither reads is reported to the handler as unread rather than as empty —
        // $message->format->readable() — because the two are otherwise indistinguishable, and
        // acknowledging an unread delivery is what stops the producer ever repeating it.
        'raw_body_capture' => true,

        // There is deliberately no body-size limit here, and the omission is a decision rather
        // than an oversight. What bounds an incoming body is your PHP installation's
        // post_max_size; this package adds nothing on top.
        //
        // What it costs: a large delivery is stored inline in the row and carried a second time
        // in the job that goes on the queue, so on a Redis queue it is the Redis server's memory
        // too. It takes your shared secret to send one, so this is not an
        // anonymous flood -- the ordinary case is a producer attaching a document by mistake.
        //
        // Two levers, and they answer different halves. 'large_payload' below moves a big body
        // onto a disk and keeps a pointer, which fixes the storage cost without refusing
        // anything. A limit that refuses belongs in front of the route, in your own middleware,
        // because answering 413 to a producer is a policy about who may send you what. With
        // raw_body_capture on, the body of a request to a receiving route is read before that
        // middleware runs: the limit stops the signature, the row and the job, not the read. The
        // web server's own limit, such as nginx's client_max_body_size, refuses before it.
        //
        // A default here would be either too low for somebody or too high to be worth having.

        // Client names this application requires to be configured. Empty by default, so this
        // changes nothing until you fill it in.
        //
        // Everything else the preflight checks is found by reading the entries that exist, which
        // means the one fault it could never see is an entry that should exist and does not. The
        // route does not disappear with it -- routes hang on the macro, not on the entry -- so a
        // client lost to a bad merge or an unset variable leaves an endpoint that refuses every
        // delivery, and nothing says why until a producer complains.
        //
        // Only you know which clients you expect; name them here and `webhooks:preflight` will
        // report a missing one as the fault it is.
        //
        //     'expected' => ['github', 'stripe'],
        'expected' => [],

        'configs' => [
            // [
            //     'name' => 'stripe',
            //     'secret' => env('STRIPE_WEBHOOK_SECRET'),
            //     // The producer's previous secret, kept verifying while a rotation is in
            //     // flight. Without it a rotation is an outage: the producer switches, and
            //     // every delivery signed with the new secret is refused 401 until you have
            //     // deployed — with retries burning down in between. Set it to the old value
            //     // for the length of the window, then remove it.
            //     //
            //     // Both secrets verify at the same time, so the window has no gap in it:
            //     // every scheme walks the set and accepts the first that matches, current
            //     // first, so the normal case still costs one comparison. Closing the window
            //     // is therefore a decision about the producer's timeline — and it is
            //     // observable: every verified delivery fires InboundWebhookVerified naming
            //     // the secret that matched, so the window closes on evidence rather than on
            //     // a guess. Listen for matchedKeyId === SecretSet::PREVIOUS.
            //     'previous_secret' => env('STRIPE_WEBHOOK_SECRET_PREVIOUS'),
            //     'scheme' => StandardWebhooksScheme::class, // or 'auto' for first-party
            //     // Asymmetric verification: set the scheme to Ed25519Scheme and supply
            //     // the producer's public key either as a static base64 'secret'
            //     // (whpk_… / raw base64), or via a JWKS endpoint of OKP/Ed25519 keys.
            //     // A whpk_ secret or a 'jwks' url selects Ed25519 when 'scheme' is left
            //     // out. A raw base64 key does not, so name the scheme for one.
            //     // The JWKS document is fetched through the SSRF guard and cached for
            //     // 'cache_ttl' seconds. 'kid' pins one key exactly; without it the first two
            //     // keys of the document are tried, in the order the document publishes them.
            //     //
            //     // That is a statement about position rather than about age: a JWK carries no
            //     // reliable one, and RFC 7517 defines no ordering for 'keys'. With one or two
            //     // keys it makes no difference, since both are tried either way. With three or
            //     // more, everything past the second is never tried, and a delivery signed with
            //     // one of them is refused as unsigned: no error, no log, just a producer retrying
            //     // until its budget is gone. Pin 'kid' when the producer publishes more than two.
            //     'scheme' => \Pushery\Webhooks\Core\Signing\Ed25519Scheme::class,
            //     'jwks' => ['url' => env('STRIPE_JWKS_URL'), 'cache_ttl' => 3600, 'kid' => null],
            //     // Authenticity that is not a signature over the bytes — a provider API
            //     // callback (Mollie) or a cert chain (PayPal). A verifier is
            //     // container-resolved, takes precedence over 'scheme', and makes
            //     // 'secret' optional. See Pushery\Webhooks\Client\Verification\InboundVerifier.
            //     'verifier' => \App\Webhooks\MollieVerifier::class,
            //     // One route for many tenants, each signing with a secret of its own: the
            //     // resolver names the tenant the request is addressed to (a path segment,
            //     // say) and hands back its current and previous secret. It makes 'secret'
            //     // optional, stores the tenant with the delivery and keeps the same
            //     // delivery id apart per tenant. Not beside a 'verifier' or a 'jwks' url.
            //     // See Pushery\Webhooks\Client\Tenancy\InboundTenantResolver.
            //     'tenant_resolver' => \App\Webhooks\WorkspaceConnections::class,
            //     // Beside a resolver, for a 'webhook_calls' under row level security on its
            //     // tenant column: the package stores, reads back, handles and prunes each
            //     // tenant's calls inside the scope's run(), which opens a transaction and sets
            //     // the tenant's context local to it.
            //     // See Pushery\Webhooks\Client\Tenancy\InboundTenantScope.
            //     'tenant_scope' => \App\Webhooks\WorkspaceScope::class,
            //     // Header names the producer uses. Applies to any header-overridable
            //     // scheme, not just the two above — set 'signature' to bind e.g.
            //     // PlainHmacScheme to SendCloud's 'Sendcloud-Signature' from config alone,
            //     // or SecretTokenScheme to the header a producer sends its token in
            //     // (GitLab's X-Gitlab-Token is its default).
            //     // A key you omit keeps the scheme's own default (GitHub's stays
            //     // X-Hub-Signature-256); StripeScheme's header is fixed and ignores this.
            //     'signature_headers' => [
            //         'id' => 'webhook-id',
            //         'timestamp' => 'webhook-timestamp',
            //         'signature' => 'webhook-signature',
            //     ],
            //     // How PlainHmacScheme writes its digest: 'hex' (the default) or 'base64',
            //     // which Shopify and WooCommerce send. No other scheme reads it, and an entry
            //     // that names it for one is refused when the config loads.
            //     'signature_encoding' => 'hex',
            //     'tolerance_seconds' => 300,
            //     'invalid_status' => 401,
            //     // Reached by a 'verifier' whose provider callback did not answer, by a
            //     // 'tenant_resolver' that threw,
            //     // and by a 'jwks' key set that could not be fetched: a signature over
            //     // a key at hand always reaches a verdict. Unset, such a delivery is
            //     // answered exactly like a rejected one. Set it (503 is the usual
            //     // choice) to tell the sender to try again instead of to give up — the
            //     // one refusal a retry can actually resolve.
            //     'undetermined_status' => 503,
            //     // A signed call to a route behind VerifySignedRequest that already
            //     // arrived while its signature could still verify. Unset, it is
            //     // answered like a rejected one; 409 tells the caller the call went
            //     // through before. A delivery never reads it.
            //     'replayed_status' => 409,
            //     // Three swappable seams, each defaulting to the class shown. 'profile'
            //     // decides which calls are processed and stored at all (filter out the
            //     // noise a producer sends); 'response' decides what the producer gets
            //     // back on success (status, body, headers); 'model' is the Eloquent
            //     // model the received call is stored as — point it at your own (or at
            //     // Pushery\Webhooks\Search\SearchableWebhookCall) to add columns or indexing.
            //     'profile' => \Pushery\Webhooks\Client\Profiles\ProcessEverythingWebhookProfile::class,
            //     'response' => \Pushery\Webhooks\Client\Responses\DefaultRespondsTo::class,
            //     'model' => \Pushery\Webhooks\Client\Models\WebhookCall::class,
            //     'process' => \App\Jobs\HandleStripeWebhook::class,
            //     // 'process' => [
            //     //     'invoice.paid' => \App\Jobs\HandleInvoicePaid::class,
            //     //     '*'            => \App\Jobs\HandleUnknownEvent::class,
            //     // ],
            //     // Where the event type comes from — the column a stream is split on and
            //     // what 'process' routes by. Unset, it is the body's own `type`, which is
            //     // what a Standard Webhooks producer sends. Producers that name their
            //     // events elsewhere need this: GitHub puts it in X-GitHub-Event and leaves
            //     // the body carrying only `action`, so without it every delivery is logged
            //     // with an empty type and per-type routing falls to '*' every time. Same
            //     // grammar as 'dedupe_id' below.
            //     //
            //     // The header is not covered by the signature on this dialect either, so the
            //     // sender chooses the type: a captured authentic delivery resent under another
            //     // X-GitHub-Event reaches another handler in 'process'. A handler picked this way
            //     // confirms the type against the body it receives. 'webhooks:preflight' names
            //     // every source that routes on such a header.
            //     'event_type' => 'header:X-GitHub-Event',
            //     // GitHub again, and for the same reason: its delivery id is
            //     // X-GitHub-Delivery, not the 'webhook-id' header the default below reads.
            //     // It matters more here than the type does, because GitHubScheme signs no
            //     // timestamp — 'tolerance_seconds' above is never consulted for it. Without
            //     // this line the key is null, a null collides with nothing, and the producer's
            //     // own retries each store a row. 'webhooks:preflight' warns when it is missing.
            //     //
            //     // Read what it is, not what it looks like: this is retry dedupe, not a replay
            //     // boundary. The header is not covered by the signature on this dialect — the
            //     // scheme signs the body alone — so the sender chooses the key. It separates
            //     // the honest repeats of a real producer, and against somebody who captured an
            //     // authentic delivery it holds nothing: change the header, get a second row.
            //     // On a dialect with no signed timestamp there is nothing this package can do
            //     // about that, which is exactly why the distinction is written down here.
            //     // 'dedupe_id' => 'header:X-GitHub-Delivery',
            //     // 'event_type' => 'body:data.kind',
            //     // A resolver is the form GitHub actually wants, because the useful type is
            //     // the header and `action` together ('release.published'):
            //     // 'event_type' => \App\Webhooks\GitHubEventType::class, // an EventTypeResolver
            //     'store_headers' => [],
            //     'redact' => ['Authorization', 'Cookie'],
            //     // Idempotency driver. 'redis+db' (the default) runs the cache fast path
            //     // in front of the partial-unique store — one cache read absorbs a
            //     // retry storm before it reaches the database. 'db' skips the cache and
            //     // relies on the partial-unique index alone: slower under a burst, but
            //     // it needs no cache store and cannot be defeated by a cache eviction.
            //     'dedupe' => 'redis+db',
            //     // Where the idempotency key comes from. Unset = the id header (the
            //     // Standard-Webhooks default). Providers with no delivery-id header
            //     // (Stripe's evt_… is in the JSON body; Mollie's tr_… is a form field;
            //     // SendCloud sends none) need it read elsewhere, or dedupe silently
            //     // does nothing:
            //     //   'dedupe_id' => 'header:X-Delivery-Id'   // an arbitrary header
            //     //   'dedupe_id' => 'body:id'                // a dotted path into the body,
            //     //                                           // in whichever format it arrived
            //     //   'dedupe_id' => \App\Webhooks\MyDedupeKey::class // a DedupeKeyResolver
            //     //
            //     // It has to be the delivery id, not the id of the thing the delivery is about.
            //     // Stripe's 'data.object.id' is the invoice or the charge, so every event about
            //     // that object carries the same value — keyed on it, an 'invoice.payment_failed'
            //     // is a duplicate of the 'invoice.paid' before it and is acknowledged and dropped
            //     // without a trace. Stripe's delivery id is the envelope's own 'id' (evt_…),
            //     // which is what the line below reads.
            //     'dedupe_id' => 'body:id',
            //     'rate_limit' => ['max_attempts' => 60, 'decay_seconds' => 60],
            //     'large_payload' => ['enabled' => false, 'threshold' => 262144, 'disk' => 's3'],
            // ],
        ],

        'delete_after_days' => EnvLimit::ceiling(env('WEBHOOKS_CLIENT_DELETE_AFTER_DAYS'), 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard — the customer-facing observability read model (default off)
    |--------------------------------------------------------------------------
    |
    | The folded-in, opt-in analytics layer over the delivery log. It reads; it
    | records nothing. Its provider (Pushery\Webhooks\Dashboard\WebhooksDashboardServiceProvider)
    | is not auto-registered — enable 'enabled' and register the provider to boot the
    | hourly materialized view, the webhooks:refresh-metrics command and its schedule.
    | The Livewire/WireKit panels are the presentation layer on top of this read model:
    | rendering them as shipped needs livewire/livewire and pushery/wirekit (both
    | Composer suggestions), and a host on another UI kit publishes the views with
    | --tag=webhooks-dashboard-views and restyles them.
    |
    | It reads the Platform layer's delivery log (see 'source_model'), whose table is
    | migrated only while platform.enabled is true — so the dashboard requires the
    | Platform layer. A host that points 'source_model' at its own log model owns that
    | table itself.
    |
    | 'source_model' is the read surface the metrics are computed from — the delivery
    | log model — so a host that swaps in its own log model points the dashboard at it
    | here. Every query is tenant-scoped: the owner is resolved by DashboardScope, which
    | a host overrides with DashboardScope::resolveUsing(). 'windows' are the selectable
    | ranges and 'poll_interval' the panel refresh cadence.
    |
    | 'percentiles.driver' selects the latency-percentile strategy. 'live' (Tier 1,
    | the default) computes percentile_cont over the raw rows in the bounded window,
    | accurate on stock PostgreSQL to low millions of rows per tenant and needing no
    | extension. 'tdigest' (Tier 2) is the high-volume path: it stores a per-bucket
    | latency t-digest in the hourly rollup and merges those digests across the window
    | with the extension's tdigest(tdigest) aggregate in O(buckets). It requires the
    | PostgreSQL tdigest extension — install it once (CREATE EXTENSION tdigest;) and
    | re-run the dashboard migrations so the rollup gains its latency_digest column;
    | selecting 'tdigest' without the extension raises one clear, actionable error
    | rather than a cryptic SQL failure.
    | 'metrics.refresh' is the materialized-view refresh cadence.
    |
    | 'expose_json_api' (default false) adds a read-only JSON metrics endpoint serving
    | the same read model the panels render, so a host can drive its own charts, status
    | page or alerting from the dashboard's numbers. It mounts at 'api_path' under the
    | dashboard 'prefix' (GET /webhooks/api/metrics by default, route name
    | webhooks.dashboard.metrics), behind the same 'middleware' and the same
    | view-webhook-dashboard gate as the page, scoped to the acting tenant. It takes a
    | ?window= from 'windows' (an unsupported one is a 422) and returns aggregates only —
    | the KPI counts, the retry rate, the latency percentiles, the hourly buckets and the
    | busiest event types. No delivery rows, payloads, headers or secrets are exposed.
    | While the flag is false the route is not registered at all.
    |
    | Every request computes live percentiles over the window it asks for, up to 30 days
    | of raw rows, so the endpoint carries a brake of its own: 'api_max_per_minute'
    | requests per minute and caller (default 60, WEBHOOKS_DASHBOARD_API_MAX_PER_MINUTE).
    | It sits on the endpoint's route rather than in 'middleware', where a throttle would
    | brake the panels' own requests as well. 0 switches it off, for a host that throttles
    | the path itself.
    |
    */

    'dashboard' => [
        // Requires the Platform layer: the dashboard reads Platform's delivery log
        // (see 'source_model'), whose table exists only while platform.enabled is true.
        'enabled' => EnvFlag::protection(env('WEBHOOKS_DASHBOARD_ENABLED', false), false),
        'prefix' => 'webhooks',
        'middleware' => ['web', 'auth', 'can:view-webhook-dashboard'],
        // Operator mode: read the global, owner-less endpoints (subscriptions registered with
        // a null owner) instead of scoping to the acting tenant. Turn this on for a single
        // operator dashboard over your own global endpoints; leave it off (the default) for a
        // per-tenant customer dashboard. It shows global rows to everyone the
        // view-webhook-dashboard gate admits, so gate that ability to operators.
        'operator' => EnvFlag::protection(env('WEBHOOKS_DASHBOARD_OPERATOR', false), false),

        'deliveries' => [
            // How many days back the delivery table reads. A ceiling, not merely a default:
            // the panel's windowDays property may narrow beneath it and can never reach past
            // it, because a public Livewire property is writable from the browser and
            // widening is the expensive direction.
            //
            // webhook_deliveries is range-partitioned by month, and a read with no lower
            // bound on created_at cannot be pruned — so it visits every partition, on every
            // render of a screen that stays open all day. Set 0 to switch the bound off.
            'window_days' => EnvLimit::ceiling(env('WEBHOOKS_DASHBOARD_DELIVERIES_WINDOW_DAYS'), 30, zeroSwitchesOff: true),
        ],
        // Cross-tenant operator mode: read every delivery, owner-less and tenant-owned alike.
        // This is the support/console view — "what did we send to this customer's endpoint?" —
        // and it is deliberately not part of 'operator' above: seeing the global endpoints and
        // seeing every tenant's private history are different permission levels, and rolling
        // them together would silently widen every existing operator dashboard on upgrade.
        //
        // It takes precedence over 'operator' when both are on, and it is gated by its own
        // ability (below) on top of the route's view-webhook-dashboard middleware. If that
        // ability is defined and the acting user fails it, the dashboard denies the request
        // rather than falling back to a narrower scope without saying so — a support screen that
        // silently shrinks to the handful of owner-less rows is the failure this exists to
        // prevent, and it shows no error while doing it.
        'all_tenants' => EnvFlag::protection(env('WEBHOOKS_DASHBOARD_ALL_TENANTS', false), false),
        // The ability guarding cross-tenant reads. Required while 'all_tenants' is on: leave it
        // undefined and the dashboard refuses to load rather than reading every tenant's data.
        // Operator mode can default open because it shows only your own owner-less rows; this
        // shows every customer's, behind an ability a per-tenant dashboard grants broadly. To
        // deliberately run with no second gate, define it as always-true — explicit and
        // greppable, unlike an absence.
        //
        // It opens reading only. Replaying a delivery in this mode sends it again to another
        // customer's endpoint, so it needs the 'webhooks.manage' ability defined and granted;
        // left undefined, the replay is refused here, where the per-tenant dashboard allows it.
        'all_tenants_ability' => env('WEBHOOKS_DASHBOARD_ALL_TENANTS_ABILITY', 'view-all-tenant-webhooks'),
        // The delivery body, which is a different permission level from the delivery log.
        // The drawer renders the stored request body, and in a real integration that body is
        // the business record itself — the order, the customer, the shipping address — next
        // to a copy button. Gating it with the same ability as the log would mean "may see
        // that a delivery failed" implies "may see whose order it was".
        //
        // So the body has its own ability, and it fails closed: full values only when
        // 'ability' is defined and the acting user passes it. That direction matters because
        // view-webhook-dashboard is an ability a per-tenant dashboard necessarily grants
        // broadly — every customer needs it for their own deliveries — so defaulting the body
        // open would hand it to everyone that admits. To deliberately show every body to every
        // dashboard user, define the ability as always-true: explicit and greppable, unlike
        // an absence.
        //
        // 'denied' is what a denied read shows: 'redacted' (default) keeps the structure and
        // replaces every value with its type, which is what debugging actually needs. A key
        // stays while it reads as a field name and becomes [key 1], [key 2], … when it reads as
        // data, such as an email address or an account number. 'hidden' shows nothing but the
        // notice. Either way the drawer says why, because a panel that
        // stops after its heading reads as a bug and invites the guard's removal.
        // Anything other than those two tokens is read as 'hidden' — a typo in a security
        // setting must not be the permissive reading.
        'payload' => [
            'ability' => env('WEBHOOKS_DASHBOARD_PAYLOAD_ABILITY', 'view-webhook-payload'),
            'denied' => env('WEBHOOKS_DASHBOARD_PAYLOAD_DENIED', 'redacted'),
        ],
        'source_model' => WebhookDelivery::class,
        // The zone the dashboard, the delivery log and the endpoint panel of the self-service
        // portal render timestamps in, which is a different question from the zone they are
        // stored or read in. Null (the default) changes nothing: every
        // value stays in app.timezone, and the absolute format ends in `z` so the reader can
        // see which clock they are being shown.
        //
        // Set it when app.timezone is not the right display zone — which in a multi-tenant
        // back-office it usually is not: UTC is right for storage and wrong for the operator
        // reading the delivery log, and there is no single value the application could set
        // that is correct for every reader. Labeling the offset only tells them to do the
        // arithmetic themselves, on the one surface where they compare against their own
        // records.
        //
        //     'timezone' => 'Europe/Berlin',              // one operator, or one tenant
        //     'timezone' => TenantDisplayZone::class,     // resolved per render
        //
        // The class form must implement Pushery\Webhooks\Dashboard\DashboardTimezoneResolver
        // — the same "the host decides, the package asks" shape as the payload seam above. A
        // zone identifier the runtime does not know falls back to the application zone rather
        // than throwing: a typo in a display setting must not take a dashboard down, and the
        // `z` in the format means the fallback names itself instead of showing a plausible
        // wrong number. A class that does not implement the contract does throw — that is
        // wiring, not a typo.
        'timezone' => env('WEBHOOKS_DASHBOARD_TIMEZONE'),
        'windows' => ['24h', '7d', '30d'],
        'poll_interval' => '30s',
        'percentiles' => [
            'driver' => 'live',
        ],
        // How often webhooks:refresh-metrics rebuilds the hourly rollup, as a schedule-frequency
        // token. Each run recomputes the full 35 days the dashboard reads, so its cost grows with
        // the deliveries in that window rather than with what changed since the last run. The
        // dashboard guide lists what a run costs; a slower token trades freshness for load.
        'metrics' => [
            'refresh' => 'everyFiveMinutes',
        ],
        'expose_json_api' => false,
        'api_path' => 'api/metrics',
        'api_max_per_minute' => EnvLimit::ceiling(env('WEBHOOKS_DASHBOARD_API_MAX_PER_MINUTE'), 60, zeroSwitchesOff: true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pulse — the internal-ops delivery monitor (default off)
    |--------------------------------------------------------------------------
    |
    | A single-view, gated Laravel Pulse card for your engineers — throughput,
    | failure rate and latency of outbound deliveries, broken down by event type.
    | This is the internal monitor, distinct from the multi-tenant customer
    | dashboard above: it reuses Pulse's own sampling and aggregation rather than
    | the dashboard's materialized view.
    |
    | Strictly opt-in and off by default. Its provider
    | (Pushery\Webhooks\Pulse\WebhookPulseServiceProvider) is not auto-registered: register
    | it in a host app, set 'enabled' to true, and require laravel/pulse (a Composer
    | suggestion). With any of those absent nothing boots — the recorder never
    | listens and the card is never registered. Once enabled, add the card to the
    | Pulse dashboard with <livewire:webhooks.pulse.deliveries />.
    |
    */

    'pulse' => [
        'enabled' => EnvFlag::protection(env('WEBHOOKS_PULSE_ENABLED', false), false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Search — optional full-text index over the logs (default off)
    |--------------------------------------------------------------------------
    |
    | Makes the outbound delivery log and the inbound call log optionally
    | searchable through Laravel Scout. Off by default and adds no dependency:
    | laravel/scout is a Composer suggestion, so nothing is indexed and no engine
    | is contacted until a host installs Scout and sets 'enabled' to true. Use the
    | ready-made Pushery\Webhooks\Search\SearchableWebhookDelivery / SearchableWebhookCall
    | models (point dashboard.source_model and a client config's 'model' at them),
    | or apply the Pushery\Webhooks\Search\SearchableDelivery / SearchableCall trait to your
    | own model. While 'enabled' is false the models report shouldBeSearchable() as
    | false, so no row is ever written to an index.
    |
    | Only queryable, non-sensitive fields are indexed — the event type, the
    | endpoint URL without its userinfo and query (outbound) or source (inbound),
    | the status, the owner/tenant id, the timestamp, and a short payload excerpt
    | capped at 'payload_excerpt_chars' characters. A payload offloaded to a
    | Storage disk is never indexed verbatim; its excerpt is left empty so the
    | large body is never copied into the index.
    |
    | The search engine is Scout's own setting, not one of ours: pick it in
    | config/scout.php ('database' needs no extra service; 'meilisearch' needs a running
    | Meilisearch plus MEILISEARCH_HOST / MEILISEARCH_KEY). For strict multi-tenant
    | isolation, always constrain a query by the owner/tenant column — the shipped
    | searchFor* helpers do this.
    |
    */

    'search' => [
        'enabled' => EnvFlag::protection(env('WEBHOOKS_SEARCH_ENABLED', false), false),

        // Whether the delivery body is copied into the index. Off, and off is the only
        // safe default, because an index is not a screen.
        //
        // The payload is governed on every screen by the `view-webhook-payload` ability:
        // without it a reader sees the shape ([string], [int]) and not the customer's
        // email. That decision is made per request, against the person looking. An index
        // has no request and no person — it is one shared artifact, queried by everyone
        // who can query it and retained by a system whose backups and access control
        // nobody reviewed for this. So the ability cannot govern it, and pretending it
        // could is how the redacted screen and the unredacted index ended up side by side.
        //
        // Turn it on only where the index is as protected as the database it mirrors, and
        // read `security.md` first. With it off the index still carries everything a
        // search actually needs: event type, url, status, the owner pair and the timestamp.
        'index_payload' => EnvFlag::protection(env('WEBHOOKS_SEARCH_INDEX_PAYLOAD', false), false),

        'payload_excerpt_chars' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenTelemetry — optional delivery tracing seam (default off)
    |--------------------------------------------------------------------------
    |
    | A dependency-free seam for emitting an OpenTelemetry span per finished
    | delivery. Off by default and pulls in no tracing SDK: the default
    | Pushery\Webhooks\Server\Telemetry\SpanEmitter binding is a no-op, so with 'enabled'
    | false nothing is emitted and no collector is needed. To use it, bind your own
    | SpanEmitter implementation (forwarding Pushery\Webhooks\Server\Telemetry\DeliverySpanAttributes
    | to your OpenTelemetry tracer) and set 'enabled' to true; a listener then maps
    | each succeeded / finally-failed delivery to a span name plus attributes (event
    | type, status, duration, attempt, HTTP status code) and hands it to your emitter.
    |
    */

    'otel' => [
        'enabled' => EnvFlag::protection(env('WEBHOOKS_OTEL_ENABLED', false), false),
    ],

    /*
    |--------------------------------------------------------------------------
    | UI — presentation of the package's own full-page screens
    |--------------------------------------------------------------------------
    |
    | These settings govern the two layouts the package ships itself: the dashboard and
    | the self-service endpoint portal. They do not touch the publishable stubs, which
    | render inside the host's own layout.
    |
    | 'theme' picks the color scheme those layouts render in. WireKit's dark tokens live
    | behind a 'dark' class on the document root and never switch on the operating
    | system's preference by themselves — and because these are the package's layouts,
    | the host has no place to put that class. So the layout puts it there:
    |
    |   'auto'  (default) — mirror the reader's system preference, and keep mirroring it
    |                       when they change it. Emits a tiny inline head script so a
    |                       dark-mode reader never sees a white flash.
    |   'light'           — always light. No class, no inline script.
    |   'dark'            — always dark. The class is rendered server-side.
    |
    | Pinning the theme is also the escape hatch under a strict Content-Security-Policy:
    | only 'auto' emits an inline script at all. If you keep 'auto' under a strict CSP, add
    | UiTheme::cspHash() to your policy's script-src: the script is a constant, so its hash
    | still matches after wire:navigate and on a cached page, where a nonce does not. A nonce
    | works on a page loaded in full: a static string in 'csp_nonce' below, or, for a
    | per-request nonce, register one from a service provider with
    | UiTheme::resolveNonceUsing(fn () => Vite::cspNonce()). Do not put a closure in 'csp_nonce':
    | a closure in config makes `php artisan config:cache` throw.
    |
    | The Tailwind utilities these screens are built from are compiled by your app's
    | build — the "Styling the UI" guide at
    | https://docs.pushery.com/webhooks-for-laravel/guides/styling-the-ui names the two
    | source globs it needs. The package ships no compiled stylesheet. If your app has
    | its own Vite pipeline, point 'assets' at a Blade partial that emits it (e.g.
    | @vite([...])) and the package layouts @include it in <head> — so the shipped
    | screens load your compiled CSS/JS without you having to publish and fork the
    | layout.
    |
    */

    'ui' => [
        'theme' => env('WEBHOOKS_UI_THEME', 'auto'),

        // Which rendering of the two operator screens you get: 'auto', 'wirekit' or 'plain'.
        //
        // The package ships both — neutral Tailwind markup and pushery/wirekit markup — and
        // 'auto' picks the WireKit one when WireKit is registered in your app. No publish, no
        // copy to keep in step. There is no version setting because composer.json already
        // refuses a WireKit below the tested floor, so a resolvable install is a tested one.
        //
        // A view you published always wins over this, whichever tag you published it with:
        // both land at resources/views/vendor/webhooks/livewire, and that is still the way to
        // make real changes rather than only to choose a style.
        'variant' => env('WEBHOOKS_UI_VARIANT', 'auto'),

        // A Blade view rendered into the package layouts' <head> — your @vite tags (or any
        // <link>/<script>) so the shipped screens use your asset pipeline. Null renders nothing.
        'assets' => null,

        // Nonce for the inline theme script under a strict CSP: a static string, or null (no
        // nonce — fine without a CSP). For a per-request nonce, register a resolver from a
        // service provider instead — UiTheme::resolveNonceUsing(fn () => Vite::cspNonce()) —
        // not a closure here: a closure in config makes `php artisan config:cache` throw.
        'csp_nonce' => null,

        // The WireKit surface the shipped screens draw their secondary actions with: the two
        // operator screens, the self-service panels and the dashboard alike. 'filled' gives each
        // such action a fill in the neutral intent, and a destructive one in the danger intent, so
        // it reads as a button beside the primary one without competing with it. 'outline' draws a
        // border only, the default from 3.20.0 to 3.30.0; 'ghost' draws neither border nor fill,
        // the default before that, and beside a label with no icon it reads as plain text. Any
        // other surface WireKit knows works here as well.
        //
        // One button is not read from here, because it is not a secondary action: the
        // active/inactive toggle in the endpoint list draws 'ghost' as the off half of a two-state
        // control. That ghost is a state rather than a rank, and following this key would make
        // "disabled" look like every other button on the row.
        'secondary_surface' => 'filled',

        // A `data-*` attribute put on every element that shows a plaintext signing secret: the
        // current and the previous one in the secret panel, and the new one the operator console
        // shows after a registration or a rotation. A screenshot redactor can then blank the
        // secret while the heading, the notice and the buttons stay readable. For
        // visual-feedback that is `data-visual-feedback-redact`. Null, the default, marks nothing,
        // and a name that is not `data-*` marks nothing either.
        'sensitive_attribute' => env('WEBHOOKS_UI_SENSITIVE_ATTRIBUTE'),

        // The heading level of each full-page screen's title: the dashboard, the portal, the
        // health board and the transform editor. 1 by default, because on a page of its own the
        // title is the document's heading.
        //
        // 2 is for a host whose layout carries its own h1, visible or not; under it the screen's
        // title is the page's first section. Any other value is ignored in favor of 1, because a
        // title further down would sit below a heading nothing on the page provides.
        'page_heading_level' => 1,

        // The icon each row action in the self-service endpoint list carries, as a semantic
        // WireKit alias. Set an entry to null to drop that one icon; set the whole key to an
        // empty array for the label-only list this package shipped before 3.4.0.
        //
        // Icons are here because the surface above cannot fix a row on its own: 'ghost' reads as
        // a text link mainly for want of anything else to read, and a tinted surface with no icon
        // trades one flat row for another. Every alias below is one all four WireKit icon presets
        // carry (heroicons, lucide, phosphor, tabler), so this default resolves whichever preset
        // the host has configured -- a host naming its own alias is on the hook for that.
        //
        // 'delete_confirm' is the button that confirms the deletion inside the dialog, the one
        // action on the list that cannot be taken back. It drew no icon at all while the button
        // that only opens the dialog drew one. It is deliberately not set below: unset, it
        // follows 'delete', so both buttons of one deletion carry the same symbol whatever the
        // row uses. A value shipped here would be merged into every published config that lacks
        // the key and win over the 'delete' it names. Add it to give the confirmation a symbol
        // of its own; null drops it.
        'row_action_icons' => [
            'ping' => 'send',
            'secret' => 'key',
            'edit' => 'edit',
            'transform' => 'sliders',
            'delete' => 'trash',

            // The last three are the operator console's row, which drew no icons at all while the
            // self-service list beside it drew one per action. It reads the same block on purpose:
            // two screens of one package disagreeing about whether a row action carries a symbol is
            // a difference a reader notices and cannot explain, and a second key set would be a
            // second place to keep in step. 'enable' and 'disable' are read by both rows.
            //
            // 'enable' and 'disable' are two keys rather than one 'toggle', because that button is
            // two actions wearing one position -- its visible word already switches -- and a host
            // who wants one symbol for starting and another for stopping should not have to publish
            // the view to say so.
            //
            // 'rotate_secret_confirm' is not set either, for the same reason, and follows
            // 'rotate_secret' exactly as 'delete_confirm' follows 'delete', so both buttons of
            // one rotation carry the same symbol. Add it for a symbol of its own; null drops it.
            'enable' => 'play',
            'disable' => 'pause',
            'rotate_secret' => 'refresh',
        ],

        // The HTTP status a refused operator action answers with. 403 is what this console
        // has always sent and stays the default; nothing changes for a host that leaves it.
        //
        // 404 is for a host whose admin area is deliberately unfindable. There 403 is a
        // disclosure -- it says something is here and you may not have it -- while 404 says
        // nothing at all, and such a host wants every surface answering the same way rather
        // than one imported console breaking the pattern.
        //
        // Only a client- or server-error status is honored; anything else leaves the refusal
        // exactly as it was, because a refusal that answered 200 would read as success to
        // every caller and would be a far worse outcome than an ignored setting.
        'refusal_status' => 403,

        'deliveries' => [
            // How far back the operator delivery log opens, in days. A DEFAULT, not a ceiling:
            // the reader sees the date in the From field and can clear it, and on this screen
            // that is the point — it is the operator's own console, and an operator sometimes
            // has to look further back than a month.
            //
            // It matters because webhook_deliveries is range-partitioned by month, so a query
            // with no lower bound on created_at cannot be pruned and reads every partition
            // there is. Nothing goes red when that happens: the page loads, and on a young
            // installation it is fast. The cost arrives with the data, months later, looking
            // like a database problem rather than a missing default.
            //
            // The two tenant-facing lists work the other way round and keep their ceilings
            // (platform.deliveries.window_days, dashboard.deliveries.window_days): their
            // properties are writable from the browser by whoever is looking, so there the
            // bound may only ever be narrowed. Here it may be opened, deliberately.
            //
            // 0 switches the default off and opens the log unbounded on first render.
            'default_window_days' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Operator console
    |--------------------------------------------------------------------------
    |
    | The two publishable operator components (Pushery\Webhooks\Livewire\SubscriptionManager
    | and Pushery\Webhooks\Livewire\DeliveryLog, registered by WebhooksUiServiceProvider).
    | They are unscoped by design: they read and mutate every tenant's endpoints and
    | deliveries, which is what an operator screen is for and exactly what a customer
    | may never see. They must be embedded behind an operator-only gate of your own.
    |
    | 'ability' adds a check on each action, which is a different assurance from the
    | page gate you already put in front of them, not a duplicate of it. A page gate
    | decides who receives a Livewire snapshot; every interaction after that is a
    | separate request to Livewire's own endpoint. So a capability revoked mid-session
    | keeps working until the reader reloads — and if you ever embed a component in a
    | second place, it inherits that page's gate rather than the original one.
    |
    | Null is the default and means today's behavior exactly: no per-action check, the
    | page gate is the only guard. Set it to an ability name and all seven gated actions
    | authorize against it — create, edit, toggle, rotate, delete, redeliver, ping, the
    | same list this block names again further down. The action name is passed to the
    | gate as its argument, so one ability can answer differently per action:
    |
    |     Gate::define('webhooks.operate', fn ($user, string $action) => match ($action) {
    |         'delete' => $user->isAdmin(),
    |         default  => $user->isOperator(),
    |     });
    |
    | For a rule no ability can express, override authorizeAction() in a subclass of
    | either component instead — the same seam, one level lower. Both components are
    | non-final so that override is actually reachable; until v2.0.1 they were not, which
    | made this sentence describe something the language forbids.
    |
    | This must name an ability you declared with Gate::define(), not a permission name from a
    | package that resolves permissions through its own Gate::before hook. Such a hook
    | conventionally reads the first positional gate argument as a guard name and shifts it off:
    |
    |     if (is_string($args[0] ?? null) && ! class_exists($args[0])) {
    |         $guard = array_shift($args);
    |     }
    |
    | The action name travels in exactly that position, so 'create' becomes the guard,
    | the permission lookup asks for a guard nobody defined, the hook declines to decide,
    | and the check falls through to an ability that does not exist — a deny. The console
    | then refuses every action to every operator, including the one the permission was
    | granted to, and it refuses silently: nothing throws, nothing is logged, the form
    | just does nothing.
    |
    | That failure is invisible to the obvious test: a surface that denies everything looks
    | exactly like a surface that is well guarded. Only a positive test, one asserting that a
    | permitted operator really can act, tells the two apart, and that is the test people
    | rarely write.
    |
    | 'abilities' is the way past that, and it is the key a permission-based host wants.
    | It names an ability per action, and an ability that comes from it is authorized
    | alone — nothing travels in the slot the hook reads as a guard, so a permission name
    | works as itself:
    |
    |     'abilities' => ['*' => 'manage webhooks'],           // one permission, every action
    |     'abilities' => [                                     // or one per action
    |         '*'      => 'manage webhooks',
    |         'delete' => 'delete webhooks',
    |     ],
    |
    | '*' is the catch-all and the exact action wins over it, so you can hold the console
    | at one capability and lift just the destructive one. The actions are: create, edit,
    | toggle, rotate, delete, redeliver, ping. An entry that is not a non-empty string is
    | ignored, as if it were not there: an unusable exact entry leaves its action under '*',
    | and an unusable '*' falls through to 'ability' rather than denying. A half-written map
    | must not become a console that refuses everything, which is the failure this seam
    | exists to end, and it must not lift the check '*' holds either.
    |
    | 'view' is the one entry the map answers for reading, and only by name: neither '*' nor
    | 'ability' reaches it, because both were only ever asked about actions and a host may hold
    | operators who read and never act. Named, the console asks it on every request, the first
    | render and each filter, page turn and refresh after it, so a reader whose capability was
    | revoked is refused on the next one instead of reading on in the open tab:
    |
    |     'abilities' => ['view' => 'view webhooks', '*' => 'manage webhooks'],
    |
    | Your page gate cannot do that unless Livewire re-applies it. Only persistent middleware runs
    | on Livewire's own endpoint. Its default list holds `auth` and `can:` beside a few
    | authentication middlewares of other packages, and no gate middleware you write. Gate the
    | page with `can:`, or register your own middleware with Livewire::addPersistentMiddleware().
    |
    | Both keys may be set: the map answers where it names an action (or has '*'), and
    | 'ability' answers everywhere else, with its argument and its behavior unchanged.
    |
    | If you would rather not touch the config shape, the older one-line workaround still
    | works. Declare an ability that asks the permission itself and point 'ability' at
    | that; a closure declared as fn ($user) => … ignores an argument it does not accept,
    | which makes the action name harmless:
    |
    |     Gate::define('webhooks.operate', fn ($user) => $user->can('manage webhooks'));
    |
    */

    'admin' => [
        'ability' => null,

        'abilities' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Replacing the package's models
    |--------------------------------------------------------------------------
    |
    | A host that needs its own relations, scopes or casts on a subscription, delivery or call
    | row subclasses the model and maps it here, keyed by the package class. The package then
    | uses the subclass on every path: every query, every row it writes, and the relations
    | between its models.
    |
    | This is the DEFAULT. The two settings that name a model for one purpose still win for that
    | purpose: a client entry's own 'model' for the calls that entry stores, and
    | 'dashboard.source_model' for what the dashboard reads. Two maintenance readers look past
    | all of them and read the tables themselves — the orphaned-payload sweep and
    | `webhooks:import-calls --dry-run` — because a scope on a subclass would hide rows from a
    | check that has to see every one.
    |
    | A class that does not exist, or does not extend the package class, is ignored and the
    | package class is used instead.
    |
    */

    'models' => [
        // \Pushery\Webhooks\Models\WebhookSubscription::class => \App\Models\WebhookSubscription::class,
        // \Pushery\Webhooks\Models\WebhookDelivery::class => \App\Models\WebhookDelivery::class,
        // \Pushery\Webhooks\Server\Models\WebhookServerDelivery::class => \App\Models\WebhookServerDelivery::class,
        // \Pushery\Webhooks\Server\Models\WebhookOutboxEntry::class => \App\Models\WebhookOutboxEntry::class,
        // \Pushery\Webhooks\Client\Models\WebhookCall::class => \App\Models\WebhookCall::class,
    ],

];
