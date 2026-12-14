<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Support;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Pushery\Webhooks\Console\PreflightCommand;
use Pushery\Webhooks\Core\Http\RequestOptions;
use Pushery\Webhooks\Core\Signing\Ed25519Scheme;
use Pushery\Webhooks\Core\Signing\SignatureScheme;
use Pushery\Webhooks\Core\Signing\StandardWebhooksScheme;
use Pushery\Webhooks\Server\Backoff\BackoffStrategy;
use Pushery\Webhooks\Server\Backoff\ExponentialWithJitter;
use Pushery\Webhooks\Server\Exceptions\MissingSigningKey;
use Pushery\Webhooks\Server\Exceptions\UnknownSignatureScheme;
use Throwable;

/**
 * Typed reader over the package configuration, so the rest of the code never juggles mixed
 * config values. Every accessor carries the same default as config/webhooks.php, so a nested key
 * can never be undefined here.
 *
 * That default is not about `mergeConfigFrom`, which this package does not use:
 * {@see MergesPackageConfig} merges through {@see ConfigMerge::tree()}, a recursive merge that
 * leaves no nested key missing.
 *
 * They are not, and the reason is a different one: a host running a stale config cache is served
 * the array it cached, not a freshly merged tree. Nothing re-merges for them until they clear it.
 * So the default in each accessor is what stands between such a host and a null — and where that
 * null would switch a safety brake off rather than merely blank a value, it matches the shipped
 * file exactly.
 *
 * @internal
 */
final class Settings
{
    public function tries(): int
    {
        return Config::integer('webhooks.server.tries', 3);
    }

    public function timeout(): int
    {
        return Config::integer('webhooks.server.timeout', 5);
    }

    /**
     * How long a delivery keeps being retried instead of a number of tries, in seconds, or null where the tries
     * decide. A digit string counts as the number it writes; anything below a second is no time at all.
     */
    public function retryForSeconds(): ?int
    {
        $seconds = Config::get('webhooks.server.retry_for_seconds');

        if (is_numeric($seconds) && (int) $seconds >= 1) {
            return (int) $seconds;
        }

        return null;
    }

    /**
     * The request options a host adds to every delivery, `webhooks.server.request_options`, once
     * every key is one a host may add.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when a key is one the transport owns
     */
    public function requestOptions(): array
    {
        return RequestOptions::addable(Config::array('webhooks.server.request_options', []));
    }

    /**
     * The connect-phase timeout of an outbound delivery, in seconds.
     */
    public function connectTimeout(): int
    {
        return Config::integer('webhooks.server.connect_timeout', 3);
    }

    /**
     * The HTTP verb every delivery is sent with (post unless a host changes it).
     */
    public function httpVerb(): string
    {
        return strtolower(Config::string('webhooks.server.http_verb', 'post'));
    }

    /**
     * The configured retry schedule: exponential with full jitter, from the base
     * delay up to the cap. A call may swap in its own strategy per delivery.
     */
    public function backoffStrategy(): BackoffStrategy
    {
        return new ExponentialWithJitter(
            baseSeconds: Config::integer('webhooks.server.backoff.base', 10),
            capSeconds: Config::integer('webhooks.server.backoff.cap', 900),
            retryAfterCapSeconds: $this->retryAfterCap(),
        );
    }

    /**
     * The longest Retry-After wait the queue can hold a delivery job for: a deferral dispatches
     * a fresh job with that delay, and SQS delays a message by at most 15 minutes. Separate
     * from the jitter cap on purpose: that one shapes the schedule of ordinary retries, while
     * an endpoint's rate-limit window is routinely much longer.
     */
    public function retryAfterCap(): int
    {
        return Config::integer('webhooks.server.backoff.retry_after_cap', 900);
    }

    /**
     * The 4xx status codes that stay retryable while `no_retry_on_4xx` is on.
     *
     * Values are read leniently on purpose. The only realistic way a string reaches this list is
     * a host building it from an environment variable — `explode(',', env('...'))` yields
     * `['408', '425', '429']` — and dropping those left the classifier with an empty list, which
     * it reads as the deliberate statement "no 4xx is retryable" rather than as a fallback. The
     * host who wrote the three most retryable codes into their config got the exact opposite of
     * what they asked for: a 429 became a final failure, the Retry-After path was never entered,
     * and every one of those failures counted against the circuit breaker.
     *
     * @return list<int>
     */
    public function retryable4xx(): array
    {
        [$codes, $faults] = $this->parseRetryable4xx();
        unset($faults);

        return $codes;
    }

