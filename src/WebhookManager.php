<?php

declare(strict_types=1);

namespace Pushery\Webhooks;

use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Pushery\Webhooks\Core\Http\Exceptions\BlockedDestination;
use Pushery\Webhooks\Core\Http\Exceptions\HostUnresolvable;
use Pushery\Webhooks\Core\Payload\EnvelopeFields;
use Pushery\Webhooks\Core\Payload\PayloadSanitizer;
use Pushery\Webhooks\Core\Payload\PayloadStore;
use Pushery\Webhooks\Core\Ssrf\SsrfGuard;
use Pushery\Webhooks\Database\OwnerKeyType;
use Pushery\Webhooks\Enums\DeliveryStatus;
use Pushery\Webhooks\Events\WebhookDeliveryRateLimited;
use Pushery\Webhooks\Events\WebhookEndpointDeleted;
use Pushery\Webhooks\Events\WebhookEndpointDisabled;
use Pushery\Webhooks\Events\WebhookEndpointEnabled;
use Pushery\Webhooks\Events\WebhookEndpointOptionsUpdated;
use Pushery\Webhooks\Events\WebhookEndpointPayloadUpdated;
use Pushery\Webhooks\Events\WebhookEndpointRegistered;
use Pushery\Webhooks\Events\WebhookEndpointUpdated;
use Pushery\Webhooks\Events\WebhookSecretRotated;
use Pushery\Webhooks\Exceptions\FeedCursorExpired;
use Pushery\Webhooks\Exceptions\InvalidFeedCursor;
use Pushery\Webhooks\Exceptions\InvalidPayloadException;
use Pushery\Webhooks\Exceptions\SubscriptionNotListening;
use Pushery\Webhooks\Exceptions\TestPingThrottled;
use Pushery\Webhooks\Exceptions\UnreadableEventSchema;
use Pushery\Webhooks\Models\WebhookDelivery;
use Pushery\Webhooks\Models\WebhookSubscription;
use Pushery\Webhooks\Platform\AsyncApi\AsyncApiGenerator;
use Pushery\Webhooks\Platform\Erasure\EventEraser;
use Pushery\Webhooks\Platform\Erasure\ForgottenEvents;
use Pushery\Webhooks\Platform\Feed\EventFeed;
use Pushery\Webhooks\Platform\Feed\EventFeedPage;
use Pushery\Webhooks\Platform\Support\EventTypeAbilities;
use Pushery\Webhooks\Platform\Transform\PayloadTransformer;
use Pushery\Webhooks\Platform\Transform\PayloadVersionRegistry;
use Pushery\Webhooks\Search\SearchIndexer;
use Pushery\Webhooks\Server\Exceptions\DeliveryRefused;
use Pushery\Webhooks\Server\Outbox;
use Pushery\Webhooks\Server\PendingWebhook;
use Pushery\Webhooks\Support\EndpointOptions;
use Pushery\Webhooks\Support\PayloadValidator;
use Pushery\Webhooks\Support\PerMinuteBrake;
use Pushery\Webhooks\Support\Settings;
use Pushery\Webhooks\Support\TenantIdentity;
use Pushery\Webhooks\Support\Timestamp;
use Pushery\Webhooks\Support\WebhookConnection;
use Pushery\Webhooks\Testing\FakedWebhook;
use Pushery\Webhooks\Testing\WebhookFake;
use stdClass;

/**
 * The package's public entry point: register endpoints, fan an event out to every
 * matching subscription, and test or replay individual deliveries. Each delivery is
 * handed to the in-house delivery engine ({@see PendingWebhook}), which queues, signs
 * and retries the call and reports its fate through the delivery lifecycle events.
 */