    /**
     * What was unusable in that list, as advisory lines for the preflight.
     *
     * The lenient read above fixes the common case and hides the rest, which would trade one
     * silence for another: a value nothing can make sense of is still dropped, and a list of
     * nothing but those still falls back to the default. Both are the host's mistake to see.
     *
     * @return list<string>
     */
    public function retryable4xxFaults(): array
    {
        [$codes, $faults] = $this->parseRetryable4xx();
        unset($codes);

        return $faults;
    }

    /**
     * @return array{0: list<int>, 1: list<string>}
     */
    private function parseRetryable4xx(): array
    {
        $default = [408, 425, 429];
        $configured = Config::array('webhooks.server.retryable_4xx', $default);

        $codes = [];
        $unusable = [];
        $inert = [];

        foreach ($configured as $value) {
            if (is_int($value)) {
                $code = $value;
            } elseif (is_string($value) && trim($value) !== '' && trim($value) === (string) (int) trim($value)) {
                // Exact round-trip, not is_numeric(): that also accepts '4.5e2' and ' 429abc'
                // under a loose cast, and a status code read out of either is a guess.
                $code = (int) trim($value);
            } else {
                $unusable[] = get_debug_type($value).' '.json_encode($value);

                continue;
            }

            // Kept, not dropped: the classifier only consults this list for a 4xx, so an entry
            // outside the range is already inert and removing it would change nothing. What it
            // needs is to be said — a host who wrote 503 here is waiting for a retry that the
            // list was never going to produce.
            if ($code < 400 || $code > 499) {
                $inert[] = $code;
            }

            $codes[] = $code;
        }

        $faults = [];

        if ($unusable !== []) {
            $faults[] = sprintf(
                'webhooks.server.retryable_4xx: %d entr%s could not be read as a status code and '
                .'%s ignored (%s). Write them as integers or as plain digit strings.',
                count($unusable),
                count($unusable) === 1 ? 'y' : 'ies',
                count($unusable) === 1 ? 'was' : 'were',
                implode(', ', $unusable),
            );
        }

        if ($inert !== []) {
            $faults[] = sprintf(
                'webhooks.server.retryable_4xx: %s outside the 4xx range, so %s never consulted — '
                .'this list only decides which 4xx stays retryable while no_retry_on_4xx is on.',
                implode(', ', array_map(strval(...), $inert)),
                count($inert) === 1 ? 'it is' : 'they are',
            );
        }

        // An explicitly empty list is a real choice and stays empty. A list the host filled that
        // survives as nothing is not the same statement, and reading it as one turns a typo into
        // "no 4xx is ever retried" — silently, because the config file still shows three codes.
        if ($configured !== [] && $codes === []) {
            return [$default, [...$faults, sprintf(
                'webhooks.server.retryable_4xx was set but nothing in it could be read, so the '
                .'default [%s] is in force. An empty list would have meant "no 4xx is retryable", '
                .'which is not what a non-empty setting asks for.',
                implode(', ', array_map(strval(...), $default)),
            )]];
        }

        return [$codes, $faults];
    }

    /**
     * How many times a delivery may wait out a longer-than-cap Retry-After window
     * without charging its retry budget, before it is finally given up on.
     */
    public function retryAfterMaxDeferrals(): int
    {
        return Config::integer('webhooks.server.backoff.retry_after_max_deferrals', 6);
    }

    /**
     * How many bytes of an endpoint's response are captured for the delivery log. The
     * rest is read off the wire and discarded, so a hostile or broken endpoint cannot
     * make a worker buffer an unbounded body.
     */
    public function responseCaptureBytes(): int
    {
        return Config::integer('webhooks.server.response_capture_bytes', 65536);
    }

    /**
     * The dialect every outbound delivery is signed with unless a call overrides it
     * with ->signUsing(). Standard Webhooks by default; asymmetric Ed25519 (`v1a`)
     * when the Server's Ed25519 signing is switched on, since that key material —
     * not a per-endpoint shared secret — is what then signs the body.
     *
     * @return class-string<SignatureScheme>
     *
     * @throws UnknownSignatureScheme when the configured class is not a scheme.
     */
    public function signingScheme(): string
    {
        if ($this->ed25519Enabled()) {
            return Ed25519Scheme::class;
        }

        $scheme = Config::string('webhooks.core.signing.scheme', StandardWebhooksScheme::class);

        if (! is_a($scheme, SignatureScheme::class, true)) {
            throw UnknownSignatureScheme::for($scheme);
        }

        return $scheme;
    }

    /**
     * Whether the exception, or one in its chain of previous exceptions, is of a class the host
     * names under `webhooks.core.passes_through`: an exception that ends the work it interrupts,
     * such as the end of a time budget, rather than failing the step. A value that is no list of
     * class names names nothing.
     */
    public function passesThrough(Throwable $exception): bool
    {
        $named = Config::get('webhooks.core.passes_through', []);

        if (! is_array($named) || $named === []) {
            return false;
        }

        for ($link = $exception; $link instanceof Throwable; $link = $link->getPrevious()) {
            foreach ($named as $class) {
                if (is_string($class) && $link instanceof $class) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the Platform layer's deliveries go out through the transactional outbox, each recorded in one transaction
     * with its row in the delivery log. Off by default. It needs `server.outbox.enabled`, and the outbox refuses to
     * record while that is off, so the misconfiguration shows at the first dispatch rather than as lost calls later.
     */
    public function platformDeliversThroughTheOutbox(): bool
    {
        return Config::boolean('webhooks.platform.outbox', false);
    }

    /**
     * What a delivery that names no secret, no secrets resolver and no doNotSign() does: `report` sends it unsigned
     * and reports it to the exception handler, `refuse` refuses to build it. Any other value reads as `report`, the
     * default, so a typo never refuses deliveries a host meant to send.
     *
     * @return 'report'|'refuse'
     */
    public function unsignedDeliveries(): string
    {
        return Config::get('webhooks.server.signing.unsigned') === 'refuse' ? 'refuse' : 'report';
    }

    /**
     * Whether the Server signs its deliveries asymmetrically with its own Ed25519
     * keypair. Off by default; while off, deliveries are signed with the symmetric
     * per-endpoint secret under the configured scheme.
     */
    public function ed25519Enabled(): bool
    {
        return Config::boolean('webhooks.server.signing.ed25519.enabled', false);
    }

    /**
     * The base64 Ed25519 secret key the Server signs with, or null while asymmetric
     * signing is off. Enabled without a key is a misconfiguration that would silently
     * fall back to an unsigned or wrongly-signed delivery, so it fails loudly here.
     *
     * @throws MissingSigningKey when asymmetric signing is on but no key is set.
     */
    public function ed25519SigningKey(): ?string
    {
        if (! $this->ed25519Enabled()) {
            return null;
        }

        $key = Config::get('webhooks.server.signing.ed25519.secret_key');

        if (! is_string($key) || $key === '') {
            throw MissingSigningKey::ed25519();
        }

        return $key;
    }

    public function verifySsl(): bool
    {
        return Config::boolean('webhooks.server.verify_ssl', true);
    }

    public function queue(): string
    {
        return Config::string('webhooks.server.queue', 'default');
    }

    public function connection(): ?string
    {
        $connection = Config::get('webhooks.server.connection');

        if (is_string($connection)) {
            return $connection;
        }

        return null;
    }

    /**
     * The queue the relay of the transactional outbox takes the turns of Server-layer entries on:
     * webhooks.server.outbox.queue, or the queue of every other delivery of the Server layer when it
     * names none. The turn of an entry the Platform layer writes takes queue() instead.
     */
    public function outboxQueue(): string
    {
        $queue = Config::get('webhooks.server.outbox.queue');

        return is_string($queue) && trim($queue) !== '' ? trim($queue) : $this->queue();
    }

    /**
     * The queue connection of those turns: webhooks.server.outbox.connection, or the connection of every
     * other delivery of the Server layer when it names none.
     */
    public function outboxConnection(): ?string
    {
        $connection = Config::get('webhooks.server.outbox.connection');

        return is_string($connection) && trim($connection) !== '' ? trim($connection) : $this->connection();
    }

    public function rateLimitEnabled(): bool
    {
        return Config::boolean('webhooks.platform.rate_limit.enabled', true);
    }

    public function rateLimitPerMinute(): int
    {
        return Config::integer('webhooks.platform.rate_limit.max_per_minute', 60);
    }

    /**
     * How many manual test pings one endpoint may receive per minute, or null for no
     * brake at all.
     *
     * Null and a non-positive value mean the same thing on purpose: a "limit" of zero
     * would refuse every ping, which is a way to break the feature by typo rather than a
     * setting anyone wants. Switching the brake off is spelled null. A digit string, as
     * env() returns it, is the number it spells ({@see PerMinuteBrake}).
     *
     * The shipped default is repeated here rather than left to the merge, and only because
     * of what an absent key costs: it reads as null, which switches the brake off entirely.
     * A host running on a config cache built before this version upgraded still has the old
     * trimmed layer until it rebuilds, and that window should not be an unbraked one.
     * It matches the shipped default in config/webhooks.php.
     */
    public function testPingPerMinute(): ?int
    {
        return PerMinuteBrake::read(Config::get('webhooks.platform.test_ping.max_per_minute', 5), 5);
    }

    /**
     * How long an endpoint's rotated-away secret keeps signing and verifying. Zero
     * revokes it the instant it is rotated away.
     */
    public function secretRotationWindowHours(): int
    {
        return Config::integer('webhooks.platform.secret_rotation_window_hours', 24);
    }

    public function circuitBreakerEnabled(): bool
    {
        return Config::boolean('webhooks.platform.circuit_breaker.enabled', true);
    }

    public function circuitBreakerThreshold(): int
    {
        return Config::integer('webhooks.platform.circuit_breaker.threshold', 10);
    }

    /**
     * How many failed attempts within the window hold an endpoint, or null while the hold is off. A digit string counts
     * as the number it writes, and a number below one switches the hold off as null does.
     */
    public function holdAttempts(): ?int
    {
        $attempts = Config::get('webhooks.platform.circuit_breaker.hold.attempts');

        if (is_numeric($attempts) && (int) $attempts >= 1) {
            return (int) $attempts;
        }

        return null;
    }

    /** The seconds within which the failed attempts of an endpoint are counted toward its hold. */
    public function holdWindow(): int
    {
        return max(1, Config::integer('webhooks.platform.circuit_breaker.hold.window', 60));
    }

    /** How long an endpoint is held before one probe may go, in seconds. */
    public function holdSeconds(): int
    {
        return max(1, Config::integer('webhooks.platform.circuit_breaker.hold.seconds', 60));
    }

    public function horizonTags(): bool
    {
        return Config::boolean('webhooks.server.horizon_tags', true);
    }

    public function respectRetryAfter(): bool
    {
        return Config::boolean('webhooks.server.backoff.respect_retry_after', true);
    }

    /**
     * Whether the delivered JSON body is canonicalized (sorted keys, no
     * insignificant whitespace) before signing. Off by default.
     */
    public function canonicalizeJson(): bool
    {
        return Config::boolean('webhooks.server.signing.canonicalize', false);
    }

    /**
     * Whether the delivery and inbound-call logs are indexed for search. Off by
     * default, so a model reports shouldBeSearchable() false until a host opts in.
     */
    public function searchEnabled(): bool
    {
        return Config::boolean('webhooks.search.enabled', false);
    }

    /**
     * The maximum number of characters of an inline payload copied into the search
     * index. An offloaded payload is never indexed verbatim regardless of this.
     */
    public function searchPayloadExcerptChars(): int
    {
        return Config::integer('webhooks.search.payload_excerpt_chars', 500);
    }

    /**
     * Whether the delivery body is copied into the search index.
     *
     * Defaults to FALSE, and the fallback repeats the shipped default on purpose: an
     * absent key reads as null, and null must not mean "index the payload". A host on a
     * stale config cache is the exact case this protects.
     */
    public function searchIndexPayload(): bool
    {
        return Config::boolean('webhooks.search.index_payload', false);
    }

    /**
     * Whether an over-threshold delivery-log payload is written to a Storage disk
     * instead of the payload column (off by default).
     */
    public function largePayloadEnabled(): bool
    {
        return Config::boolean('webhooks.server.large_payload.enabled', false);
    }

    /**
     * The byte length above which a delivery-log payload is offloaded to disk.
     */
    public function largePayloadThreshold(): int
    {
        // 262144, matching config/webhooks.php — not 0. A host on a stale config cache is served
        // the array it cached rather than a freshly merged tree, so a cached `server` block with
        // large_payload.enabled = true but no threshold would otherwise fall to 0 here and offload
        // every payload to disk, not only the large ones.
        return Config::integer('webhooks.server.large_payload.threshold', 262144);
    }

    /**
     * The Storage disk that holds offloaded delivery-log payloads.
     */
    public function largePayloadDisk(): string
    {
        return Config::string('webhooks.server.large_payload.disk', 's3');
    }

    public function retentionMonths(): int
    {
        return Config::integer('webhooks.platform.retention_months', 3);
    }

    public function partitionMonthsAhead(): int
    {
        return Config::integer('webhooks.platform.partition_months_ahead', 3);
    }

    public function validatePayloads(): bool
    {
        return Config::boolean('webhooks.platform.validate_payloads', false);
    }

    /**
     * Whether a finished delivery auto-refreshes its endpoint's cached health score.
     * Off by default: the score query and the refresh command always work, but the
     * cached columns only move on a delivery when a host opts in.
     */
    public function healthEnabled(): bool
    {
        return Config::boolean('webhooks.platform.health.enabled', false);
    }

    /**
     * How many hours of recent delivery history the health score is computed over.
     */
    public function healthWindowHours(): int
    {
        return Config::integer('webhooks.platform.health.window_hours', 24);
    }

    /**
     * The minimum age (seconds) of a cached health score below which a delivery-driven
     * refresh is skipped, so a busy endpoint does not recompute its full percentile
     * window on every finished delivery. Zero recomputes on every finished delivery.
     */
    public function healthRefreshMinIntervalSeconds(): int
    {
        return Config::integer('webhooks.platform.health.refresh_min_interval_seconds', 60);
    }

    /**
     * The p95 latency (ms) at which the latency signal reaches its full penalty.
     */
    public function healthLatencyBudgetMs(): int
    {
        return Config::integer('webhooks.platform.health.latency_budget_ms', 2000);
    }

    /**
     * The consecutive-failure streak at which the failure-streak signal reaches its
     * full penalty.
     */
    public function healthConsecutivePenaltyAt(): int
    {
        return Config::integer('webhooks.platform.health.consecutive_penalty_at', 5);
    }

    /**
     * The relative weights of the three health signals (success rate, latency,
     * failure streak) in the blended score.
     *
     * Read numerically rather than through `Config::float()`, and this is the one knob where that
     * getter refuses the literal an operator would actually write. It throws an
     * InvalidArgumentException on an int, so the most natural way to say "score on success rate
     * alone" is also the way that breaks:
     *
     * 'weights' => ['success' => 1, 'latency' => 0, 'consecutive' => 0]
     *
     * Every one of those three is an int. Nothing about the config file suggests otherwise: it
     * ships `0.7` and `0.15` because those happen to have decimals, not because a rule says a whole
     * number is forbidden. And the throw lands on the health-scoring path, so it is a scheduled
     * command and a status board failing over a legal-looking setting.
     *
     * The same doctrine {@see PreflightCommand} states for
     * `Config::string()`: where a host's plausible value would make a typed getter throw, read
     * it null-safe and coerce.
     *
     * @return array{success: float, latency: float, consecutive: float}
     */
    public function healthWeights(): array
    {
        return [
            'success' => $this->weight('webhooks.platform.health.weights.success', 0.7),
            'latency' => $this->weight('webhooks.platform.health.weights.latency', 0.15),
            'consecutive' => $this->weight('webhooks.platform.health.weights.consecutive', 0.15),
        ];
    }

    /**
     * One health weight, accepting anything numeric a host might reasonably write.
     *
     * An int, a float and a numeric string all mean the same weight to a reader, so they mean
     * the same weight here. Anything else — an array, a bare word, null — falls back to the
     * shipped default rather than throwing: a mistyped weight must not take down the health
     * board, and the default is the value the config file shows beside the key anyway.
     */
    private function weight(string $key, float $default): float
    {
        $value = Config::get($key, $default);

        // The fallback keeps a mistyped weight from taking the health board down.
        if (is_numeric($value)) {
            return (float) $value;
        }

        return $default;
    }

    /**
     * Whether per-endpoint payload transformation and versioning is active. Off by
     * default, so every endpoint receives the raw event payload unchanged.
     */
    public function payloadVersioningEnabled(): bool
    {
        return Config::boolean('webhooks.platform.payload_versioning.enabled', false);
    }

    /**
     * Whether the egress layer is switched on. It is the master gate: a proxy is only
     * routed through while this is true, so an operator can stand the proxy down
     * without deleting its URL from the environment.
     */
    public function egressEnabled(): bool
    {
        return Config::boolean('webhooks.core.egress.enabled', false);
    }

    /**
     * The egress proxy every outbound delivery routes through, or null for a direct
     * connection. Fail-closed: a configured proxy is used only while the egress layer
     * is enabled, because routing through a proxy weakens the guard — the SSRF pin
     * (CURLOPT_RESOLVE) binds a direct connection to the vetted IP, but a proxy
     * resolves the destination host itself, so the pin is not enforced through it and
     * the operator's proxy must enforce egress control.
     */
    public function egressProxy(): ?string
    {
        if (! $this->egressEnabled()) {
            return null;
        }

        $proxy = Config::get('webhooks.core.egress.proxy');

        if (is_string($proxy) && $proxy !== '') {
            return $proxy;
        }

        return null;
    }

    /**
     * The full event catalog: a map of event type to its metadata (description,
     * example, schema). Keyed by the literal event type, which contains dots.
     *
     * @return array<string, mixed>
     */
    public function catalog(): array
    {
        /** @var array<string, mixed> $catalog */
        $catalog = Config::array('webhooks.platform.catalog', []);

        return $catalog;
    }

    /**
     * The event types the catalog declares, in the order the host wrote them.
     *
     * The keys are cast because a catalog type that looks numeric ("1001") comes back
     * from PHP as an int key, and every consumer here wants a string.
     *
     * @return list<string>
     */
    public function eventTypes(): array
    {
        return array_map(strval(...), array_keys($this->catalog()));
    }

    /**
     * The event types a subscription may be registered for, or NULL when the catalog
     * declares none.
     *
     * Null is the load-bearing value, not an empty list: the catalog ships empty, and an
     * application that keeps it that way must go on registering any type it likes rather
     * than having every registration refused the day it upgrades. A caller turns null into
     * "no constraint"; only a populated catalog becomes an allowlist.
     *
     * With prefix wildcards on, the covering wildcards join the set. A wildcard that covers
     * a declared type is a legitimate registration — and one that covers nothing is the same
     * typo the allowlist exists to catch, so deriving them from the catalog rather than
     * accepting any `*`-suffixed string keeps both halves true.
     *
     * @return list<string>|null
     */
    public function acceptedEventTypes(): ?array
    {
        $types = $this->eventTypes();

        if ($types === []) {
            return null;
        }

        // The default cannot apply: config/webhooks.php declares this key as a bool and the
        // package merges its own config, so the value is present in every host. It is written
        // anyway because Config::boolean() raises on a present null, and a reader asking whether
        // that can happen should find the answer at the call.
        if (! Config::boolean('webhooks.platform.wildcards', false)) {
            return $types;
        }

        $wildcards = [];

        foreach ($types as $type) {
            foreach ($this->wildcardsFor($type) as $wildcard) {
                $wildcards[] = $wildcard;
            }
        }

        return array_values(array_unique([...$types, ...$wildcards]));
    }

    /**
     * The prefix wildcards that cover an event type, one per dot boundary: `a.b.c` yields
     * `a.*` and `a.b.*`. A dot-less type has none, so it only ever matches exactly.
     *
     * @return list<string>
     */
    public function wildcardsFor(string $eventType): array
    {
        $segments = explode('.', $eventType);
        $wildcards = [];
        $counter = count($segments);

        for ($i = 1; $i < $counter; $i++) {
            $wildcards[] = implode('.', array_slice($segments, 0, $i)).'.*';
        }

        return $wildcards;
    }

    /**
     * The ability a catalog entry names for subscribing an endpoint to its event type, or null when
     * the entry names none.
     *
     * A value that is not a usable ability name is refused loudly rather than read as none: read
     * as none it would leave open the topic the host meant to close.
     */
    public function abilityFor(string $eventType): ?string
    {
        $entry = $this->catalog()[$eventType] ?? null;

        if (! is_array($entry) || ! array_key_exists('ability', $entry) || $entry['ability'] === null) {
            return null;
        }

        $ability = $entry['ability'];

        if (! is_string($ability) || trim($ability) === '') {
            throw new InvalidArgumentException(sprintf(
                'The catalog entry for [%s] names an ability that is not a usable ability name. Name one, or remove the key.',
                $eventType,
            ));
        }

        return trim($ability);
    }

    /**
     * The JSON Schema declared for an event type in the catalog, or null when the
     * type declares none. The catalog is indexed by the literal event type (which
     * contains dots, e.g. "invoice.paid"), not via dot-notation config access.
     *
     * @return array<array-key, mixed>|null
     */
    public function schemaFor(string $eventType): ?array
    {
        $entry = Config::array('webhooks.platform.catalog', [])[$eventType] ?? null;
        $schema = is_array($entry) ? ($entry['schema'] ?? null) : null;

        if (is_array($schema)) {
            return $schema;
        }

        return null;
    }
}