final readonly class WebhookManager
{
    /** The rate limit's window, in seconds — the "per minute" of max_per_minute. */
    private const int RATE_LIMIT_WINDOW = 60;

    public function __construct(
        private SsrfGuard $guard,
        private Settings $config,
        private PayloadValidator $payloadValidator,
        private PayloadStore $payloadStore,
        private PayloadTransformer $transformer,
        private PayloadVersionRegistry $versionRegistry,
    ) {}

    /**
     * Register a new endpoint. The URL is SSRF-validated before it is stored. The owner
     * may be an Eloquent model (its morph class + key are stored) or an explicit
     * TenantIdentity — the self-service portal passes the resolved current tenant so the
     * stored owner matches exactly what the read scope filters by. A null owner registers
     * a global, owner-less subscription.
     *
     * When a person is signed in, a type whose catalog entry names an ability takes that
     * ability, exactly as in the portal and the operator console. Without one, a console
     * command, a seeder or a queued job, nobody is acting and nothing is asked.
     *
     * The options are values for the options the host declares under
     * `webhooks.platform.endpoint_options`, by name. An option left out reads its declared
     * default. Setting an option to another value than its default takes the ability its
     * declaration names, asked the same way as for a type.
     *
     * @param  array<array-key, string>  $eventTypes
     * @param  array<array-key, mixed>  $options
     *
     * @throws AuthorizationException when the acting user lacks the ability a type or an option takes
     * @throws BlockedDestination when the URL is malformed, uses a disallowed scheme, names a blocked host or resolves to a private or reserved address
     * @throws HostUnresolvable when the host of the URL resolves to no address
     * @throws InvalidArgumentException when an option is not declared, or its value is not a boolean
     */
    public function subscribe(Model|TenantIdentity|null $owner, string $url, array $eventTypes, ?string $name = null, array $options = []): WebhookSubscription
    {
        $options = EndpointOptions::checked($options);
        $actor = $this->actor();

        if ($actor instanceof Authenticatable) {
            $refused = new EventTypeAbilities($this->config)->refused($eventTypes, $actor);

            if ($refused !== []) {
                throw new AuthorizationException(sprintf(
                    'Subscribing an endpoint to %s takes an ability the acting user does not have.',
                    implode(', ', $refused),
                ));
            }

            $this->refuseOptionsTheActorLacks($options, EndpointOptions::defaults(), $actor);
        }

        // Vet the URL against the shared SSRF policy; the pinned endpoint it returns
        // is not needed here — a blocked URL throws BlockedDestination.
        $this->guard->resolveAndPin($url);

        $subscription = WebhookSubscription::resolve();
        $subscription->name = $name;
        $subscription->url = $url;
        $subscription->event_types = array_values($eventTypes);
        $subscription->is_active = true;
        $subscription->secret = $this->generateSecret();
        $subscription->options = $options === [] ? null : $options;

        $this->assignOwner($subscription, $owner);

        $subscription->save();

        // Fired here rather than in the portal's form, so a host that registers endpoints
        // through its own screen or its own service layer gets the same record.
        Event::dispatch(new WebhookEndpointRegistered($subscription, $this->actor()));

        return $subscription;
    }

    /**
     * Delete every stored copy of these events: their rows in the delivery log, redeliveries
     * included, their entries in the search index and in the transactional outbox, and their
     * offloaded payload objects where no other row still points at one. A delivery of them still
     * waiting in the queue or in the outbox is not sent.
     *
     * An event id is the `event_id` a delivery carries, the one {@see self::dispatch()} hands back
     * on every delivery of the fan-out and {@see self::dispatchTo()} on its one delivery. Keep it
     * with whatever the payload was about, and a deletion request can reach the copies the delivery
     * log holds.
     *
     * @param  array<array-key, string>  $eventIds
     *
     * @throws InvalidArgumentException when an id is not an event id
     */
    public function forgetEvents(array $eventIds): ForgottenEvents
    {
        return new EventEraser()->erase($eventIds);
    }

    /**
     * Permanently remove an endpoint. Its delivery-log rows are removed with it (the
     * subscription_id FK cascades), so this is the "forget this endpoint" operation —
     * to stop delivering while keeping the history, use {@see self::disable()}.
     */
    public function unsubscribe(WebhookSubscription $subscription): void
    {
        $id = $subscription->id;
        $name = $subscription->name;
        $url = $subscription->url;

        $subscription->delete();

        // Fired here rather than in the portal's list, so a host that deletes endpoints through its own screen or
        // service layer gets the same record. The row is gone, so the event carries what names it.
        Event::dispatch(new WebhookEndpointDeleted($id, $name, $url, $this->actor()));
    }

    /**
     * Point an endpoint at another URL, other event types or another name.
     *
     * A changed URL is vetted against the shared SSRF policy before the endpoint is repointed, and refused the
     * way a registration refuses it, so an edit is no way around the guard that vets one. The activation flag is
     * not part of this: {@see self::enable()} and {@see self::disable()} own it, with what switching an endpoint
     * back on has to clear.
     *
     * Fires {@see WebhookEndpointUpdated} with the attributes that changed, when any did.
     *
     * @param  array<array-key, string>  $eventTypes
     *
     * @throws BlockedDestination when a changed URL is malformed, uses a disallowed scheme, names a blocked host or resolves to a private or reserved address
     * @throws HostUnresolvable when the host of a changed URL resolves to no address
     */
    public function update(WebhookSubscription $subscription, string $url, array $eventTypes, ?string $name = null): WebhookSubscription
    {
        if ($url !== $subscription->url) {
            $this->guard->resolveAndPin($url);
        }

        $subscription->name = $name;
        $subscription->url = $url;
        $subscription->event_types = array_values($eventTypes);
        $subscription->save();

        $changed = array_values(array_intersect(['event_types', 'name', 'url'], array_keys($subscription->getChanges())));

        if ($changed !== []) {
            Event::dispatch(new WebhookEndpointUpdated($subscription, $changed, $this->actor()));
        }

        return $subscription;
    }

    /**
     * Set the payload version and the transform that shape what an endpoint receives.
     *
     * The version decides in which form a delivery arrives, the transform which fields it carries,
     * leaves out or renames. A null transform inherits the rules the version declares, and a null
     * version is the package's default form.
     *
     * Fires {@see WebhookEndpointPayloadUpdated} with the attributes that changed, when any did.
     *
     * @param  array<string, mixed>|null  $transform
     */
    public function updatePayload(WebhookSubscription $subscription, ?string $payloadVersion, ?array $transform): WebhookSubscription
    {
        $changed = [];

        if ($payloadVersion !== $subscription->payload_version) {
            $changed[] = 'payload_version';
        }

        // Compared as rule sets: a database that keeps the transform as jsonb hands its keys back in
        // an order of its own, and the rules a tenant saved unchanged would read as a change.
        if (self::ruleSet($transform) !== self::ruleSet($subscription->transform)) {
            $changed[] = 'transform';
        }

        $subscription->payload_version = $payloadVersion;
        $subscription->transform = $transform;
        $subscription->save();

        if ($changed !== []) {
            Event::dispatch(new WebhookEndpointPayloadUpdated($subscription, $changed, $this->actor()));
        }

        return $subscription;
    }

    /**
     * Set the options the host declares under `webhooks.platform.endpoint_options` on an endpoint.
     *
     * An option left out keeps the value the endpoint reads, so a caller passes only the options it sets. A value
     * passed is stored even where it equals the default, so the endpoint keeps it when the declared default changes
     * later.
     *
     * The options are merged into what the row holds when the call writes, read under a lock on the row in the
     * transaction that writes them, so an option somebody else saved after the caller read the endpoint keeps the
     * value they saved.
     *
     * When a person is signed in, giving an option another value than the endpoint reads takes the ability its
     * declaration names, as {@see self::subscribe()} asks for it.
     *
     * Fires {@see WebhookEndpointOptionsUpdated} with the options whose value changed, when any did.
     *
     * @param  array<array-key, mixed>  $options
     *
     * @throws AuthorizationException when the acting user lacks the ability an option takes
     * @throws InvalidArgumentException when an option is not declared, or its value is not a boolean
     */
    public function updateOptions(WebhookSubscription $subscription, array $options): WebhookSubscription
    {
        $options = EndpointOptions::checked($options);

        if ($options === []) {
            return $subscription;
        }

        $actor = $this->actor();

        // The caller may have read the endpoint before somebody else saved another option, so the merge starts from
        // the row, read under a lock and written in the same transaction, and never from the options the model in
        // hand carries.
        $before = WebhookConnection::db()->transaction(function () use ($subscription, $options, $actor): array {
            $stored = $subscription->newQuery()->toBase()
                ->where($subscription->getKeyName(), $subscription->getKey())
                ->lockForUpdate()
                ->value('options');

            // Synced as the original too: a value equal to the one the caller read is then still a change against
            // the row, and saved.
            $subscription->setRawAttributes(array_replace($subscription->getAttributes(), ['options' => $stored]));
            $subscription->syncOriginalAttribute('options');

            $before = $subscription->optionValues();

            if ($actor instanceof Authenticatable) {
                $this->refuseOptionsTheActorLacks($options, $before, $actor);
            }

            $current = is_array($subscription->options) ? $subscription->options : [];
            $subscription->options = array_replace($current, $options);
            $subscription->save();

            return $before;
        });

        $changed = [];

        foreach ($subscription->optionValues() as $name => $value) {
            if ($value !== ($before[$name] ?? null)) {
                $changed[] = $name;
            }
        }

        if ($changed !== []) {
            Event::dispatch(new WebhookEndpointOptionsUpdated($subscription, $changed, $actor));
        }

        return $subscription;
    }

    /**
     * Bring an endpoint back into delivery — the recovery path for an endpoint the
     * circuit breaker auto-disabled (`Pushery\Webhooks\Events\WebhookEndpointAutoDisabled`), and
     * the one place that knows what re-enabling means.
     *
     * Flipping is_active alone is not enough, and getting it wrong is silent: the
     * consecutive-failure streak that tripped the breaker is still standing, so the very
     * next final failure re-trips it at once and the endpoint disables again. Clearing
     * the streak here is what makes the endpoint genuinely live again — it gets the same
     * full budget of failures a fresh endpoint gets. disabled_at is cleared too, because
     * the active() scope filters on both columns.
     *
     * Fires {@see WebhookEndpointEnabled} when the endpoint was off before the call.
     */
    public function enable(WebhookSubscription $subscription): WebhookSubscription
    {
        $switched = $this->writeLifecycle($subscription, [
            'is_active' => true,
            'disabled_at' => null,
            'consecutive_failures' => 0,
        ], static fn (QueryBuilder $row): QueryBuilder => $row->where(
            static fn (QueryBuilder $off): QueryBuilder => $off->where('is_active', false)->orWhereNotNull('disabled_at'),
        ));

        if ($switched) {
            Event::dispatch(new WebhookEndpointEnabled($subscription, $this->actor()));
        }

        return $subscription;
    }

    /**
     * Stop delivering to an endpoint, stamping when it went dark. The endpoint keeps its
     * secret, its subscriptions and its delivery history, so {@see self::enable()} brings
     * it back exactly as it was. A delivery already queued for it is refused at send time
     * by the delivery gate, so switching an endpoint off takes effect immediately rather
     * than after the queue drains.
     *
     * Fires {@see WebhookEndpointDisabled} when the endpoint was on before the call. The
     * circuit breaker does not come through here and fires its own event.
     */
    public function disable(WebhookSubscription $subscription): WebhookSubscription
    {
        $switched = $this->writeLifecycle($subscription, [
            'is_active' => false,
            'disabled_at' => now(),
        ], static fn (QueryBuilder $row): QueryBuilder => $row->where('is_active', true)->whereNull('disabled_at'));

        if ($switched) {
            Event::dispatch(new WebhookEndpointDisabled($subscription, $this->actor()));
        }

        return $subscription;
    }

    /**
     * Write the lifecycle columns of one subscription, through the query builder.
     *
     * Not `$subscription->save()`, and the reason is the circuit breaker. The breaker switches an
     * endpoint off with a conditional UPDATE through the query builder — it has to, because gating
     * on `is_active = true` is what makes only one of several concurrent workers fire the
     * auto-disabled event. A query-builder write does not touch an instance already in memory, so
     * any model loaded before the trip goes on reading `is_active = true, disabled_at = null` while
     * the row says the opposite.
     *
     * Assigning those same values to such a model leaves Eloquent with nothing dirty, and
     * `save()` then issues no UPDATE at all — while still returning normally, so the caller
     * sees a subscription handed back and reads it as a confirmation. The endpoint stays as
     * it was. Both directions fail this way, and the quieter one is `disable()`: a failed
     * enable is noticed the moment somebody waits for a webhook, a failed disable is noticed
     * only by whoever keeps receiving the traffic that was meant to stop.
     *
     * Writing through the builder makes the update unconditional on what the instance
     * happens to hold, which is the same reason the breaker writes that way. The instance is
     * then synced to what was just written — by assignment rather than by `refresh()`, which
     * would cost a second query and would throw on a row that has since been deleted, where
     * both this method and its predecessor are a silent no-op.
     *
     * The write runs first only while the row is in the state the call leaves, which `$from`
     * describes, and that statement is the answer to whether the endpoint changed state: it writes
     * and tells in one step, with nothing between the two that a concurrent writer could slip
     * into, which is the breaker's own shape. Only when it matched no row does the same write run
     * unconditionally, so an endpoint already in the target state is written exactly as before.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Closure(QueryBuilder): QueryBuilder  $from
     * @return bool whether the row was in the state `$from` describes, so the call changed it
     */
    private function writeLifecycle(WebhookSubscription $subscription, array $attributes, Closure $from): bool
    {
        // The timestamp is passed rather than left to the builder, which would add its own:
        // the instance has to end up carrying the same value the row got, and the only way to
        // be sure of that is to choose it here. Without it the object handed back reports a
        // change time from before the change — on the one call whose whole shape says "here
        // is your subscription, it is done".
        $attributes['updated_at'] = $subscription->freshTimestamp();

        // Every timestamp goes through the model's own conversion. A query-builder update binds a
        // DateTimeInterface through the query grammar and never reaches {@see \Pushery\Webhooks\Database\Concerns\HasZonedTimestamps::fromDateTime()},
        // the one place this package normalizes a timestamp per engine. `save()` goes through it;
        // a builder update does not, so writing `now()` straight through would store an instant an
        // offset away from the one meant. Nothing complains: both values are real timestamps.
        //
        // The active() scope would not notice: it only asks whether disabled_at is set. Every
        // reader of the instant itself would, a listener on the endpoint events, which carry the
        // subscription, or a host query by date.
        // Into a second array rather than over the first, and that is not tidiness. The stored form
        // goes to the builder; the instance below gets the original values, because setAttribute()
        // runs fromDateTime() again on any date attribute. On PostgreSQL that second pass is idempotent — the string carries its offset
        // and parses back — but on MySQL the stored form is UTC-naive, so the re-parse resolves it
        // against the PHP default zone and shifts it a second time. The row would be right and the
        // returned instance an app-timezone offset away from it, with syncOriginalAttributes
        // pinning the wrong value as original so nothing reports itself dirty. Converting once,
        // exactly as save() did, is the point.
        $stored = $attributes;

        foreach ($stored as $column => $value) {
            if ($value instanceof DateTimeInterface) {
                $stored[$column] = $subscription->fromDateTime($value);
            }
        }

        // Through the base builder, and the reason is that by this point there is nothing left
        // for the Eloquent layer to contribute: the values are already in their stored form,
        // `updated_at` is supplied above rather than added, the model declares no global scope,
        // and nothing listens for its model events. It is also the same kind of statement the
        // circuit breaker writes — which is the symmetry this whole method exists to restore.
        $row = static fn (): QueryBuilder => $subscription->newQuery()->toBase()
            ->where($subscription->getKeyName(), $subscription->getKey());

        $switched = $from($row())->update($stored) > 0;

        if (! $switched) {
            $row()->update($stored);
        }

        // Column by column through setAttribute(), which reads no guard, because the lifecycle
        // columns are guarded — engine-owned, never mass-assignable — and this is the engine.
        //
        // syncOriginalAttributes rather than syncOriginal, and the difference is silent data loss
        // in the caller. syncOriginal() marks every attribute clean, including a change the caller
        // made and has not saved yet, which this method did not write. Their own save() afterwards
        // then finds nothing dirty and writes nothing, and the edit is gone with no error anywhere.
        // Only the columns actually written may be marked clean.
        foreach ($attributes as $column => $value) {
            $subscription->setAttribute($column, $value);
        }

        $subscription->syncOriginalAttributes(array_keys($attributes));

        return $switched;
    }

    /**
     * Stamp the owning tenant onto a fresh subscription. An explicit model is associated
     * as the morphTo owner (explicit wins); a TenantIdentity sets the morph columns
     * directly; a null owner leaves the subscription global and owner-less.
     */
    private function assignOwner(WebhookSubscription $subscription, Model|TenantIdentity|null $owner): void
    {
        if ($owner instanceof Model) {
            $this->ensureOwnerKeyStorable($owner->getKey());
            $subscription->owner()->associate($owner);

            return;
        }

        if ($owner instanceof TenantIdentity) {
            $this->ensureOwnerKeyStorable($owner->id);
            $subscription->owner_type = $owner->type;
            $subscription->owner_id = $owner->id;
        }
    }

    /**
     * Fail fast, with a clear message, when an owner's primary key cannot be stored as the
     * configured owner_key_type. The package denormalizes owner_id across the subscriptions
     * table, the delivery log and the dashboard rollup; the three must share one type, so an
     * owner whose key does not match the configured one (a UUID owner under the bigint default,
     * say) is rejected here rather than surfacing as an opaque insert error on the first
     * fan-out. A bigint key may arrive as a numeric string — the driver returns bigints as
     * strings — and matches all the same.
     *
     * @param  mixed  $key  the key of the owner model, as Eloquent reports it, which may be of any type
     */
    private function ensureOwnerKeyStorable(mixed $key): void
    {
        $type = OwnerKeyType::fromConfig();

        if ((is_int($key) || is_string($key)) && $type->accepts($key)) {
            return;
        }

        $shown = match (true) {
            is_string($key) => "'".$key."'",
            // The cast changes no message: the value goes to a `%s` in sprintf, which
            // renders an int identically. It is written out so all three arms of this match
            // answer the same type — the variable is a message fragment, not a key.
            is_int($key) => (string) $key,
            default => gettype($key),
        };

        throw new InvalidArgumentException(sprintf(
            'A webhook subscription owner key (%s) cannot be stored as the configured '
            .'webhooks.platform.owner_key_type "%s". Set it to match the primary-key type of your '
            .'owner models (bigint, uuid or ulid, or text where they key by different types) and migrate, or leave the subscription global by '
            .'passing a null owner.',
            $shown,
            $type->value,
        ));
    }

    /**
     * Fan an event out to every active subscription that listens for it, scoped to
     * the given tenant (plus any global, owner-less subscriptions). When payload
     * validation is enabled, the payload is checked against the event type's
     * catalog schema first, so a malformed event is rejected before any delivery.
     *
     * The event id is minted here, unless the host already has one for this event and passes
     * it as `$eventId`. It then names the event everywhere the minted one would: the
     * envelope's `id`, the `webhook-id` header and `event_id` in the delivery log, for every
     * endpoint of the fan-out and for a redelivery. See eventIdFor() for what it has to be.
     *
     * `$envelope` adds fields to the envelope beside `id`, `type`, `created_at` and `data`, such as
     * `['origin' => 'import']`. They follow `data` in the order given, are signed with the body and
     * kept in the delivery log, so a redelivery and the event feed carry them too. A field is named in
     * lowercase letters and underscores, holds a string, a number or a boolean, and cannot take the
     * name of one of the four. Without it the envelope holds the four alone.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, bool|float|int|string>  $envelope
     * @return Collection<int, WebhookDelivery>
     *
     * @throws InvalidPayloadException
     * @throws UnreadableEventSchema when payload validation is on and the event type's schema cannot be read
     * @throws InvalidArgumentException when `$eventId` is not one this dispatch can carry, or a field of `$envelope` is not one an envelope can carry
     */
    public function dispatch(string $eventType, array $payload, ?Model $tenant = null, ?string $eventId = null, array $envelope = []): Collection
    {
        $this->payloadValidator->validate($eventType, $payload);
        $envelope = EnvelopeFields::checked($envelope);

        // Scrub NUL bytes once, at the edge: the delivery log's payload column is jsonb,
        // which cannot hold one at all, and scrubbing here (rather than only on the way
        // into the column) keeps the logged copy and the signed, delivered bytes
        // identical — so a redelivery reproduces exactly what the endpoint first saw.
        $payload = PayloadSanitizer::scrub($payload);

        $subscriptions = WebhookSubscription::model()::query()
            ->active()
            ->listeningFor($eventType)
            ->forTenant($tenant)
            ->get()
            ->values();

        $eventId = $this->eventIdFor($eventId, $subscriptions);

        $faked = $this->recordedInstead($subscriptions, $eventType, $eventId, $payload, $envelope);

        if ($faked instanceof Collection) {
            return $faked;
        }

        // Encode (and, when offload is on, write) the shared event payload once for the
        // whole fan-out — every matching endpoint logs the identical body, so a
        // content-addressed offload stores a single blob reused across all deliveries
        // instead of one round-trip + hash per subscriber. Skipped when nothing matches.
        $logged = $subscriptions->isEmpty() ? null : $this->loggedPayload($payload);

        return $subscriptions
            ->map(fn (WebhookSubscription $subscription): WebhookDelivery => $this->deliver(
                $subscription,
                $eventType,
                $eventId,
                $payload,
                $logged,
                // The rate limit shapes an endpoint's traffic; it does not throw the event
                // away. An over-limit delivery is logged and enqueued with a delay instead
                // of being dropped without a row, an event or a line in any log — the
                // silent gap an operator only learns about from the customer who never
                // received the webhook.
                $this->rateLimitDelayFor($subscription),
                $envelope,
            ))
            ->values();
    }

    /**
     * Deliver an application event to exactly one subscription.
     *
     * For a host that routes rule → endpoint rather than event → every endpoint of that
     * type. `dispatch()` cannot express it: its third argument narrows to a tenant, and
     * two endpoints of the same customer share one. Neither can the two methods that do
     * take a single subscription — `ping()` sends a fixed `webhooks.ping` body, and
     * `redeliver()` needs a delivery that already exists.
     *
     * It is the same delivery, not a second kind of one. The payload goes through the
     * catalog schema, the NUL scrub and the same offload; the send re-validates SSRF,
     * signs, honors the circuit breaker, and is shaped by the rate limit rather than
     * discarded by it. A targeted send with its own semantics would be a second surface
     * to keep in step, and the gaps would open in the copy nobody reads.
     *
     * Eligibility is decided by re-running the fan-out's own scopes against this one
     * subscription rather than by re-reading `is_active` here. That is the whole point:
     * `active()` and `listeningFor()` already encode auto-disabling and the wildcard
     * setting, and a second opinion on "may this endpoint have this event" is a second
     * opinion that drifts.
     *
     * `$envelope` adds fields to the envelope beside the four, as it does for `dispatch()`.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, bool|float|int|string>  $envelope
     *
     * @throws InvalidPayloadException when the payload fails its catalog schema
     * @throws UnreadableEventSchema when payload validation is on and that schema cannot be read
     * @throws SubscriptionNotListening when the endpoint is inactive, or not subscribed
     * @throws InvalidArgumentException when `$eventId` is not one this dispatch can carry, or a field of `$envelope` is not one an envelope can carry
     */
    public function dispatchTo(WebhookSubscription $subscription, string $eventType, array $payload, ?string $eventId = null, array $envelope = []): WebhookDelivery
    {
        $this->payloadValidator->validate($eventType, $payload);
        $envelope = EnvelopeFields::checked($envelope);

        $eligible = WebhookSubscription::model()::query()
            ->whereKey($subscription->getKey())
            ->active()
            ->listeningFor($eventType)
            ->exists();

        if (! $eligible) {
            // The reason is re-read rather than taken off the model. The eligibility above is
            // decided by the fan-out's own scopes against the database, for the reason this
            // method's docblock gives: a second opinion drifts. Reading `is_active` off the
            // instance here to explain the refusal was that second opinion, and it drifts in
            // exactly the case that matters — right after the circuit breaker has switched the
            // endpoint off through the query builder, the row is disabled and a model loaded before
            // the trip is not. The operator was then told the endpoint "does not subscribe to that
            // event type" about an endpoint subscribed to it, and sent to change event types that
            // were already right.
            $live = WebhookSubscription::model()::query()
                ->whereKey($subscription->getKey())
                ->active()
                ->exists();

            throw new SubscriptionNotListening(
                $subscription,
                $eventType,
                $live
                    ? 'it does not subscribe to that event type'
                    : 'it is not active',
            );
        }

        $payload = PayloadSanitizer::scrub($payload);
        $eventId = $this->eventIdFor($eventId, new Collection([$subscription]));

        $faked = $this->recordedInstead(new Collection([$subscription]), $eventType, $eventId, $payload, $envelope);

        if ($faked instanceof Collection) {
            return $faked->firstOrFail();
        }

        return $this->deliver(
            $subscription,
            $eventType,
            $eventId,
            $payload,
            null,
            $this->rateLimitDelayFor($subscription),
            $envelope,
        );
    }

    /**
     * The event id a dispatch carries: the host's own, checked, or a fresh UUIDv7.
     *
     * A host that already keeps an id for the event passes it, so a receiver that reads the
     * host's own records and its webhooks can match the two. The id is stored in a UUID column
     * on both engines, so it has to be a UUID, and it is written in lower case, the form the
     * case-sensitive MySQL column and forgetEvents() compare.
     *
     * A time-ordered id may lie ahead of this clock by no more than the margin forgetEvents()
     * allows: that method bounds its read by the moment such an id carries, and a row written
     * before that moment would fall outside the bound and survive an erasure. An id older than
     * the dispatch is fine, since the rows it names are written later. And an id one of these
     * endpoints has already received is refused, because a second delivery under the same id is
     * the duplicate a receiver drops.
     *
     * @param  Collection<int, WebhookSubscription>  $subscriptions
     *
     * @throws InvalidArgumentException
     */
    private function eventIdFor(?string $eventId, Collection $subscriptions): string
    {
        if ($eventId === null) {
            return (string) Str::uuid7();
        }

        $id = strtolower($eventId);

        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id) !== 1) {
            throw new InvalidArgumentException(sprintf("An event id passed to a dispatch must be a UUID, got '%s'.", $eventId));
        }

        if ($id[14] === '7') {
            $minted = intdiv((int) hexdec(substr(str_replace('-', '', $id), 0, 12)), 1000);

            if ($minted > Date::now()->getTimestamp() + EventEraser::CLOCK_MARGIN_SECONDS) {
                throw new InvalidArgumentException(sprintf(
                    "The event id '%s' is a UUIDv7 minted at %s, ahead of this clock by more than %d seconds.",
                    $id,
                    gmdate('Y-m-d\TH:i:s\Z', $minted),
                    EventEraser::CLOCK_MARGIN_SECONDS,
                ));
            }
        }

        $delivered = $subscriptions->isNotEmpty() && WebhookDelivery::model()::query()
            ->withoutGlobalScopes()
            ->whereIn('subscription_id', $subscriptions->modelKeys())
            ->where('event_id', $id)
            ->exists();

        if ($delivered) {
            throw new InvalidArgumentException(sprintf(
                "The event id '%s' was already delivered to one of the endpoints of this dispatch, and a second delivery under it is a duplicate its receiver drops.",
                $id,
            ));
        }

        return $id;
    }

    /**
     * Send a one-off test event to a single subscription.
     *
     * The delivery rate limit is bypassed on purpose — an operator has to be able to prove
     * an endpoint answers while it is over its allowance. What that exemption cost was a
     * bound of any kind on the one send a human repeats at will, aimed at a destination the
     * requester chose: the SSRF guard decides where a ping may land, never how often. So
     * this has a brake of its own, per endpoint.
     *
     * @throws TestPingThrottled when the endpoint is over its test-ping allowance
     */
    public function ping(WebhookSubscription $subscription): WebhookDelivery
    {
        $this->guardTestPingAllowance($subscription);

        $eventId = (string) Str::uuid7();
        $payload = ['message' => 'This is a test event from Webhooks for Laravel.'];

        $faked = $this->recordedInstead(new Collection([$subscription]), 'webhooks.ping', $eventId, $payload);

        if ($faked instanceof Collection) {
            return $faked->firstOrFail();
        }

        return $this->deliver($subscription, 'webhooks.ping', $eventId, $payload);
    }

    /**
     * Refuse a test ping once the endpoint, or its destination, has had its allowance for
     * the current minute.
     *
     * Refused, not deferred: a real event that arrives two minutes late still means what
     * it meant, while a test ping that does has already failed at the only thing it was
     * for. Both buckets are counted first and judged by the counts they return, so two pings
     * that arrive together cannot both take the last one. A refused ping gives back what it
     * counted in both: a ping the destination bucket refuses would otherwise open the
     * endpoint's own minute, and keep the endpoint shut a full minute after the refusal, long
     * after the destination had opened again.
     *
     * @throws TestPingThrottled
     */
    private function guardTestPingAllowance(WebhookSubscription $subscription): void
    {
        $max = $this->config->testPingPerMinute();

        if ($max === null) {
            return;
        }

        $refused = PerMinuteBrake::spend($this->testPingKeys($subscription), $max, self::RATE_LIMIT_WINDOW);

        if ($refused !== null) {
            throw new TestPingThrottled($subscription, RateLimiter::availableIn($refused));
        }
    }

    /**
     * The buckets one test ping spends: the endpoint's own, and one for its destination
     * host within the endpoint's owner.
     *
     * An endpoint URL is not unique, so a bucket per endpoint alone let one owner multiply
     * its pings to a single destination by registering that destination again and again.
     * The destination bucket is kept per owner rather than across the installation: a
     * receiver many tenants share must not be pinged dry for everyone by one of them. The
     * key is hashed because it carries a morph type, whose backslashes some cache stores
     * mangle.
     *
     * @return list<string>
     */
    private function testPingKeys(WebhookSubscription $subscription): array
    {
        $keys = ["webhooks:test-ping:{$subscription->id}"];
        $host = parse_url((string) $subscription->url, PHP_URL_HOST);

        if (is_string($host) && $host !== '') {
            $owner = $subscription->owner_type.':'.$subscription->owner_id;
            $keys[] = 'webhooks:test-ping:destination:'.hash('sha256', $owner.'|'.rtrim(strtolower($host), '.'));
        }

        return $keys;
    }

    /**
     * Rotate an endpoint's signing secret. The current secret is kept as the previous
     * one so signatures made with it keep verifying for the length of the configured
     * rotation window, a freshly generated secret becomes current, and the rotation
     * time is stamped. The new plaintext secret is returned so it can be revealed once.
     *
     * The window is what makes this a rotation rather than a formality: it closes.
     * Once it has, the old secret is cleared from the row and can never sign or verify
     * again ({@see self::revokeExpiredSecret()}) — a previous secret that lingers for
     * ever revokes nothing, which is the one thing a compromised secret must be.
     */
    public function rotateSecret(WebhookSubscription $subscription): string
    {
        $subscription->previous_secret = $subscription->secret;
        $subscription->secret = $this->generateSecret();
        $subscription->secret_rotated_at = now();
        $subscription->save();

        Event::dispatch(new WebhookSecretRotated($subscription, $this->actor()));

        return $subscription->secret;
    }

    /**
     * Who is acting, for the events that record a person rather than a delivery.
     *
     * Null outside a session — a console command, a seeder, a queued job — which is the
     * whole reason the events carry a nullable actor.
     *
     * There is no check for a missing `auth` binding: this package requires
     * laravel/framework, so the auth manager is bound in every host that can install it,
     * including a send-only or console-driven one that registers no guard of its own.
     */
    private function actor(): ?Authenticatable
    {
        return Auth::user();
    }

    /**
     * Refuse options whose value differs from the baseline and whose declaration names an ability the actor lacks.
     *
     * @param  array<string, bool>  $options
     * @param  array<string, bool>  $baseline
     *
     * @throws AuthorizationException naming each such option
     */
    private function refuseOptionsTheActorLacks(array $options, array $baseline, Authenticatable $actor): void
    {
        $refused = EndpointOptions::refused($options, $baseline, $actor);

        if ($refused !== []) {
            throw new AuthorizationException(sprintf(
                'Setting %s on an endpoint takes an ability the acting user does not have.',
                implode(', ', $refused),
            ));
        }
    }

    /**
     * Clear an endpoint's rotated-away secret once its window has closed, so it stops
     * signing deliveries and stops verifying anything. Called before every delivery and
     * by the scheduled sweep, so a busy endpoint revokes on its next delivery and a
     * dormant one on the next sweep.
     *
     * @return bool whether a secret was revoked
     */
    public function revokeExpiredSecret(WebhookSubscription $subscription): bool
    {
        if ($subscription->previous_secret === null || $this->rotationWindowIsOpen($subscription)) {
            return false;
        }

        $subscription->previous_secret = null;
        $subscription->save();

        return true;
    }

    /**
     * Replay a delivery. A fresh log entry is created but the original event id is
     * kept, so a consumer that deduplicates on it treats this as the same event. The
     * envelope carries the fields the first delivery added beside the four, with the
     * `created_at` of the replay.
     *
     * @throws DeliveryRefused when the endpoint is no longer active — a replay must not
     *                         reach an endpoint its tenant switched off.
     */
    public function redeliver(WebhookDelivery $delivery): WebhookDelivery
    {
        $subscription = $delivery->subscription;

        if (! $subscription->is_active) {
            throw DeliveryRefused::because('The endpoint is disabled; the delivery was not replayed.');
        }

        $payload = $delivery->rehydratedPayload();
        $envelope = $delivery->envelopeFields();

        $faked = $this->recordedInstead(new Collection([$subscription]), $delivery->event_type, $delivery->event_id, $payload, $envelope);

        if ($faked instanceof Collection) {
            return $faked->firstOrFail();
        }

        return $this->deliver($subscription, $delivery->event_type, $delivery->event_id, $payload, envelope: $envelope);
    }

    /**
     * The events one endpoint was sent, a page at a time, for a receiver that missed a delivery and
     * catches up.
     *
     * Each event has the envelope the endpoint receives, with the same `id`, and its data reshaped by
     * the endpoint's transform as it stands now, the way a redelivery reshapes it. An event appears
     * once however often it was redelivered, a test ping not at all, and a delivery a minute after it
     * was logged. Read from the start without `$after`, then pass each page's `nextCursor`. A cursor
     * past the newest event returns an empty page, and the feed reaches back as far as the delivery
     * log keeps its rows (`webhooks.platform.retention_months`).
     *
     * Serve it from a route of your own, where you decide who may read which endpoint: hand it only
     * an endpoint the caller owns.
     *
     * @throws InvalidFeedCursor when `$after` is not a cursor the feed handed out
     * @throws FeedCursorExpired when `$after` points before the delivery log's retention window
     * @throws InvalidArgumentException when `$limit` is outside 1 to 1000
     */
    public function feed(WebhookSubscription $subscription, ?string $after = null, int $limit = 100): EventFeedPage
    {
        return new EventFeed($this->config->retentionMonths())
            ->page($subscription, $after, $limit, fn (array $data): array => $this->transformFor($subscription, $data));
    }

    /**
     * The AsyncAPI 3.0 document of the event catalog as it is configured right now — the document
     * `php artisan webhooks:asyncapi` writes, for a caller that is not a console.
     *
     * This is how the catalog gets published over HTTP: return the document from a route of your
     * own, where you decide the path, the middleware and the caching. Calling the command from a
     * request instead fails in production, because the package registers its console commands only
     * in the console, and it passes in tests, which run there.
     *
     * The array encodes to a valid document as it is. A channel, operation or message map that PHP
     * would encode as a list is a `stdClass` in it: an empty one, and one whose keys run `0`, `1`, …
     * in that order, as events of those names make them. `json_encode()` and `response()->json()`
     * therefore write an object where AsyncAPI requires one. The `data` of an empty example is a
     * `stdClass` too, the empty object a delivery carries, and so is an object inside a catalog schema
     * that PHP would write as a list. A null title stands for the application's name.
     *
     * @return array<string, mixed>
     */
    public function asyncApi(?string $title = null, string $version = '1.0.0'): array
    {
        return new AsyncApiGenerator($this->config)->generate($title, $version);
    }

    /**
     * A single delivery. In a fan-out the caller precomputes the logged payload once
     * and passes it in (every endpoint logs the identical body); a one-off delivery
     * (ping/redeliver) passes null and it is computed here.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array{payload: array<array-key, mixed>, disk: string|null, path: string|null, sha256: string|null}|null  $logged
     * @param  array<string, bool|float|int|string>  $envelope  the fields the envelope carries beside the four
     */
    private function deliver(WebhookSubscription $subscription, string $eventType, string $eventId, array $data, ?array $logged = null, int $delaySeconds = 0, array $envelope = []): WebhookDelivery
    {
        // The log stores the raw event payload, not the transformed body: a redelivery
        // re-runs the transform over the raw payload and so reproduces the exact same
        // outbound bytes, without ever transforming an already-transformed body twice.
        $logged ??= $this->loggedPayload($data);

        // Queued after the commit, a call can still be lost: a process that dies between the commit and the push, or a
        // push the queue refuses, leaves the row pending with no call behind it, and nothing would ever send it. Through
        // the outbox, the row and its call are written in one transaction, so they exist together or not at all, and
        // the outbox's sweep sends a call whose own job never ran.
        $delivery = $this->config->platformDeliversThroughTheOutbox()
            ? WebhookConnection::db()->transaction(fn (): WebhookDelivery => $this->written($subscription, $eventType, $eventId, $data, $logged, $delaySeconds, true, $envelope))
            : $this->written($subscription, $eventType, $eventId, $data, $logged, $delaySeconds, false, $envelope);

        if ($delaySeconds > 0) {
            Event::dispatch(new WebhookDeliveryRateLimited($delivery, $delaySeconds));
        }

        return $delivery;
    }

    /**
     * The delivery written to the log and its call sent on its way: queued, or recorded into the outbox.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array{payload: array<array-key, mixed>, disk: string|null, path: string|null, sha256: string|null}  $logged
     * @param  array<string, bool|float|int|string>  $envelope  the fields the envelope carries beside the four
     */
    private function written(WebhookSubscription $subscription, string $eventType, string $eventId, array $data, array $logged, int $delaySeconds, bool $outboxed, array $envelope): WebhookDelivery
    {
        $delivery = $this->newDelivery($subscription, $eventType, $eventId, $logged, $envelope);
        $delivery->save();

        // Index the new row for Scout. The log is written through the base model, which never
        // fires Scout's per-subclass observer, so without this an external engine (Meilisearch,
        // …) would never see the delivery. A no-op unless search is on and the host pointed its
        // search source at a Searchable model.
        SearchIndexer::indexDelivery($delivery);

        // Reshape the event data for this endpoint before the body is built and signed,
        // so the transformed bytes are the signed-and-sent bytes. The outbound envelope
        // always carries the full data; only the logged copy is ever offloaded, so a
        // large payload leaves the delivery itself unchanged.
        $outbound = $this->transformFor($subscription, $data);

        $this->dispatchCall($subscription, $delivery, $eventType, $eventId, $outbound, $delaySeconds, $outboxed, $envelope);

        return $delivery;
    }

    /**
     * The delivery-log row of one delivery, not yet saved.
     *
     * The tenant/identity and outcome columns are guarded, so the row is written with forceFill
     * rather than mass-assignment — the log is engine-owned, never populated from host input.
     *
     * The envelope's fields are written only where there are any, so a delivery without them is the
     * row it was before the column existed.
     *
     * @param  array{payload: array<array-key, mixed>, disk: string|null, path: string|null, sha256: string|null}  $logged
     * @param  array<string, bool|float|int|string>  $envelope  the fields the envelope carries beside the four
     */
    private function newDelivery(WebhookSubscription $subscription, string $eventType, string $eventId, array $logged, array $envelope): WebhookDelivery
    {
        $delivery = WebhookDelivery::resolve();
        $delivery->forceFill([
            'subscription_id' => $subscription->id,
            'owner_type' => $subscription->owner_type,
            'owner_id' => $subscription->owner_id,
            'event_type' => $eventType,
            'event_id' => $eventId,
            'payload' => $logged['payload'],
            'payload_disk' => $logged['disk'],
            'payload_path' => $logged['path'],
            'body_sha256' => $logged['sha256'],
            'status' => DeliveryStatus::Pending,
            'attempt' => 0,
        ]);

        if ($envelope !== []) {
            $delivery->forceFill(['envelope' => $envelope]);
        }

        return $delivery;
    }

    /**
     * While a test has the {@see WebhookFake} on, record the call in place of sending it, and hand
     * back the deliveries it would have logged, unsaved: nothing is written, offloaded, counted
     * against a rate limit or queued. Null when no fake is on, and the call is sent.
     *
     * @param  Collection<int, WebhookSubscription>  $subscriptions
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, bool|float|int|string>  $envelope  the fields the envelope carries beside the four
     * @return Collection<int, WebhookDelivery>|null
     */
    private function recordedInstead(Collection $subscriptions, string $eventType, string $eventId, array $payload, array $envelope = []): ?Collection
    {
        $fake = WebhookFake::active();

        if (! $fake instanceof WebhookFake) {
            return null;
        }

        $fake->record(new FakedWebhook($eventType, $payload, $subscriptions, envelope: $envelope));

        $logged = ['payload' => $payload, 'disk' => null, 'path' => null, 'sha256' => null];

        return $subscriptions
            ->map(fn (WebhookSubscription $subscription): WebhookDelivery => $this->newDelivery($subscription, $eventType, $eventId, $logged, $envelope))
            ->values();
    }

    /**
     * Reshape an event payload for a single endpoint. When versioning is off, or the
     * endpoint declares neither a stored transform nor a payload version, the payload
     * is returned unchanged — so an endpoint with nothing configured keeps receiving
     * exactly what it does today. Otherwise the endpoint's own transform rules (or the
     * default rules of its named version) are applied and its version id stamped.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function transformFor(WebhookSubscription $subscription, array $data): array
    {
        if (! $this->config->payloadVersioningEnabled()) {
            return $data;
        }

        $version = $subscription->payload_version;
        $rules = $subscription->transform ?? $this->versionRegistry->rulesFor($version);

        if ($rules === null && $version === null) {
            return $data;
        }

        return $this->transformer->transform($data, $rules, $version);
    }

    /**
     * A transform with the keys of every level in one order, so two rule sets compare equal exactly
     * when they hold the same pairs. A list is sorted by its keys as well, which moves two lists of
     * one length the same way and leaves them as equal or as different as they were.
     *
     * @param  array<array-key, mixed>|null  $rules
     * @return array<array-key, mixed>|null
     */
    private static function ruleSet(?array $rules): ?array
    {
        if ($rules === null) {
            return null;
        }

        ksort($rules, SORT_STRING);

        return array_map(self::ruleOf(...), $rules);
    }

    /**
     * One entry of a rule set: a nested set sorted the same way, any other value as it is.
     *
     * @param  mixed  $rule  a value of the rule set, which may be any JSON value
     * @return mixed the nested set sorted, or the value unchanged
     */
    private static function ruleOf(mixed $rule): mixed
    {
        return is_array($rule) ? self::ruleSet($rule) : $rule;
    }

    /**
     * The payload column plus optional offload pointer for a delivery-log row. When
     * offload is enabled and the encoded payload clears the byte threshold, it is
     * written to the Storage disk and the row keeps only a stub plus the pointer;
     * otherwise the payload is stored inline and the pointer stays null.
     *
     * @param  array<array-key, mixed>  $data
     * @return array{payload: array<array-key, mixed>, disk: string|null, path: string|null, sha256: string|null}
     */
    private function loggedPayload(array $data): array
    {
        $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! $this->config->largePayloadEnabled() || strlen($encoded) <= $this->config->largePayloadThreshold()) {
            return ['payload' => $data, 'disk' => null, 'path' => null, 'sha256' => null];
        }

        $disk = $this->config->largePayloadDisk();
        $pointer = $this->payloadStore->offload($encoded, $disk);

        return [
            'payload' => $this->offloadStub($data),
            'disk' => $disk,
            'path' => $pointer['path'],
            'sha256' => $pointer['sha256'],
        ];
    }

    /**
     * The stub kept in the delivery log in place of an offloaded payload: the payload's own `type`
     * member whenever it has one, as the payload carries it. `payload_type` is generated from the
     * payload column, so an offloaded row then reads what the same payload reads inline, a
     * number, an object or a JSON null included.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function offloadStub(array $data): array
    {
        if (array_key_exists('type', $data)) {
            return ['type' => $data['type']];
        }

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, bool|float|int|string>  $fields  the fields the envelope carries after the four
     */
    private function dispatchCall(WebhookSubscription $subscription, WebhookDelivery $delivery, string $eventType, string $eventId, array $data, int $delaySeconds, bool $outboxed, array $fields): void
    {
        // A payload with keys is written as a JSON object and a list as a JSON array. PHP cannot tell an empty
        // list from an empty map and writes it as a list, so an event without data goes into the envelope as an
        // empty object. An empty array further in stays as it is: nothing says which of the two was meant there.
        $envelope = [
            'id' => $eventId,
            'type' => $eventType,
            'created_at' => now()->toISOString(),
            'data' => $data === [] ? new stdClass : $data,
        ] + $fields;

        // The message id is the event id, so the Standard Webhooks webhook-id header
        // matches the delivery-log event_id and a receiver can dedupe a redelivery.
        // The scheme sets the webhook-id/timestamp/signature headers at send time.
        //
        // The engine's configured defaults — signing dialect, verb, timeouts, tries or the
        // time to keep trying, TLS verification, canonicalization, retry schedule, Retry-After policy, the
        // egress proxy, and the queue and connection — are already seeded by
        // PendingWebhook::create(), so fan-out adds only what is specific to this event
        // and endpoint.
        $call = PendingWebhook::create()
            ->url($subscription->url)
            ->payload($envelope)
            ->useMessageId($eventId)
            ->forEventType($eventType)
            ->meta([
                'delivery_id' => $delivery->id,
                // The log is range-partitioned by created_at and its primary key is
                // (id, created_at), so carrying the partition key with the id lets every
                // lifecycle listener prune straight to the one partition that holds the
                // row instead of probing the index of every partition that ever existed.
                // Rendered for the webhook connection's dialect, because the lifecycle lookup
                // compares it against the created_at column and the two engines hold that column
                // in incompatible literal shapes — see Timestamp::forDialect() for why the wrong
                // one strands every delivery at pending instead of failing.
                'delivery_created_at' => Timestamp::forDialect(WebhookConnection::dialect(), $delivery->created_at),
                'subscription_id' => $subscription->id,
                'event_id' => $eventId,
            ])
            ->withTags($this->tags($subscription, $eventType));

        if ($delaySeconds > 0) {
            $call = $call->delayInSeconds($delaySeconds);
        }

        // Asymmetric signing uses the Server's own Ed25519 key (seeded onto the call),
        // so the endpoint's shared secret plays no part — the receiver holds only the
        // public key. Under a symmetric dialect the endpoint's secret signs, and — only
        // while the rotation window is still open — the previous one signs too, so a
        // consumer that still holds the old secret keeps verifying while it migrates.
        // Once that window closes the old secret is revoked here, on the spot: a
        // previous secret that keeps producing valid signatures for ever is a rotation
        // that revokes nothing.
        if (! $this->config->ed25519Enabled()) {
            $this->revokeExpiredSecret($subscription);

            $call = $subscription->previous_secret !== null
                ? $call->useSecrets($subscription->secret, $subscription->previous_secret)
                : $call->useSecret($subscription->secret);
        }

        // Recorded into the outbox inside the transaction deliver() opened for it, so the entry and the row commit
        // together. The delay of the rate limit becomes the moment the entry is due.
        if ($outboxed) {
            new Outbox()->record($call);

            return;
        }

        $call->dispatch();
    }

    /**
     * Whether an endpoint's rotation window is still open — i.e. whether its previous
     * secret may still sign. A window of zero hours revokes immediately; a previous
     * secret with no rotation stamp (a row written by hand) is treated as expired.
     */
    private function rotationWindowIsOpen(WebhookSubscription $subscription): bool
    {
        $rotatedAt = $subscription->secret_rotated_at;

        if ($rotatedAt === null) {
            return false;
        }

        return $rotatedAt->addHours($this->config->secretRotationWindowHours())->isFuture();
    }

    /**
     * How long this delivery must wait before it may be sent, in seconds — zero while
     * the endpoint is inside its allowance.
     *
     * Over the allowance, the delivery is deferred rather than dropped. The schedule is cut
     * into one-minute windows from the first delivery to a quiet endpoint, and a delivery
     * takes the earliest window that still has room. A window counts what is scheduled into
     * it, not what arrives while it is current, so load that keeps coming faster than the
     * allowance waits longer instead of raising the rate: no minute of the schedule carries
     * more than max_per_minute, whether the excess came as one burst or keeps arriving. The
     * windows start afresh once the last one scheduled has passed. Dropping the excess
     * instead — with no row, no event and no log line — leaves an operator with nothing to
     * look at but a customer reporting a webhook that never arrived.
     */
    private function rateLimitDelayFor(WebhookSubscription $subscription): int
    {
        if (! $this->config->rateLimitEnabled()) {
            // Zero rather than any other non-positive number, and the difference is not
            // observable: the value becomes a queue delay, and a delay in the past is available
            // immediately just as a delay of none is. It is a zero because that is what "no
            // delay" is called.
            return 0;
        }

        $limit = max(1, $this->config->rateLimitPerMinute());
        $store = $this->throttleStore();
        $key = 'webhooks:dispatch:'.$this->scheduleOwner($subscription).':'.$subscription->id;
        $now = Date::now()->getTimestamp();

        // The first delivery to a quiet endpoint opens window zero. The anchor is then kept for as
        // long as a window scheduled from it lies ahead, and the pointer names the first window that
        // may still have room.
        $store->add("{$key}:anchor", $now, self::RATE_LIMIT_WINDOW);
        $anchor = $this->storedInt($store->get("{$key}:anchor"), $now);
        $nextKey = "{$key}:{$anchor}:next";
        $next = $this->storedInt($store->get($nextKey), 0);
        $window = max(intdiv($now - $anchor, self::RATE_LIMIT_WINDOW), $next);
        $taken = 0;

        for (; ; $window++) {
            $slot = "{$key}:{$anchor}:{$window}";
            $store->add($slot, 0, $anchor + ($window + 1) * self::RATE_LIMIT_WINDOW - $now);
            $taken = $this->storedInt($store->increment($slot), 0);

            if ($taken <= $limit) {
                break;
            }
        }

        $next = max($next, $taken >= $limit ? $window + 1 : $window);
        $ttl = $anchor + ($next + 1) * self::RATE_LIMIT_WINDOW - $now;
        $store->put("{$key}:anchor", $anchor, $ttl);
        $store->put($nextKey, $next, $ttl);

        return max(0, $anchor + $window * self::RATE_LIMIT_WINDOW - $now);
    }

    /**
     * Whose dispatch schedule a subscription keeps, as its part of the cache key: the owner's type
     * and id, or `global` for a subscription without one.
     *
     * The id of a subscription alone is not enough. A host with a database per tenant has a
     * subscription number 1 in every tenant. Keyed by the id alone, they would share one schedule
     * in the limiter store, and one tenant's traffic would defer the deliveries of the others.
     */
    private function scheduleOwner(WebhookSubscription $subscription): string
    {
        $type = $subscription->owner_type;
        $id = $subscription->owner_id;

        if (! is_string($type) || $type === '' || $id === null || $id === '') {
            return 'global';
        }

        return str_replace('\\', '.', $type).':'.$id;
    }

    /**
     * The store the dispatch schedule lives in: the limiter store, resolved the way Laravel's
     * own RateLimiter resolves it, which is the default store unless a host names another.
     */
    private function throttleStore(): Repository
    {
        $store = Config::get('cache.limiter');

        return Cache::store(is_string($store) ? $store : null);
    }

    /**
     * A number read back from the cache. Some stores, Redis among them, hand a stored integer back
     * as a string, so a type check alone would read a real value as missing.
     *
     * @param  mixed  $value  a value read back from the store, of whatever type it came back as
     */
    private function storedInt(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * @return list<string>
     */
    private function tags(WebhookSubscription $subscription, string $eventType): array
    {
        if (! $this->config->horizonTags()) {
            return [];
        }

        return ['webhooks', "subscription:{$subscription->id}", "event:{$eventType}"];
    }

    private function generateSecret(): string
    {
        return 'whsec_'.Str::random(48);
    }
}
